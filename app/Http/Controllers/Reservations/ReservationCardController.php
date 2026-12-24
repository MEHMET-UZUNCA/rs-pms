<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Core\Models\Property;
use App\Domain\Inventory\Models\Room;
use App\Domain\Inventory\Support\RoomConnections;
use App\Domain\Inventory\Support\RoomLock;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileDuplicateService;
use App\Domain\Profiles\Services\ProfileExtrasService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Rates\Services\RateGuardrailService;
use App\Domain\Reservations\Exceptions\CurrencyChangeException;
use App\Domain\Reservations\Exceptions\RateGuardrailException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\BookingRules;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Services\ReservationGuestService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Services\StayAmounts;
use App\Domain\Reservations\Support\ChildCategories;
use App\Domain\Reservations\Support\LinkedGuestRules;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Domain\Reservations\Support\ShareRate;
use App\Http\Controllers\Controller;
use App\Rules\NotMergedProfile;
use App\Support\Audit\Audit;
use App\Support\BusinessDateInput;
use App\Support\Phone;
use App\Support\RecordLock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Rezervasyon Kartı (Fidelio "New / Edit Reservation"): Ctrl+1 … Ctrl+0 sekmeleri. Kaydetme ReservationService üzerinden
 * (onay no, gece fiyatları, müsaitlik, oda atama kuralları).
 */
class ReservationCardController extends Controller
{
    public const GUARANTEES = ['none', 'credit_card', 'deposit', 'company', 'agent'];

    public function create(Request $request): View
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        // Oda planından: ?room=&arrival=&departure= (boş hücrelerde sürükleyerek)
        $arrival = BusinessDateInput::parse((string) $request->query('arrival', ''), $bd);
        $arrival = $arrival && $arrival->gte($bd) ? $arrival : $bd;
        $departure = BusinessDateInput::parse((string) $request->query('departure', ''), $bd);
        $departure = $departure && $departure->gt($arrival) ? $departure : $arrival->addDay();
        $room = $request->query('room') ? Room::query()->where('property_id', $property->id)->whereKey((int) $request->query('room'))->first() : null;
        // Suite8 "Copy Reservation": ?copy={id} — misafir, oda tipi, fiyat kodu, kişi sayısı, kodlar, firma / acenta ve garanti kopyalanır;
        // oda, notlar ve ödemeler kopyalanmaz. Geliş iş günü (ya da ?arrival), gece sayısı kaynaktaki kadar.
        $copy = $request->query('copy') ? Reservation::query()->where('property_id', $property->id)->whereKey((int) $request->query('copy'))->first() : null;
        if ($copy) {
            if (! $request->query('departure')) {
                $departure = $arrival->addDays(max(1, (int) $copy->nights));
            }
            $copied = array_filter($copy->only(['profile_id', 'room_type_id', 'rate_code_id', 'adults', 'reservation_type_id', 'market_segment_id',
                'source_code_id', 'company_profile_id', 'agent_profile_id', 'guarantee_type']), fn ($v) => $v !== null);
            $copied['adults'] = max(1, (int) $copy->adults);   // 0 yetişkin yalnız paylaşımda
        }
        $bands = $copy ? $copy->childBands() : ChildCategories::fromQuery($request);

        // Suite8 Reservation 1 → Default Rate Code / Default Room Type / Default Check In Time: yeni rezervasyonda hazır gelir, değiştirilebilir
        $options = ReservationOptions::get($property->id);
        $default = fn (string $table, ?string $code) => $code ? DB::table($table)->where('property_id', $property->id)->where('code', $code)
            ->where('is_active', true)->whereNull('deleted_at')->value('id') : null;

