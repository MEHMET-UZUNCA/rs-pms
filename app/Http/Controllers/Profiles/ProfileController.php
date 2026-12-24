<?php

namespace App\Http\Controllers\Profiles;

use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileDuplicateService;
use App\Domain\Profiles\Services\ProfileExtrasService;
use App\Domain\Profiles\Services\ProfileHistory;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Profiles\Services\ProfileStatistics;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use App\Support\GlobalSettings;
use App\Support\Like;
use App\Support\Phone;
use App\Support\RecordLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Customer Relation → Profiles (Fidelio Profile Navigator): tür sekmeleri, ad / şehir / telefon / e-posta ile arama, seçili profilin
 * özeti ve konaklama geçmişi; profil kartı (yeni / düzenle).
 */
class ProfileController extends Controller
{
    public const LIMIT = 200;

    public function __construct(private readonly ProfileService $profiles) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $type = in_array($request->query('type'), ProfileService::TYPES, true) ? $request->query('type') : 'individual';
        $name = trim((string) $request->query('name', ''));
        $city = trim((string) $request->query('city', ''));
        $contact = trim((string) $request->query('contact', ''));
        $showInactive = $request->boolean('inactive');

        $rows = Profile::query()->where('property_id', $p->id)->where('type', $type)->whereNull('merged_into_id')
            ->when(! $showInactive, fn ($q) => $q->whereIn('status', ['active', 'blacklisted']))
            ->when($name !== '', fn ($q) => $q->where(fn ($w) => Like::contains(Like::contains($w, 'display_name', $name), 'first_name', $name, 'or')
                ->orWhere('tax_number', $name)->orWhere('iata_code', $name)
                // EKSIK-51: TC kimlik / pasaport no ile tam eşleşme (numara şifreli; özeti aranır, dizinli)
                ->when(ProfileService::looksLikeDocument($name),
                    fn ($d) => $d->orWhereIn('id', DB::table('pms_profile_identities')->where('document_number_hash', ProfileService::documentHash($name))->select('profile_id')))))
            ->when($city !== '', fn ($q) => $q->whereHas('addresses', fn ($a) => Like::contains($a, 'city', $city)))
            ->when($contact !== '', function ($q) use ($contact, $p) {
                // Düşük (c): telefon yerel / uluslararası biçimden bağımsız (normalize) ya da numaranın bir parçası (yalnız rakam) aranır
                $normalized = str_contains($contact, '@') ? mb_strtolower($contact) : Phone::normalize($contact, $p->id);
                $digits = str_contains($contact, '@') ? '' : preg_replace('/\D/', '', $contact);
                $q->whereHas('communications', fn ($c) => $c->where(fn ($w) => Like::contains($w, 'value', $contact)
                    ->when($normalized !== '', fn ($n) => Like::contains($n, 'value_normalized', $normalized, 'or'))
                    ->when(strlen($digits) >= 4, fn ($n) => Like::contains($n, 'value_normalized', $digits, 'or'))));
            })
            ->with(['addresses' => fn ($a) => $a->orderByDesc('is_primary'), 'communications'])
            ->orderBy('display_name')->limit(self::LIMIT)->get();
        $stays = DB::table('pms_reservations')->where('property_id', $p->id)->whereIn('profile_id', $rows->pluck('id'))->where('status', 'checked_out')
            ->groupBy('profile_id')->selectRaw('profile_id, COUNT(*) AS stays, MAX(departure_date) AS last_stay')->get()->keyBy('profile_id');

        $counts = DB::table('pms_profiles')->where('property_id', $p->id)->whereNull('merged_into_id')->whereNull('deleted_at')
            ->when(! $showInactive, fn ($q) => $q->whereIn('status', ['active', 'blacklisted']))->groupBy('type')->selectRaw('type, COUNT(*) AS n')->pluck('n', 'type');