        return $this->card(new Reservation(($copied ?? []) + array_filter([
            'eta' => ReservationOptions::officialTimes($property->id, false)[0],
            'arrival_date' => $arrival, 'departure_date' => $departure, 'nights' => $arrival->diffInDays($departure),
            'adults' => max(1, min(9, (int) $request->query('adults', 2))), 'children' => array_sum($bands), ...ChildCategories::columns($bands),
            'rate_code_id' => DB::table('pms_rate_codes')->where('property_id', $property->id)->where('id', (int) $request->query('rate'))->value('id')
                ?? $default('pms_rate_codes', $options['default_rate_code']),
            'room_charges_allowed' => true, 'guarantee_type' => 'none', 'status' => 'confirmed', 'is_walk_in' => $request->boolean('walkin'),
            'room_id' => $room?->id,
            'room_type_id' => $room?->room_type_id ?? DB::table('pms_room_types')->where('property_id', $property->id)->where('id', (int) $request->query('room_type'))->value('id')
                ?? $default('pms_room_types', $options['default_room_type']),
        ], fn ($v) => $v !== null)));
    }

    public function edit(Reservation $reservation): View
    {
        $this->authorizeProperty($reservation);

        return $this->card($reservation->load(['profile.communications', 'nightRows.rateCode', 'room', 'folios']));
    }

    public function store(Request $request, ReservationService $service): RedirectResponse
    {
        $property = app(Property::class);
        $data = $this->validated($request, null);
        // HATA-122: rezervasyondan yeni misafir profili — kopya adaylar gösterilir; "var olanı kullan" ya da "yine de kaydet"
        $use = (int) $request->input('use_profile_id');
        if ($use && DB::table('pms_profiles')->where('property_id', $property->id)->where('id', $use)->whereNull('deleted_at')->exists()) {
            $data['profile_id'] = $use;
        }
        if (empty($data['profile_id']) && ! $request->boolean('duplicates_confirmed') && ProfileDuplicateService::enabled($property->id, false)) {
            $duplicates = app(ProfileDuplicateService::class)->find($property->id, 'individual', $data, null, ProfileDuplicateService::nameOnly($property->id));   // SORU-29
            if ($duplicates->isNotEmpty()) {
                return back()->withInput()->with('duplicates', $duplicates->map(fn ($d) => (array) $d)->all());
            }
        }
        try {
            $reservation = DB::transaction(function () use ($service, $data, $property, $request) {
                $profileId = ($data['profile_id'] ?? null) ?: self::newGuest($property->id, $data, $request->user()->id);
                if (empty($data['tax_exemption_id'])) {
                    unset($data['tax_exemption_id']);   // SORU-13: boşsa profilden gelir
                }
                if ($request->boolean('waitlist') && ! empty($data['room_id'])) {   // HATA-123: bekleme listesine oda verilmez
                    throw new ReservationException(__('pms.res.err_waitlist_room'));
                }
                $only = empty($data['room_id']) && ! $request->boolean('waitlist') ? $service->onlyRoom($property->id, (int) $data['room_type_id']) : null;
                if (empty($data['etd'])) {   // Suite8 C/O time boşsa Default Check Out Time yazılır (Reservations.txt 1550)
                    $data['etd'] = ReservationOptions::officialTimes($property->id, (bool) ($data['is_day_use'] ?? false))[1];
                }
                RoomLock::rooms([$data['room_id'] ?? $only?->id]);   // tek kilit sırası: oda, müsaitlikten önce
                $reservation = $service->create(array_merge($this->fields($data), $request->boolean('waitlist') ? ['status' => 'waitlist'] : [], [
                    'property_id' => $property->id, 'profile_id' => $profileId,
                    'arrival_date' => $data['arrival_date'], 'departure_date' => $data['departure_date'],
                    'child_bands' => $this->childBands($data, null), 'manual_amount' => $data['manual_amount'],
                    'manual_reason_code_id' => $data['manual_reason_code_id'] ?? null,
                ]), $request->user()->id);
                $this->auditManual($reservation, [], $data);
                $this->auditCreditLimit($reservation, null, $data);
                if (! empty($data['room_id'])) {
                    $reservation = $service->assignRoom($reservation, Room::findOrFail($data['room_id']), $request->user()->id);
                } elseif ($only) {   // Suite8 Assign room if room type has only one room: oda o tarihlerde doluysa rezervasyon odasız kalır
                    try {
                        $reservation = $service->assignRoom($reservation, $only, $request->user()->id);
                    } catch (ReservationException) {
                        $reservation->refresh();
                    }
                }
                $this->saveExtras($reservation, $data);
                $this->copyGuests($reservation, (int) $request->input('copy_from'), $request->user()->id);
                app(BookingRules::class)->assertRate($reservation->fresh(), $property->current_business_date->toImmutable());   // EKSIK-29
                $this->guardrail($reservation, $data, $request);

                return $reservation;
            });
        } catch (ReservationException $e) {
            return back()->withInput()->withErrors(['reservation' => $e->getMessage()])->with('overbooking', str_starts_with($e->getMessage(), self::OVERBOOK_MARK))
                ->with('rate_rule', str_starts_with($e->getMessage(), BookingRules::RATE_MARK))->with('guardrail', $e instanceof RateGuardrailException ? 'card' : null);
        }

        return redirect()->route('reservations.edit', $reservation)
            ->with('status', __('pms.card.created', ['no' => $reservation->confirmation_number]))
            ->with('warning', array_merge($service->takeWarnings(), LinkedGuestRules::warnings($reservation)));   // HATA-117
    }

    public function update(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        $data = $this->validated($request, $reservation);
        if (array_key_exists('tax_exemption_id', $data) && (int) $data['tax_exemption_id'] === (int) $reservation->tax_exemption_id) {
            unset($data['tax_exemption_id']);   // değişmediyse yeni bağlanan profilin muafiyeti geçebilir
        }
        try {
            // QA bi: satış kuralları (kısıtlama, satış dönemi …) yalnız tarih, fiyat kodu ya da oda tipi değişince; firma / acenta değişince yalnız anlaşma
            $key = fn (Reservation $x) => [$x->arrival_date->toDateString(), $x->departure_date->toDateString(), (int) $x->rate_code_id, (int) $x->room_type_id];
            $firms = fn (Reservation $x) => [(int) $x->company_profile_id, (int) $x->agent_profile_id];
            [$before, $firmsBefore] = [$key($reservation), $firms($reservation)];
            // Düşük (a): ön faturalı (yazılmış) gecelere dokunulmaz; fiyatı etkileyen alan değişirse kullanıcı uyarılır
            $priceKey = fn (Reservation $x) => [(int) $x->adults, $x->childBands(), (int) $x->rate_code_id, (int) $x->room_type_id];
            $priceBefore = $priceKey($reservation);
            $advanced = app(AdvanceBillService::class)->advancedNights($reservation, app(Property::class)->current_business_date->toDateString());
            DB::transaction(function () use ($service, $reservation, $data, $request, $before, $key, $firmsBefore, $firms) {
                $service->lockForWrite($reservation, [$data['room_id'] ?? null], [$data['room_type_id'] ?? null, $data['charge_room_type_id'] ?? null]);
                RecordLock::assertUnchanged($request, $reservation);   // HATA-9: başka kullanıcı arada kaydettiyse kaydetme
                $service->assertCurrencyChange($reservation, (int) $data['rate_code_id'], $request->input('currency_change') === '1');
                $oldNights = $this->expectedAmounts($reservation);
                $oldLimit = [$reservation->credit_limit, (bool) $reservation->credit_limit_unlimited];
                // Düşük (c): işaret aynı kayıtta kaldırılıyorsa oda değişikliğinden önce kaldırılır (kaldırıp odayı değiştirmek engellenmez)
                if ($request->has('is_room_locked') && ! $request->boolean('is_room_locked') && $reservation->is_room_locked) {
                    $reservation->update(['is_room_locked' => false, 'updated_by' => $request->user()->id]);
                }
                $service->update($reservation, array_merge($this->fields($data), [
                    'arrival_date' => $data['arrival_date'], 'departure_date' => $data['departure_date'],
                    'room_id' => $data['room_id'] ?? null, 'room_move_reason_id' => $data['room_move_reason_id'] ?? null,
                    'child_bands' => $this->childBands($data, $reservation),
                ] + ($data['manual_amount'] !== null ? ['manual_amount' => $data['manual_amount'], 'manual_reason_code_id' => $data['manual_reason_code_id']] : [])), $request->user()->id);
                // Suite8 "Do not move": işaretleme oda değişikliğinden sonra uygulanır (aynı kayıtta işaretleyip oda değiştirmek engellenmez)
                if ($request->has('is_room_locked') && (bool) $reservation->fresh()->is_room_locked !== $request->boolean('is_room_locked')) {
                    $reservation->fresh()->update(['is_room_locked' => $request->boolean('is_room_locked'), 'updated_by' => $request->user()->id]);
                }
                $this->auditManual($reservation, $oldNights, $data);
                $this->auditCreditLimit($reservation, $oldLimit, $data);
                $this->saveExtras($reservation->fresh(), $data);
                $after = $reservation->fresh();
                $this->guardrail($after, $data, $request);
                // Kapasite ReservationService'te (HATA-26). Fiyat kodu kuralları yalnız ilgili alan değiştiyse (EKSIK-29)
                $sale = $before !== $key($after);
                if ($sale || $firmsBefore !== $firms($after)) {
                    app(BookingRules::class)->assertRate($after, app(Property::class)->current_business_date->toImmutable(), agreementOnly: ! $sale);
                }
            });
        } catch (CurrencyChangeException $e) {
            // "Hayır": hiçbir şey kaydedilmez, form eski fiyat koduyla döner
            return $request->input('currency_change') === '0'
                ? back()->withInput(['rate_code_id' => $reservation->rate_code_id] + $request->except('currency_change'))->with('warning', [__('pms.card.currency_kept')])
                : back()->withInput()->with('currency_question', $e->getMessage());
        } catch (ReservationException $e) {
            return back()->withInput()->withErrors(['reservation' => $e->getMessage()])->with('overbooking', str_starts_with($e->getMessage(), self::OVERBOOK_MARK))
                ->with('rate_rule', str_starts_with($e->getMessage(), BookingRules::RATE_MARK))->with('guardrail', $e instanceof RateGuardrailException ? 'card' : null)
                // "Evet"ten sonra başka engel çıktıysa cevap kaybolmaz: soru işaretli olarak yeniden görünür
                ->with('currency_question', $request->input('currency_change') === '1' ? $service->currencyQuestion($reservation->fresh(), (int) $data['rate_code_id']) : null);
        }

        $fixed = $service->lastFixedExtension;
        $advWarn = $advanced > 0 && ($priceBefore !== $priceKey($reservation->fresh()) || $data['manual_amount'] !== null);

        return redirect()->route('reservations.edit', $reservation)->with('status', __('pms.card.saved', ['no' => $reservation->confirmation_number])
            .($fixed ? ' '.__('pms.card.fixed_extended', ['nights' => $fixed['nights'], 'total' => number_format($fixed['total'], 2, ',', '.')]) : '')
            .($advWarn ? ' '.__('pms.adv.price_unchanged', ['n' => $advanced]) : ''))
            ->with('warning', array_merge($service->takeWarnings(), LinkedGuestRules::warnings($reservation->fresh())));   // HATA-117
    }

    /** @return array<string, float> gelmemiş gecelerin tutarı (tarih => tutar) */
    private function expectedAmounts(Reservation $reservation): array
    {
        return $reservation->nightRows()->where('status', 'expected')->orderBy('stay_date')->get()
            ->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all();
    }

    /** HATA-91: kredi limiti değişikliği denetim kaydına. */
    private function auditCreditLimit(Reservation $reservation, ?array $old, array $data): void
    {
        $old = ['credit_limit' => ($old[0] ?? null) !== null ? round((float) $old[0], 2) : null, 'unlimited' => (bool) ($old[1] ?? false)];
        $fresh = $reservation->fresh();
        $new = ['credit_limit' => $fresh->credit_limit !== null ? round((float) $fresh->credit_limit, 2) : null, 'unlimited' => (bool) $fresh->credit_limit_unlimited];
        if ((array_key_exists('credit_limit', $data) || array_key_exists('credit_limit_unlimited', $data)) && $old !== $new) {
            Audit::record('reservation', $reservation->id, 'credit_limit_changed', $old, $new, null, $reservation->property_id);
        }
    }

    /** HATA-95: kart elle fiyatı denetim kaydına (eski gece tutarları → yeni tutar ve neden). */
    private function auditManual(Reservation $reservation, array $oldNights, array $data): void
    {
        if (($data['manual_amount'] ?? null) === null) {
            return;
        }
        Audit::record('reservation', $reservation->id, 'manual_price_set', $oldNights ?: null, ['manual_amount' => round((float) $data['manual_amount'], 2),
            'reason_code_id' => (int) $data['manual_reason_code_id'], 'nights' => $this->expectedAmounts($reservation->fresh())], null, $reservation->property_id);
    }

    /** SORU-19/3d: elle fiyat girildiyse gecelerin tutarı fiyat sınırına göre denetlenir (sınır dışı → amir onayı ve neden). */
    private function guardrail(Reservation $reservation, array $data, Request $request): void
    {
        if (($data['manual_amount'] ?? null) === null) {
            return;
        }
        $nights = $reservation->nightRows()->where('status', 'expected')->get()->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all();
        $guard = app(RateGuardrailService::class);
        if ($guard->violations((int) $reservation->property_id, $reservation->room_type_id, $reservation->rate_code_id, $nights) !== []) {
            $guard->assert((int) $reservation->property_id, $reservation->room_type_id, $reservation->rate_code_id, $nights,
                (int) $reservation->id, RateGuardrailService::overrideReason($request), $request->user()->id);
        }
    }

    /** Profil arama (misafir, şirket, acente) — kartın misafir kutusu için; en çok 15 sonuç. */
    /**
     * HATA-61: kartta geliş tarihi, misafir, firma ya da acenta değişince anlaşmalı fiyat önerisi yenilenir.
     * [profile_id => [rate_code_id, …]] (gösterim sırasıyla); yalnız bu otelin profilleri.
     */
    public function negotiated(Request $request): JsonResponse
    {
        $p = app(Property::class);
        $d = $request->validate(['profiles' => ['nullable', 'array', 'max:10'], 'profiles.*' => ['nullable', 'integer'], 'arrival' => ['nullable', 'string', 'max:10']]);
        $arrival = BusinessDateInput::parse((string) ($d['arrival'] ?? ''), $p->current_business_date->toImmutable())?->toDateString()
            ?? $p->current_business_date->toDateString();
        $ids = Profile::where('property_id', $p->id)->whereIn('id', array_map('intval', array_filter($d['profiles'] ?? [])))->pluck('id')->all();

        return response()->json((object) app(ProfileExtrasService::class)->negotiatedFor($p->id, $ids, $arrival));
    }

    public function profiles(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $types = $request->query('type') === 'company' ? ['company', 'travel_agent', 'agent', 'source'] : ['individual'];
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        return response()->json(Profile::query()->where('property_id', app(Property::class)->id)->whereIn('type', $types)
            ->where(fn ($w) => ProfileService::whereNameOrDocument($w, $q))   // EKSIK-54: TC / pasaport no ile de
            ->where('status', '!=', 'inactive')->whereNull('merged_into_id')
            ->orderBy('display_name')->limit(15)->get(['id', 'display_name', 'nationality_code', 'type', 'status', 'blacklist_reason']));
    }

    private function validated(Request $request, ?Reservation $reservation): array
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        foreach (['arrival_date', 'departure_date'] as $field) {
            $parsed = BusinessDateInput::parse($request->input($field), $bd);
            $request->merge([$field => $parsed?->toDateString() ?? $request->input($field)]);
        }
        $own = fn (string $table) => Rule::exists($table, 'id')->where('property_id', $property->id);
        // HATA-28: pasif / silinmiş kod yeni seçilemez; rezervasyonun kendi (eski) kodu kalabilir
        $active = fn (string $table, string $field) => Rule::exists($table, 'id')->where('property_id', $property->id)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('is_active', true)->whereNull('deleted_at'))->orWhere('id', (int) ($reservation?->{$field} ?? 0)));

        $data = $request->validate([
            'profile_id' => ['nullable', 'integer', $own('pms_profiles'), new NotMergedProfile],
            'last_name' => [Rule::requiredIf(! $reservation && ! $request->input('profile_id')), 'nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'nationality_code' => ['nullable', Rule::exists('pms_countries', 'code')],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:190'],
            'arrival_date' => ['required', 'date'],
            'departure_date' => ['required', 'date', 'after_or_equal:arrival_date'],
            'adults' => ['required', 'integer', $reservation?->share_group_id ? 'min:0' : 'min:1', 'max:20'],   // Suite8: 0 yetişkin yalnız paylaşımda (çift fiyatı bölmek)
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'child_band_1' => ['nullable', 'integer', 'min:0', 'max:20'], 'child_band_2' => ['nullable', 'integer', 'min:0', 'max:20'],
            'child_band_3' => ['nullable', 'integer', 'min:0', 'max:20'], 'child_other' => ['nullable', 'integer', 'min:0', 'max:20'],
            'room_type_id' => ['required', 'integer', $active('pms_room_types', 'room_type_id')],
            'room_id' => ['nullable', 'integer', $own('pms_rooms'), function ($attribute, $value, $fail) use ($request) {
                // Oda, kartta seçili oda tipinden olmalı (ekrandaki liste de tipe göre süzülür)
                $room = DB::table('pms_rooms')->where('id', $value)->first(['number', 'room_type_id']);
                if ($room && (int) $room->room_type_id !== (int) $request->input('room_type_id')) {
                    $fail(__('pms.card.room_type_mismatch', ['room' => $room->number, 'type' => DB::table('pms_room_types')->where('id', $room->room_type_id)->value('code')]));
                }
            }],
            'rate_code_id' => ['required', 'integer', $active('pms_rate_codes', 'rate_code_id')],
            'promotion_id' => ['nullable', 'integer', $active('pms_promotions', 'promotion_id')],   // SORU-19 / 3b
            'early_late_policy_id' => ['nullable', 'integer', $own('pms_early_late_policies')->whereNull('deleted_at')],   // boş = fiyat kodu / varsayılan
            'manual_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'manual_reason_code_id' => ['nullable', 'integer', Rule::requiredIf(fn () => $request->filled('manual_amount') && Gate::allows('permission', 'reservations.rate_override')),
                Rule::exists('pms_reason_codes', 'id')->where('property_id', $property->id)->where('category', 'rate_override')],
            'reservation_type_id' => ['required', 'integer', $active('pms_reservation_types', 'reservation_type_id')],
            'market_segment_id' => ['required', 'integer', $own('pms_market_segments')],
            'source_code_id' => ['required', 'integer', $own('pms_source_codes')],
            'company_profile_id' => ['nullable', 'integer', $own('pms_profiles'), new NotMergedProfile],
            'agent_profile_id' => ['nullable', 'integer', $own('pms_profiles'), new NotMergedProfile],
            'guarantee_type' => ['required', Rule::in(self::GUARANTEES)],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'credit_limit_unlimited' => ['boolean'],
            'pos_discount_code' => ['nullable', 'string', Rule::exists('pms_pos_discounts', 'code')->where('property_id', $property->id)],
            'pbx_cos' => ['nullable', 'string', Rule::exists('pms_pbx_rights', 'code')->where('property_id', $property->id)->where('kind', 'cos')],
            'room_charges_allowed' => ['boolean'], 'is_walk_in' => ['boolean'], 'is_day_use' => ['boolean'], 'is_room_locked' => ['boolean'],
            'wants_turndown' => ['nullable', 'boolean'],   // Turndown: yeni rezervasyonda boş = profilden
            'eta' => ['nullable', 'date_format:H:i'], 'etd' => ['nullable', 'date_format:H:i'],
            'features' => ['nullable', 'array'], 'features.*' => ['integer', Rule::exists('pms_room_features', 'id')->where('property_id', $property->id)],
            'card_holder' => ['nullable', 'string', 'max:150'], 'card_brand' => ['nullable', Rule::in(ReservationExtrasService::CARD_BRANDS)],
            'card_last4' => ['nullable', 'regex:/^\d{4}$/'], 'card_expiry' => ['nullable', 'regex:#^(0[1-9]|1[0-2])/\d{2}$#'],
            'room_move_reason_id' => ['nullable', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $property->id)->where('category', 'room_move')],
            ...WaitlistController::rules((int) $property->id, $reservation),   // Suite8 Waitlist: öncelik ve neden
            'guest_comments' => ['nullable', 'string', 'max:2000'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            // SORU-13: muafiyet yalnız yetkiyle ve ayar açıkken değişir; yeni rezervasyonda boş = profilden gelir
            'tax_exemption_id' => self::exemptionEditable($request) ? ['nullable', 'integer', Rule::exists('pms_tax_exemptions', 'id')->where('property_id', $property->id)
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) ($reservation?->tax_exemption_id ?? 0)))] : ['prohibited'],
        ], ['card_last4.regex' => __('pms.card.cc_last4_only')], [
            ...WaitlistController::labels(), 'last_name' => __('pms.card.last_name'), 'arrival_date' => __('pms.res.arrival'), 'departure_date' => __('pms.res.departure'),
            'adults' => __('pms.card.adults'), 'room_type_id' => __('pms.res.room_type'), 'rate_code_id' => __('pms.res.rate_code'),
            'reservation_type_id' => __('pms.card.reservation_type'), 'market_segment_id' => __('pms.card.market'), 'source_code_id' => __('pms.card.source'),
            'tax_exemption_id' => __('pms.tax_ex.field'), 'early_late_policy_id' => __('pms.elf.policy'), 'manual_amount' => __('pms.card.manual_amount'), 'manual_reason_code_id' => __('pms.card.manual_reason'),
        ]) + ['manual_amount' => null, 'manual_reason_code_id' => null, 'room_charges_allowed' => $request->boolean('room_charges_allowed'), 'is_walk_in' => $request->boolean('is_walk_in'),
            'is_day_use' => $request->boolean('is_day_use'), 'features_sent' => $request->boolean('features_sent'), 'card_remove' => $request->boolean('card_remove')];

        if (array_sum(ChildCategories::fromInput($data) ?? []) > 20) {
            throw ValidationException::withMessages(['children' => __('pms.child.err_total', ['max' => 20])]);
        }

        if (! ($reservation ? $reservation->status === 'waitlist' : $request->boolean('waitlist'))) {   // yalnız bekleme listesindeyken
            unset($data['waitlist_priority'], $data['waitlist_reason_code_id']);
        }
        if (($data['wants_turndown'] ?? null) === null) {
            unset($data['wants_turndown']);
        } else {
            $data['wants_turndown'] = (bool) $data['wants_turndown'];
        }

        // EKSIK-105: günübirlik (Suite8 day use) rezervasyonda çıkış = giriş (tek "gece" fiyatı); günübirlik değilse çıkış girişten sonra
        if ($data['is_day_use']) {
            $data['departure_date'] = $data['arrival_date'];
        } elseif ($data['departure_date'] === $data['arrival_date']) {
            throw ValidationException::withMessages(['departure_date' => __('pms.card.err_same_day')]);
        }

        // HATA-91: kredi limiti yalnız yetkiyle (yetkisizden gelen değer yok sayılır). SORU-21: boş = varsayılan limit; "Kredi limiti yok"
        // işareti ya da 0 = bu rezervasyon limitsiz (varsayılandan muaf)
        if (! Gate::allows('permission', 'cashiering.credit_limit_edit')) {
            unset($data['credit_limit'], $data['credit_limit_unlimited']);
        } elseif (array_key_exists('credit_limit', $data) || array_key_exists('credit_limit_unlimited', $data)) {
            [$data['credit_limit'], $data['credit_limit_unlimited']] = CreditLimitService::normalizeInput($data['credit_limit'] ?? null, (bool) ($data['credit_limit_unlimited'] ?? false));
        }

        // HATA-95: elle fiyat yalnız fiyat değiştirme yetkisiyle. Yetkisiz kullanıcıdan gelen değer gecelerin tutarını değiştirmiyorsa
        // sessizce yok sayılır, değiştiriyorsa reddedilir.
        if ($data['manual_amount'] !== null && ! Gate::allows('permission', 'reservations.rate_override')) {
            $amounts = $reservation ? array_unique(array_values($this->expectedAmounts($reservation))) : [];
            if (count($amounts) !== 1 || round((float) $amounts[0], 2) !== round((float) $data['manual_amount'], 2)) {
                throw ValidationException::withMessages(['manual_amount' => __('pms.card.manual_forbidden')]);
            }
            $data['manual_amount'] = $data['manual_reason_code_id'] = null;
        }

        return $data;
    }

    /**
     * Karttan gelen çocuk dağılımı. Yalnız çocuk sayısı gönderen eski istek: sayı değişmediyse dağılım korunur, değiştiyse (yaş
     * bilinmediğinden) hepsi CA1.
     *
     * @return array<int, int>
     */
    private function childBands(array $data, ?Reservation $reservation): array
    {
        $current = $reservation?->childBands() ?? [];

        return ChildCategories::fromInput($data, $current)
            ?? ((int) ($data['children'] ?? 0) === array_sum($current) ? $current : [1 => (int) ($data['children'] ?? 0)]);
    }

    /** Kartta düzenlenen rezervasyon alanları (tarih, oda ve fiyat servis tarafından işlenir). */
    private function fields(array $data): array
    {
        return array_intersect_key($data, array_flip(['room_type_id', 'rate_code_id', 'adults', 'reservation_type_id', 'market_segment_id',
            'source_code_id', 'company_profile_id', 'agent_profile_id', 'guarantee_type', 'credit_limit', 'credit_limit_unlimited', 'pos_discount_code', 'pbx_cos', 'room_charges_allowed', 'is_walk_in', 'is_day_use', 'wants_turndown', 'eta', 'etd',
            'guest_comments', 'internal_notes', 'tax_exemption_id', 'promotion_id', 'early_late_policy_id', 'waitlist_priority', 'waitlist_reason_code_id']));
    }

    /** SORU-13: kartta muafiyet alanı (genel ayar açık ve reservations.tax_exemption yetkisi). */
    public static function exemptionEditable(?Request $request = null): bool
    {
        return TaxExemptionService::enabled((int) app(Property::class)->id)
            && Gate::forUser(($request ?? request())->user())->allows('permission', 'reservations.tax_exemption');
    }

    /** Karttan ve "Yeni rezervasyonla paylaş" ekranından yeni misafir profili. */
    public static function newGuest(int $propertyId, array $data, int $userId): int
    {
        $last = trim($data['last_name']);
        $first = trim((string) ($data['first_name'] ?? ''));
        $profile = Profile::create([
            'property_id' => $propertyId, 'type' => 'individual', 'last_name' => $last, 'first_name' => $first ?: null,
            'display_name' => $first ? "{$last}, {$first}" : $last, 'nationality_code' => $data['nationality_code'] ?? null,
            'created_by' => $userId, 'updated_by' => $userId,
        ]);
        foreach (['phone' => 'phone', 'email' => 'email'] as $field => $type) {
            if (! empty($data[$field])) {
                $profile->communications()->create(['type' => $type, 'value' => $data[$field], 'is_primary' => true,   // HATA-122: kopya aramasında bulunur
                    'value_normalized' => $type === 'email' ? mb_strtolower(trim($data[$field])) : Phone::normalize($data[$field], $propertyId)]);   // Düşük (c)
            }
        }

        return $profile->id;
    }

    /** Paylaşımlı oda: onay numarasıyla girilen rezervasyonla aynı odayı paylaş. */
    public function share(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        $no = trim((string) $request->validate(['partner' => ['required', 'string', 'max:30']], [], ['partner' => __('pms.res.conf_no')])['partner']);
        $price = $this->sharePrice($request);
        $partner = Reservation::query()->where('property_id', $reservation->property_id)->where('confirmation_number', $no)->first();
        if (! $partner) {
            return back()->with('error', __('pms.share.not_found', ['no' => $no]));
        }
        try {
            $service->share($reservation, $partner, $request->user()->id, $price, $request->boolean('share_master'));
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.share.done', ['no' => $partner->confirmation_number]))->with('warning', $service->takeWarnings());
    }

    /** Suite8 Master Share / Independent Share: kurulmuş paylaşımın türü iki yöne çevrilir. */
    public function shareRole(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        $role = $request->validate(['share_role' => ['required', Rule::in(['master', 'independent'])]], [], ['share_role' => __('pms.share.type')])['share_role'];
        try {
            $service->changeShareRole($reservation, $role === 'master', $request->user()->id);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.share.role_saved.'.$role));
    }

    /** SORU-49 (Suite8 Shares → Spread Price / Full Price): kurulmuş paylaşımın fiyat seçimi. */
    public function sharePrices(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        abort_unless(Gate::allows('permission', 'reservations.rate_override'), 403);
        if ($price = $this->sharePrice($request)) {
            try {
                $service->changeShareRate($reservation, $price, $request->user()->id);
            } catch (ReservationException $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        return back()->with('status', __('pms.share.price_saved'))->with('warning', $service->takeWarnings());
    }

    /** Paylaşım fiyatı seçimi; fiyat değiştirme yetkisi olmayandan gelen seçim yok sayılır. null = değişmez. */
    private function sharePrice(Request $request): ?string
    {
        $price = $request->validate(['share_price' => ['nullable', Rule::in(['keep', ...ShareRate::CHOICES])]], [], ['share_price' => __('pms.share.price')])['share_price'] ?? null;

        return $price === 'keep' || ! Gate::allows('permission', 'reservations.rate_override') ? null : $price;
    }

    /** Bloğa bağla: uygun bloklardan seçilen; "yine de" (overbooking) isteği seçimi adreste taşır. */
    public function attachBlock(Request $request, Reservation $reservation, BlockService $blocks): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        $data = $request->validate(['block_id' => ['required', 'integer'], 'use_block_rate' => ['nullable', 'boolean']], [], ['block_id' => __('pms.block.attach_to'), 'use_block_rate' => __('pms.block.use_rate')]);
        $rate = $request->boolean('use_block_rate');
        try {
            $done = $blocks->attach($reservation, (int) $data['block_id'], $rate, $request->user()->id, $request->input('currency_change') === '1');
        } catch (CurrencyChangeException $e) {
            return back()->with('error', $e->getMessage())->with('currency_retry', route('reservations.block.attach', [$reservation, 'block_id' => $data['block_id'], 'use_block_rate' => 1, 'currency_change' => 1]));
        } catch (ReservationException $e) {
            return $this->overbookRetry($e, route('reservations.block.attach', [$reservation, 'block_id' => $data['block_id'], 'use_block_rate' => (int) $rate]
                + ($request->input('currency_change') === '1' ? ['currency_change' => 1] : [])));
        }

        return back()->with('status', $done['message'])->with('warning', $done['warnings']);
    }

    public function detachBlock(Request $request, Reservation $reservation, BlockService $blocks): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        try {
            $message = $blocks->detach($reservation, $request->user()->id);
        } catch (ReservationException $e) {
            return $this->overbookRetry($e, route('reservations.block.detach', $reservation), 'DELETE');
        }

        return back()->with('status', $message);
    }

    /** Hata iletisi; overbooking'e düştüyse yetkiliye "yine de" düğmesi. */
    private function overbookRetry(ReservationException $e, string $url, ?string $method = null): RedirectResponse
    {
        $retry = str_starts_with($e->getMessage(), self::OVERBOOK_MARK) && Gate::allows('permission', 'reservations.overbooking') ? $url : null;

        return back()->with('error', $e->getMessage())->with('overbook_retry', $retry)->with('overbook_method', $retry ? $method : null);
    }

    /**
     * Routing (Fidelio Billing Instructions): fatura talimatı ya da departman kodu → bu rezervasyonun başka penceresi, başka rezervasyon ya da hesap.
     */
    public function addRouting(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        $p = $reservation->property_id;
        $bd = app(Property::class)->current_business_date->toImmutable();
        foreach (['date_from', 'date_to'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);
        }
        $data = $request->validate([
            'billing_instruction_code_id' => ['nullable', 'required_without:code', 'integer', Rule::exists('pms_billing_instruction_codes', 'id')->where('property_id', $p)],
            'code' => ['nullable', 'string', Rule::exists('pms_transaction_codes', 'code')->where('property_id', $p)],
            'target_type' => ['required', Rule::in(['window', 'reservation', 'folio'])],
            'target_window' => ['nullable', 'required_if:target_type,window', 'integer', 'between:2,8'],
            'target' => ['nullable', 'required_unless:target_type,window', 'string', 'max:30'],
            'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', Rule::when($request->filled('date_from'), ['after_or_equal:date_from'])],   // HATA-138
        ], [], ['billing_instruction_code_id' => __('pms.routing.instruction'), 'code' => __('pms.billing.department_code'), 'target' => __('pms.routing.target')]);
        $rule = ['property_id' => $p, 'source_reservation_id' => $reservation->id, 'target_type' => $data['target_type'], 'is_active' => true,
            'billing_instruction_code_id' => $data['billing_instruction_code_id'] ?? null, 'date_from' => $data['date_from'] ?? null, 'date_to' => $data['date_to'] ?? null,
            'transaction_code_id' => ! empty($data['code']) ? DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', $data['code'])->value('id') : null,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()];
        if ($data['target_type'] === 'window') {
            $rule['target_window'] = (int) $data['target_window'];
        } elseif ($data['target_type'] === 'reservation') {
            $rule['target_reservation_id'] = Reservation::query()->where('property_id', $p)->where('confirmation_number', trim($data['target']))
                ->whereIn('status', ['confirmed', 'in_house'])->where('id', '!=', $reservation->id)->value('id')
                ?? back()->withInput()->withErrors(['target' => __('pms.share.not_found', ['no' => $data['target']])])->throwResponse();
        } else {
            $rule['target_folio_id'] = DB::table('pms_folios')->where('property_id', $p)->where('folio_number', trim($data['target']))->whereNull('reservation_id')
                ->where('status', 'open')->value('id') ?? back()->withInput()->withErrors(['target' => __('pms.routing.no_account', ['no' => $data['target']])])->throwResponse();
        }
        DB::table('pms_routing_rules')->insert($rule);

        return back()->with('status', __('pms.routing.added'));
    }

    public function removeRouting(Reservation $reservation, int $rule): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        abort_unless(DB::table('pms_routing_rules')->where('source_reservation_id', $reservation->id)->where('id', $rule)->exists(), 404);   // Düşük (b)
        DB::table('pms_routing_rules')->where('source_reservation_id', $reservation->id)->where('id', $rule)->update(['is_active' => false, 'updated_at' => now()]);

        return back()->with('status', __('pms.routing.removed'));
    }

    public function unshare(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation);
        try {
            $service->unshare($reservation, $request->user()->id);
        } catch (ReservationException $e) {
            // Ayrılan misafir bir oda daha tutar: overbooking'e düşerse yetkili "yine de" ile onaylar
            $retry = str_starts_with($e->getMessage(), self::OVERBOOK_MARK) && Gate::allows('permission', 'reservations.overbooking')
                ? route('reservations.unshare', $reservation) : null;

            return back()->with('error', $e->getMessage())->with('overbook_retry', $retry)->with('overbook_method', $retry ? 'DELETE' : null);
        }

        return back()->with('status', __('pms.share.removed'))->with('warning', $service->takeWarnings());
    }

    /**
     * B6: rezervasyonun odasına bağlı odalar ve konaklama tarihlerinde o odalardaki rezervasyonlar (aile / grup bağlantılı oda isteği).
     *
     * @return list<array{number: string, stays: Collection<int, object>}>
     */
    private function connectedStays(int $p, Reservation $reservation): array
    {
        if (! $reservation->exists || ! $reservation->room_id) {
            return [];
        }

        return RoomConnections::of($p, (int) $reservation->room_id)->map(fn ($room) => ['number' => $room->number,
            'stays' => DB::table('pms_reservations as r')->leftJoin('pms_profiles as g', 'g.id', '=', 'r.profile_id')->where('r.room_id', $room->id)
                ->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->where('r.arrival_date', '<', $reservation->departure_date->toDateString())
                ->where('r.departure_date', '>', $reservation->arrival_date->toDateString())->orderBy('r.arrival_date')
                ->get(['r.id', 'r.confirmation_number', 'r.status', 'r.arrival_date', 'r.departure_date', 'g.display_name'])])->values()->all();
    }

    /**
     * Başka rezervasyona atanmış odalar (oda listesinde "atanmış" görünür, seçilemez; tarih değişince ekranda yeniden süzülür). Kayıttaki
     * denetimle aynı kural (ReservationService::assignRoom): iptal edilmemiş gece, rezervasyon onaylı / içeride / kesin olmayan; aynı
     * paylaşım grubu sayılmaz. İş gününden sonraki 400 gün.
     *
     * @return array<int, list<array{0: string, 1: string, 2: string}>> oda → [ilk gece, son gece, onay no]
     */
    private function bookedRooms(int $propertyId, Reservation $reservation): array
    {
        $bd = app(Property::class)->current_business_date->toDateString();
        $rows = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $propertyId)->whereNotNull('n.room_id')->where('n.status', '<>', 'cancelled')
            ->whereIn('r.status', ['confirmed', 'in_house', 'tentative'])
            ->whereBetween('n.stay_date', [$bd, CarbonImmutable::parse($bd)->addDays(400)->toDateString()])
            ->when($reservation->exists, fn ($q) => $q->where('r.id', '<>', $reservation->id))
            ->when($reservation->share_group_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('r.share_group_id')->orWhere('r.share_group_id', '<>', $reservation->share_group_id)))
            ->groupBy('n.room_id', 'r.id', 'r.confirmation_number')
            ->selectRaw('n.room_id, r.confirmation_number, MIN(n.stay_date) AS first_night, MAX(n.stay_date) AS last_night')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->room_id][] = [substr((string) $row->first_night, 0, 10), substr((string) $row->last_night, 0, 10), (string) $row->confirmation_number];
        }

        return $out;
    }

    /**
     * Suite8 Reservation 2 → "Do not copy multi guests to add on reservation" (otelde kapalı, yani kopyalanır): kopyalanan rezervasyonun ek
     * misafirleri (refakatçi / çocuk, yaşıyla) yeni rezervasyona bağlanır. Ek misafir profilleri kapalıysa ya da ayar kapalıysa kopyalanmaz.
     */
    private function copyGuests(Reservation $reservation, int $sourceId, ?int $userId): void
    {
        $options = ReservationOptions::get((int) $reservation->property_id);
        if (! $sourceId || ! $options['copy_guests_to_add_on'] || ! $options['multiple_guest_profile']
            || ! DB::table('pms_reservations')->where('property_id', $reservation->property_id)->where('id', $sourceId)->exists()) {
            return;
        }
        $rows = DB::table('pms_reservation_guests')->where('reservation_id', $sourceId)->whereNotIn('profile_id', [(int) $reservation->profile_id])
            ->whereIn('role', ReservationGuestService::ROLES)->orderBy('id')->get(['profile_id', 'role', 'age']);
        foreach ($rows as $g) {
            DB::table('pms_reservation_guests')->insertOrIgnore(['reservation_id' => $reservation->id, 'profile_id' => $g->profile_id, 'role' => $g->role, 'age' => $g->age,
                'created_at' => now(), 'updated_at' => now()]);
        }
        if ($rows->isNotEmpty()) {
            Audit::record('reservation', $reservation->id, 'companions_copied', null, ['from_reservation_id' => $sourceId, 'profile_ids' => $rows->pluck('profile_id')->all()],
                null, (int) $reservation->property_id);
        }
    }

    private function card(Reservation $reservation): View
    {
        $p = app(Property::class)->id;
        // Pasif / silinmiş kodlar listede yok; rezervasyonun kendi kodu yine görünür (HATA-28)
        $list = fn (string $table, string $order = 'code', ?string $field = null) => DB::table($table)->where('property_id', $p)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('is_active', true)->whereNull('deleted_at'))->orWhere('id', (int) ($field ? $reservation->{$field} : 0)))
            ->orderBy($order)->get();

        return view('reservations.card', [
            'r' => $reservation,
            'childInputs' => ChildCategories::inputs($p, $reservation->childBands()), 'childSuggest' => ChildCategories::suggest($reservation),
            'roomTypes' => $list('pms_room_types', 'sort', 'room_type_id'), 'rateCodes' => $list('pms_rate_codes', 'code', 'rate_code_id'),
            'promotions' => $list('pms_promotions', 'code', 'promotion_id'), 'types' => $list('pms_reservation_types', 'code', 'reservation_type_id'),
            'earlyLatePolicies' => DB::table('pms_early_late_policies')->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'segments' => $list('pms_market_segments'), 'sources' => $list('pms_source_codes'),
            'pbxRights' => DB::table('pms_pbx_rights')->where('property_id', $p)->where('kind', 'cos')->where('is_active', true)->orderBy('sort')->get(['code', 'name']),
            'pbxDefault' => ($pbx = DB::table('pms_pbx_interfaces')->where('property_id', $p)->where('is_active', true)->first(['checkin_right'])) ? (string) $pbx->checkin_right : null,
            'discounts' => DB::table('pms_pos_discounts')->where('property_id', $p)->where('is_active', true)->orderBy('sort')->get(['code', 'name']),
            'rooms' => DB::table('pms_rooms')->where('property_id', $p)->where('is_active', true)->orderBy('number')->get(['id', 'number', 'room_type_id', 'fo_status', 'hk_status']),
            'booked' => $this->bookedRooms($p, $reservation),
            'connections' => RoomConnections::map($p),   // B6: bağlantılı odalar
            'connectedStays' => $this->connectedStays($p, $reservation),
            'waitReasons' => WaitlistController::reasons((int) $p, array_filter([$reservation->waitlist_reason_code_id])),
            'openTraces' => $reservation->exists ? DB::table('pms_traces')->where('traceable_type', Reservation::class)->where('traceable_id', $reservation->id)->whereIn('status', ['open', 'in_progress'])->count() : 0,
            'countries' => DB::table('pms_countries')->orderBy('code')->get(['code', 'name_en', 'name_tr']),
            'firms' => Profile::where('property_id', $p)->whereIn('type', ['company', 'travel_agent', 'agent', 'source'])->orderBy('display_name')->get(['id', 'display_name', 'type']),
            // Anlaşmalı fiyatlar: firma / acenta / misafir seçilince fiyat kodu listesinin başında önerilir (Suite8 Negotiated Rates)
            'negotiated' => app(ProfileExtrasService::class)->negotiatedFor($p,
                Profile::where('property_id', $p)->whereIn('type', ['company', 'travel_agent', 'agent', 'source'])->pluck('id')->push($reservation->profile_id)->all(),
                ($reservation->arrival_date ?? app(Property::class)->current_business_date)->toDateString()),
            'companions' => $reservation->exists ? app(ReservationGuestService::class)->list($reservation) : collect(),   // beraberindeki misafirler
            'linked' => Profile::whereIn('id', array_filter([$reservation->company_profile_id, $reservation->agent_profile_id,
                $reservation->source_profile_id, $reservation->group_profile_id]))->get(),
            'boards' => DB::table('pms_packages')->where('property_id', $p)->where('type', 'board')->whereNull('deleted_at')->orderBy('id')->get(),
            'changes' => $reservation->exists ? DB::table('pms_audit_logs as a')->leftJoin('pms_users as u', 'u.id', '=', 'a.user_id')->where('a.auditable_type', 'reservation')
                ->where('a.auditable_id', $reservation->id)->where('a.action', '!=', 'created')->orderByDesc('a.id')->limit(50)->get(['a.*', 'u.username']) : collect(),
            'history' => $reservation->exists ? DB::table('pms_reservation_status_logs')->where('reservation_id', $reservation->id)->orderBy('id')->get() : collect(),
            'currencies' => DB::table('pms_currencies')->where('is_active', true)->orderBy('sort')->orderBy('code')->pluck('code'),
            'fixedCharges' => $reservation->exists ? DB::table('pms_fixed_charges as f')->join('pms_transaction_codes as t', 't.id', '=', 'f.transaction_code_id')
                ->where('f.reservation_id', $reservation->id)->orderBy('f.date_from')->orderBy('f.id')->get(['f.*', 't.code', 't.name as code_name']) : collect(),
            'rebates' => $reservation->exists ? DB::table('pms_reservation_rebates as rr')->join('pms_rebate_codes as c', 'c.id', '=', 'rr.rebate_code_id')
                ->where('rr.reservation_id', $reservation->id)->orderBy('rr.id')->get(['rr.*', 'c.code', 'c.name', 'c.is_active']) : collect(),   // Suite8 Rebate
            'rebateCodes' => DB::table('pms_rebate_codes')->where('property_id', $p)->where('is_active', true)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'chargeCodes' => DB::table('pms_transaction_codes')->where('property_id', $p)->whereNotIn('type', ['payment', 'deposit'])->where('is_discount', false)
                ->where('is_active', true)->where('manual_post_allowed', true)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'default_price']),
            'roomFeatures' => DB::table('pms_room_features')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name']),
            'selectedFeatures' => $reservation->exists ? app(ReservationExtrasService::class)->features($reservation) : [],
            'matchingRooms' => $reservation->exists && ! in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)
                ? app(ReservationExtrasService::class)->matchingRooms($p, (int) $reservation->room_type_id,
                    $reservation->arrival_date->toDateString(), $reservation->departure_date->toDateString(),
                    app(ReservationExtrasService::class)->features($reservation), $reservation->id) : collect(),
            'card' => $reservation->payment_token_id ? DB::table('pms_payment_tokens')->where('id', $reservation->payment_token_id)->first(['brand', 'last4', 'expiry_month', 'expiry_year', 'holder_name']) : null,
            'routings' => $reservation->exists ? DB::table('pms_routing_rules as r')->leftJoin('pms_billing_instruction_codes as b', 'b.id', '=', 'r.billing_instruction_code_id')
                ->leftJoin('pms_transaction_codes as tc', 'tc.id', '=', 'r.transaction_code_id')->leftJoin('pms_reservations as tr', 'tr.id', '=', 'r.target_reservation_id')
                ->leftJoin('pms_folios as tf', 'tf.id', '=', 'r.target_folio_id')->where('r.source_reservation_id', $reservation->id)->where('r.is_active', true)
                ->where(fn ($q) => $q->whereNotNull('r.billing_instruction_code_id')->orWhereNotNull('r.transaction_code_id')->orWhere('r.is_share', true))
                ->get(['r.id', 'r.is_share', 'r.target_type', 'r.target_window', 'r.date_from', 'r.date_to', 'b.code as instruction', 'b.name as instruction_name', 'b.department_codes',
                    'tc.code as dept_code', 'tr.confirmation_number as target_reservation', 'tf.folio_number as target_folio', 'tf.name as target_folio_name']) : collect(),
            'instructions' => DB::table('pms_billing_instruction_codes')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name', 'department_codes']),
            'windowTypes' => FolioService::windowTypeNames($p),   // SORU-19 / 6, düşük m: sistem tipleri kullanıcının dilinde
            'sharePartners' => $reservation->exists && $reservation->share_group_id ? DB::table('pms_reservations as r')->join('pms_profiles as g', 'g.id', '=', 'r.profile_id')
                ->where('r.share_group_id', $reservation->share_group_id)->where('r.id', '<>', $reservation->id)->orderBy('r.id')
                ->get(['r.id', 'r.confirmation_number', 'r.status', 'r.share_role', 'g.display_name']) : collect(),
            'shareDoubled' => $reservation->exists ? ShareRate::doubled($reservation) : ['nights' => 0, 'total' => 0.0],   // SORU-49
            'shareImported' => $reservation->exists && ShareRate::imported($p, $reservation->share_group_id),
            'blockChoices' => $reservation->exists ? app(BlockService::class)->candidates($reservation) : collect(),
            'deposits' => $reservation->exists ? DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->orderBy('due_date')->get() : collect(),
            'opt' => $reservation->exists ? $this->options($reservation) : null,
            'currencies' => DB::table('pms_currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'items' => DB::table('pms_items')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name', 'quantity_total', 'price']),
            'reservationItems' => $reservation->exists ? DB::table('pms_reservation_items as ri')->join('pms_items as i', 'i.id', '=', 'ri.item_id')
                ->where('ri.reservation_id', $reservation->id)->orderBy('ri.date_from')->get(['ri.*', 'i.code', 'i.name']) : collect(),
            'boardElements' => $reservation->exists && $reservation->rateCode?->package_id ? DB::table('pms_package_elements as e')->join('pms_transaction_codes as t', 't.id', '=', 'e.transaction_code_id')
                ->where('e.package_id', $reservation->rateCode->package_id)->get(['e.calc', 'e.amount_adult', 'e.amount_child', 'e.currency_code', 't.code', 't.name']) : collect(),
            'packageWarnings' => $reservation->exists && ! in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true) ? PackagePosting::warnings($reservation) : [],   // HATA-159
            'addonPackages' => $reservation->exists ? DB::table('pms_reservation_packages as rp')->join('pms_packages as pk', 'pk.id', '=', 'rp.package_id')   // HATA-115
                ->where('rp.reservation_id', $reservation->id)->orderBy('rp.date_from')->orderBy('rp.id')->get(['rp.*', 'pk.code', 'pk.name', 'pk.posting_rhythm', 'pk.is_included_in_rate']) : collect(),
            'packageChoices' => DB::table('pms_packages')->where('property_id', $p)->where('type', 'addon')->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'rateReasons' => DB::table('pms_reason_codes')->where('property_id', $p)->where('category', 'rate_override')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'moveReasons' => DB::table('pms_reason_codes')->where('property_id', $p)->where('category', 'room_move')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'amounts' => $reservation->exists ? app(StayAmounts::class)->for($reservation) : null, 'baseCurrency' => app(Property::class)->base_currency,   // Suite8 Show original rate amount / sum of extra charges
            'checkOutTime' => ReservationOptions::officialTimes($p, (bool) $reservation->is_day_use)[1],
            'officialTimes' => [ReservationOptions::officialTimes($p, false), ReservationOptions::officialTimes($p, true)],
            'moveReasonMandatory' => ReservationOptions::get($p)['room_move_reason_mandatory'],
            'exemptions' => self::exemptionEditable() || $reservation->tax_exemption_id
                ? TaxExemptionService::options($p, $reservation->tax_exemption_id) : collect(),
        ]);
    }

    public const OVERBOOK_MARK = BookingRules::OVERBOOK_MARK;

    /**
     * Overbooking denetimi: kayıttan sonra oda tipinin müsaitliği eksiye düştüyse (kesin satış + kesin blok > oda − arızalı) kayıt geri alınır;
     * kullanıcı "yine de kaydet"i işaretlerse kaydedilir. Opsiyon ve sayılmayan rezervasyon tipleri müsaitliği düşürmez, denetlenmez.
     */
    /** Features ve garanti kartı (kartın ana formuyla birlikte kaydedilir). */
    private function saveExtras(Reservation $reservation, array $data): void
    {
        $extras = app(ReservationExtrasService::class);
        if ($data['features_sent'] ?? false) {
            $extras->syncFeatures($reservation, $data['features'] ?? []);
        }
        $extras->saveCard($reservation, $data);
    }

    private function authorizeProperty(Reservation $reservation): void
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
    }

    /** Seçenekler sekmesi (Alt+O) verisi. @return array<string, mixed> */
    private function options(Reservation $r): array
    {
        $p = $r->property_id;
        $of = fn (string $table) => DB::table($table)->where('property_id', $p)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);

        return [
            'alerts' => DB::table('pms_alerts')->where('alertable_type', Reservation::class)->where('alertable_id', $r->id)->where('is_active', true)->orderBy('id')->get(),
            'notes' => DB::table('pms_notes as n')->leftJoin('pms_note_categories as c', 'c.id', '=', 'n.note_category_id')->leftJoin('pms_users as u', 'u.id', '=', 'n.created_by')
                ->where('n.notable_type', Reservation::class)->where('n.notable_id', $r->id)->orderByDesc('n.id')->get(['n.*', 'c.name as category', 'u.username']),
            'specials' => DB::table('pms_reservation_special_requests as x')->join('pms_special_requests as s', 's.id', '=', 'x.special_request_id')
                ->where('x.reservation_id', $r->id)->orderBy('s.code')->get(['x.id', 'x.note', 's.code', 's.name']),
            'amenities' => DB::table('pms_reservation_amenities as x')->join('pms_amenities as a', 'a.id', '=', 'x.amenity_id')
                ->where('x.reservation_id', $r->id)->orderBy('x.deliver_date')->get(['x.*', 'a.code', 'a.name'])
                ->each(fn ($x) => $x->today = app(ReservationOptionsService::class)->amenityDayStatus($r, $x)),
            'transports' => DB::table('pms_reservation_transports as x')->join('pms_transport_types as t', 't.id', '=', 'x.transport_type_id')
                ->where('x.reservation_id', $r->id)->orderBy('x.direction')->orderBy('x.pickup_at')->get(['x.*', 't.code', 't.name']),
            'authorizations' => DB::table('pms_billing_authorizations')->where('reservation_id', $r->id)->orderBy('id')->get(),
            'securities' => DB::table('pms_security_deposits')->where('reservation_id', $r->id)->orderBy('id')->get(),
            // SORU-11b: depozito hareketleri (makbuz) ve kesinti için harcama kodları
            'depositMoves' => DB::table('pms_security_deposit_movements')->where('reservation_id', $r->id)->orderBy('id')->get()->groupBy('security_deposit_id'),
            'withholdCodes' => DB::table('pms_transaction_codes')->where('property_id', $p)->where('is_active', true)->where('type', 'revenue')
                ->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']),
            'noteCategories' => $of('pms_note_categories'), 'specialCodes' => DB::table('pms_special_requests')->where('property_id', $p)->where('is_active', true)
                ->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'amenityCodes' => $of('pms_amenities'), 'transportTypes' => $of('pms_transport_types'),
            'suggestedAuth' => app(ReservationOptionsService::class)->suggestedAuthorization($r),
            'cardAlerts' => app(ReservationOptionsService::class)->messagesFor($r, 'reservation'),
        ];
    }
}