        return view('profiles.index', [
            'rows' => $rows, 'stays' => $stays, 'type' => $type, 'name' => $name, 'city' => $city, 'contact' => $contact, 'showInactive' => $showInactive,
            'counts' => $counts, 'types' => ProfileService::visibleTypes($p->id, $counts),
            'selected' => (int) $request->query('selected', session('selected', 0)), 'limit' => self::LIMIT,
        ]);
    }

    /** Seçili profilin özeti ve konaklama geçmişi (alt panel). */
    public function summary(Request $request, Profile $profile): View
    {
        $this->own($profile);
        $column = ProfileHistory::column($profile);

        return view('profiles._summary', [
            'profile' => $profile->load(['addresses', 'communications']),
            // RS PMS rezervasyonları + Fidelio geçmiş konaklamaları (salt okunur), en yeni önce, sayfalı; H2-6: geçmişte kaydedilmiş, gelecekte planlanan
            'history' => ProfileHistory::page($profile, (int) $request->query(ProfileHistory::PAGE, 1))->withPath(route('profiles.summary', $profile)),
            'extras' => app(ProfileExtrasService::class)->data($profile),
            'stats' => ProfileStatistics::for($profile->id, $column),   // Suite8 profil istatistiği
            'country' => fn (?string $code) => $code ? DB::table('pms_countries')->where('code', $code)->value(app()->getLocale() === 'tr' ? 'name_tr' : 'name_en') : null,
        ]);
    }

    /** Select Profile Type penceresinden: seçilen tipte yeni profil. */
    public function choose(Request $request): RedirectResponse
    {
        $type = (string) $request->query('type', 'individual');   // tipsiz /profiles/new: bireysel (Suite8 New Profile varsayılanı)
        abort_unless(in_array($type, ProfileService::TYPES, true), 404);

        return redirect()->route('profiles.create', $type);
    }

    public function create(string $type): View
    {
        abort_unless(in_array($type, ProfileService::TYPES, true), 404);

        $defaults = GlobalSettings::get(app(Property::class)->id, 'profile');   // Fidelio Profile 1: varsayılan dil ve ülke

        return $this->form(new Profile(['type' => $type, 'status' => 'active', 'store_private_data' => true, 'language_code' => $defaults['default_language'],
            'no_mailing' => $defaults['no_mailing_on_new_profile']]));
    }

    public function edit(Profile $profile): View
    {
        $this->own($profile);

        return $this->form($profile->load(['addresses', 'communications']));
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        abort_unless(in_array($type, ProfileService::TYPES, true), 404);

        return $this->save($request, $type, null);
    }

    public function update(Request $request, Profile $profile): RedirectResponse
    {
        $this->own($profile);
        $this->assertNotMerged($profile);
        RecordLock::assertUnchanged($request, $profile);

        return $this->save($request, $profile->type, $profile);
    }

    private function save(Request $request, string $type, ?Profile $profile): RedirectResponse
    {
        $p = app(Property::class);
        $today = $p->current_business_date->toImmutable();
        $date = function (string $field) use ($request, $today) {
            $raw = trim((string) $request->input($field));

            return $raw === '' ? null : (BusinessDateInput::parse($raw, $today)?->toDateString() ?? 'x');
        };
        $request->merge(['birth_date' => $date('birth_date'),
            'commission_pct' => str_replace(',', '.', (string) $request->input('commission_pct')) ?: null]
            + ($request->has('wedding_date') ? ['wedding_date' => $date('wedding_date')] : []));   // ek alanlar kapalıysa formda yok: silinmez
        $own = fn (string $table) => Rule::exists($table, 'id')->where('property_id', $p->id);
        $individual = in_array($type, ProfileService::PERSON_TYPES, true);
        $data = $request->validate([
            'last_name' => [$individual ? 'required' : 'nullable', 'string', 'max:100'], 'first_name' => ['nullable', 'string', 'max:100'],
            'company_name' => [$individual ? 'nullable' : 'required', 'string', 'max:200'],
            'position' => ['nullable', 'string', 'max:100'], 'department' => ['nullable', 'string', 'max:100'],
            'title' => ['nullable', 'string', 'max:20'], 'salutation' => ['nullable', 'string', 'max:30'], 'letter_greeting' => ['nullable', 'string', 'max:60'],
            'gender' => ['nullable', Rule::in(['male', 'female'])], 'marital_status' => ['nullable', Rule::in(Profile::MARITAL_STATUSES)],
            'birth_date' => ['nullable', 'date', 'before:today'], 'birth_place' => ['nullable', 'string', 'max:100'], 'wedding_date' => ['nullable', 'date'],
            'nationality_code' => ['nullable', Rule::exists('pms_countries', 'code')], 'language_code' => ['nullable', 'string', 'size:2'],
            'vip_level_id' => ['nullable', 'integer', $own('pms_vip_levels')],
            'tax_office' => ['nullable', 'string', 'max:100'], 'tax_number' => ['nullable', 'string', 'max:30'], 'iata_code' => ['nullable', 'string', 'max:20'],
            'commission_pct' => ['nullable', 'numeric', 'between:0,100'],
            'commission_code_id' => ['nullable', 'integer', Rule::exists('pms_commission_codes', 'id')->where('property_id', $p->id)
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) ($profile?->commission_code_id ?? 0)))],
            'default_market_segment_id' => ['nullable', 'integer', $own('pms_market_segments')], 'default_source_code_id' => ['nullable', 'integer', $own('pms_source_codes')],
            'default_rate_code_id' => ['nullable', 'integer', $own('pms_rate_codes')],
            'phone' => ['nullable', 'string', 'max:40'], 'mobile' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:190'],
            'address.line1' => ['nullable', 'string', 'max:200'], 'address.line2' => ['nullable', 'string', 'max:200'], 'address.postal_code' => ['nullable', 'string', 'max:15'],
            'address.city' => ['nullable', 'string', 'max:100'], 'address.state' => ['nullable', 'string', 'max:60'], 'address.country_code' => ['nullable', Rule::exists('pms_countries', 'code')],
            'blacklist_reason' => ['nullable', 'required_if:blacklisted,1', 'string', 'max:500'],
            'documents' => ['nullable', 'array', 'max:10'], 'documents.*.id' => ['nullable', 'integer'],
            'documents.*.type' => ['nullable', 'required_with:documents.*.number', Rule::in(ProfileService::DOCUMENT_TYPES)],
            'documents.*.number' => ['nullable', 'string', 'max:40'],
        ], [], [
            'last_name' => __('pms.prof.last_name'), 'company_name' => __('pms.prof.company_name'), 'birth_date' => __('pms.prof.birth_date'), 'email' => __('pms.users.email'),
            'wedding_date' => __('pms.prof.wedding_date'), 'blacklist_reason' => __('pms.prof.blacklist_reason'), 'documents.*.type' => __('pms.prof.doc_type'),
            // düşük j: iletideki alan adı formdaki etiketle aynı
            'first_name' => __('pms.prof.first_name'), 'position' => __('pms.prof.position'), 'department' => __('pms.prof.department'),
            'language_code' => __('pms.prof.language'), 'title' => __('pms.prof.title_field'), 'salutation' => __('pms.prof.salutation'),
            'letter_greeting' => __('pms.prof.letter_greeting'), 'tax_office' => __('pms.prof.tax_office'), 'tax_number' => __('pms.prof.tax_number'), 'iata_code' => 'IATA',
            'commission_pct' => __('pms.prof.commission'), 'commission_code_id' => __('pms.comm.code'), 'mobile' => __('pms.prof.mobile'), 'phone' => __('pms.prof.phone'),
            'nationality_code' => __('pms.prof.nationality'), 'birth_place' => __('pms.prof.birth_place'), 'marital_status' => __('pms.prof.marital_status'), 'default_market_segment_id' => __('pms.rates.market'),
            'default_source_code_id' => __('pms.rates.source'), 'default_rate_code_id' => __('pms.prof.default_rate'), 'vip_level_id' => __('pms.prof.vip_code'),
            'address.line1' => __('pms.prof.address'), 'address.line2' => __('pms.prof.address').' 2', 'address.postal_code' => __('pms.prof.zip'),
            'address.city' => __('pms.prof.city'), 'address.state' => __('pms.prof.state'), 'address.country_code' => __('pms.prof.country'),
        ]);
        foreach (['no_mailing', 'no_emailing'] as $flag) {   // store_private_data formda yok (SORU-27); sütun Fidelio aktarımı için kalır
            // Suite8 "Show More Fields tab" kapalıysa alanlar formda yok: kayıtlı değer değişmez, yeni profile varsayılan geçer
            if (! GlobalSettings::value($p->id, 'profile', 'show_more_fields') && ! $request->has($flag)) {
                $data += $profile ? [] : [$flag => $flag === 'no_mailing' && GlobalSettings::value($p->id, 'profile', 'no_mailing_on_new_profile')];

                continue;
            }
            $data[$flag] = $request->boolean($flag);
        }
        if ($request->has('wants_turndown')) {   // Turndown: formda yalnız ayar açıkken; yeni rezervasyonlara geçer
            $data['wants_turndown'] = $request->boolean('wants_turndown');
        }
        if (self::exemptionEditable() && $request->has('tax_exemption_id')) {   // SORU-13: profilin vergi muafiyeti (profiles.tax_exemption)
            $data += $request->validate([
                'tax_exemption_id' => ['nullable', 'integer', Rule::exists('pms_tax_exemptions', 'id')->where('property_id', $p->id)
                    ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) ($profile?->tax_exemption_id ?? 0)))],
                'tax_exemption_number' => ['nullable', 'string', 'max:50'],
            ], [], ['tax_exemption_id' => __('pms.tax_ex.field'), 'tax_exemption_number' => __('pms.tax_ex.number')]);
            if (empty($data['tax_exemption_id'])) {
                $data['tax_exemption_number'] = null;
            }
        }
        if (! empty($data['address']['postal_code']) && GlobalSettings::value($p->id, 'profile', 'zip_upper_case')) {
            $data['address']['postal_code'] = mb_strtoupper($data['address']['postal_code']);
        }
        // Kara liste (nedeni zorunlu) > Active? kutusu. Kara listeden çıkınca neden silinir. Kutu işaretlenmedikçe Fidelio'dan gelen
        // sonlandırılmış / birleştirilmiş durum korunur (ikisi de kutuda "aktif değil" görünür).
        $data['status'] = match (true) {
            $request->boolean('blacklisted') => 'blacklisted',
            $request->boolean('active') => 'active',
            in_array($profile?->status, ['terminated', 'merged'], true) => $profile->status,
            default => 'inactive',
        };
        if ($data['status'] !== 'blacklisted') {
            $data['blacklist_reason'] = null;
        }
        if ($request->boolean('documents_sent')) {   // formda belge tablosu var: listede olmayanlar silinir
            $data['documents'] = array_values($data['documents'] ?? []);
        } else {
            unset($data['documents']);
        }
        $data['type'] = $type;
        // HATA-122: kopya araması (yeni profilde duplicate_search, düzenlemede check_duplicates_after_edit — kimlik alanı değiştiyse)
        if (! $request->boolean('duplicates_confirmed') && ProfileDuplicateService::enabled($p->id, $profile !== null)) {
            $lookup = $data + ['documents' => array_values((array) $request->input('documents', []))];
            if ($profile === null || $this->identityChanged($profile, $lookup)) {
                // H2-2: Profiller ekranında da ad eşleşmesi (duplicate_search_name_only), rezervasyon kartıyla aynı servis
                $duplicates = app(ProfileDuplicateService::class)->find($p->id, $type, $lookup, $profile?->id, $profile === null && ProfileDuplicateService::nameOnly($p->id));
                if ($duplicates->isNotEmpty()) {
                    return back()->withInput()->with('duplicates', $duplicates->map(fn ($d) => (array) $d)->all());
                }
            }
        }

        $saved = $this->profiles->save($p->id, $data, $profile, $request->user()->id);

        return redirect()->route('profiles.index', ['type' => $type, 'name' => $saved->display_name])->with('status', __('pms.common.saved', ['name' => $saved->display_name]))->with('selected', $saved->id);
    }

    /** HATA-122: düzenlemede ad, doğum tarihi, iletişim ya da belge numarası değişti mi (değişmediyse kopya yeniden sorulmaz). */
    private function identityChanged(Profile $profile, array $data): bool
    {
        $norm = fn ($v) => mb_strtolower(trim((string) $v));
        if ($norm($profile->company_name) !== $norm($data['company_name'] ?? '') || $norm($profile->last_name) !== $norm($data['last_name'] ?? '') || $norm($profile->first_name) !== $norm($data['first_name'] ?? '')
            || $profile->birth_date?->toDateString() !== ($data['birth_date'] ?? null)) {
            return true;
        }
        $profile->loadMissing('communications');
        foreach (['email', 'phone', 'mobile'] as $type) {
            if ($norm($profile->communications->where('type', $type)->sortByDesc('is_primary')->first()?->value) !== $norm($data[$type] ?? '')) {
                return true;
            }
        }
        $old = collect($this->profiles->documents($profile))->pluck('number')->map($norm)->filter()->sort()->values()->all();
        $new = collect($data['documents'] ?? [])->pluck('number')->map($norm)->filter()->sort()->values()->all();

        return $old !== $new;
    }

    /** SORU-13: profil kartında muafiyet alanı (genel ayar açık ve profiles.tax_exemption yetkisi). */
    public static function exemptionEditable(): bool
    {
        return TaxExemptionService::enabled((int) app(Property::class)->id)
            && Gate::allows('permission', 'profiles.tax_exemption');
    }

    private function form(Profile $profile): View
    {
        $p = app(Property::class)->id;
        $list = fn (string $table, string $order = 'code') => DB::table($table)->where('property_id', $p)->whereNull('deleted_at')->orderBy($order)->get(['id', 'code', 'name']);

        return view('profiles.form', [
            'defaultCountry' => $profile->exists ? null : GlobalSettings::value($p, 'profile', 'default_country'),
            'profile' => $profile, 'documents' => $profile->exists ? $this->profiles->documents($profile) : [], 'address' => $profile->exists ? ($profile->addresses->firstWhere('is_primary', true) ?? $profile->addresses->first()) : null,
            'comm' => fn (string $type) => $profile->exists ? $profile->communications->where('type', $type)->sortByDesc('is_primary')->first()?->value : null,
            'countries' => DB::table('pms_countries')->orderBy(app()->getLocale() === 'tr' ? 'name_tr' : 'name_en')->get(['code', 'name_en', 'name_tr']),
            'vips' => DB::table('pms_vip_levels')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name']),
            'segments' => $list('pms_market_segments', 'sort'), 'sources' => $list('pms_source_codes', 'sort'), 'rates' => $list('pms_rate_codes'),
            // Profil ekleri sekmeleri (kayıtlı profilde)
            'extras' => $profile->exists && ! $profile->merged_into_id ? app(ProfileExtrasService::class)->data($profile) : null,
            'survivor' => $profile->merged_into_id ? $profile->survivor() : null,   // Düşük w: salt okunur, yaşayan profile bağlantı
            'tab' => (string) request()->query('tab', ''),
            'commissionCodes' => DB::table('pms_commission_codes')->where('property_id', $p)
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) $profile->commission_code_id))->orderBy('code')->get(['id', 'code', 'name']),
            'exemptions' => self::exemptionEditable() || $profile->tax_exemption_id
                ? TaxExemptionService::options($p, $profile->tax_exemption_id) : collect(),
        ]);
    }

    /** Birleştir (Fidelio Merge): aday profiller (aynı ad, doğum tarihi, iletişim, belge) ya da adla aranan profil. */
    public function mergeForm(Request $request, Profile $profile, ProfileMergeService $merge): View
    {
        $this->own($profile);
        abort_if((bool) $profile->merged_into_id, 404);
        $q = trim((string) $request->query('q', ''));

        $candidates = $merge->candidates($profile);
        $found = $q === '' ? collect() : Profile::query()->where('property_id', $profile->property_id)->where('type', $profile->type)->where('id', '!=', $profile->id)
                ->whereNull('merged_into_id')->tap(fn ($b) => Like::contains($b, 'display_name', $q))->orderBy('display_name')->limit(30)
                ->get(['id', 'display_name', 'birth_date', 'nationality_code']);
        $ids = $candidates->pluck('id')->merge($found->pluck('id'))->push($profile->id)->map(fn ($id) => (int) $id)->unique()->values()->all();

        // SORU-48: onay penceresi taşınacakları söyler; cari hesaplı profil A/R hakkı olmadan birleştirilemez
        return view('profiles.merge', ['profile' => $profile->load(['addresses', 'communications']), 'candidates' => $candidates, 'q' => $q, 'found' => $found,
            'preview' => ProfileMergeService::preview($ids), 'blocked' => Gate::allows('permission', 'cashiering.ar') ? [] : ProfileMergeService::withArAccount($ids)]);
    }

    public function merge(Request $request, Profile $profile, ProfileMergeService $merge): RedirectResponse
    {
        $this->own($profile);
        $data = $request->validate(['other_id' => ['required', 'integer'], 'keep' => ['required', Rule::in(['this', 'other'])]]);
        $other = Profile::query()->where('property_id', $profile->property_id)->findOrFail($data['other_id']);
        if (ProfileMergeService::withArAccount([(int) $profile->id, (int) $other->id]) && ! Gate::allows('permission', 'cashiering.ar')) {
            return back()->with('error', __('pms.merge.err_ar'));   // SORU-48
        }
        [$keep, $drop] = $data['keep'] === 'this' ? [$profile, $other] : [$other, $profile];
        try {
            $merge->merge($keep, $drop, $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('profiles.index', ['type' => $keep->type, 'name' => $keep->display_name])->with('selected', $keep->id)
            ->with('status', __('pms.merge.done', ['drop' => $drop->display_name, 'keep' => $keep->display_name]));
    }

    private function own(Profile $profile): void
    {
        abort_unless((int) $profile->property_id === (int) app(Property::class)->id, 404);
    }

    /** Düşük w (Varsayılan (Suite8)): birleştirilmiş profil salt okunur; yazma isteği 403. */
    public static function assertNotMerged(Profile $profile): void
    {
        if ($profile->merged_into_id) {
            $keep = $profile->survivor();
            abort(403, __('pms.merge.err_merged', ['name' => $profile->display_name, 'keep' => $keep?->display_name ?? '#'.$profile->merged_into_id]));
        }
    }
}
