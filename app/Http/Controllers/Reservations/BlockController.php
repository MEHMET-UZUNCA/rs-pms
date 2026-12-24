<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Support\ProfileOptions;
use App\Domain\Reservations\Exceptions\BlockOverbookingException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\FidelioGroupMembers;
use App\Domain\Reservations\Support\EarlyLateDecision;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use App\Rules\NotMergedProfile;
use App\Support\AmountInput;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Reservation → Block / Group Reservation: blok listesi, blok kartı, kota ve üyeler, kotadan rezervasyon, toplu işlemler. */
class BlockController extends Controller
{
    public function __construct(private readonly BlockService $blocks) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $status = in_array($request->query('status'), ['active', 'cancelled', 'past'], true) ? $request->query('status') : 'active';
        $q = trim((string) $request->query('q', ''));
        $bd = $p->current_business_date->toDateString();

        $rows = DB::table('pms_blocks as b')->leftJoin('pms_profiles as a', 'a.id', '=', 'b.profile_id')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'b.rate_code_id')
            ->where('b.property_id', $p->id)->whereNull('b.deleted_at')
            ->when($status === 'active', fn ($w) => $w->where('b.status', '!=', 'cancelled')->where('b.end_date', '>=', $bd))
            ->when($status === 'past', fn ($w) => $w->where('b.status', '!=', 'cancelled')->where('b.end_date', '<', $bd))
            ->when($status === 'cancelled', fn ($w) => $w->where('b.status', 'cancelled'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('b.code', 'like', "%{$q}%")->orWhere('b.name', 'like', "%{$q}%")->orWhere('a.display_name', 'like', "%{$q}%")))
            ->orderBy('b.start_date')->limit(300)
            ->get(['b.*', 'a.display_name as agent', 'rc.code as rate_code']);
        $counts = DB::table('pms_block_inventory')->whereIn('block_id', $rows->pluck('id'))->groupBy('block_id', 'date')
            ->selectRaw('block_id, SUM(allotted) AS a, SUM(picked_up) AS p')->get()->groupBy('block_id')
            ->map(fn ($days) => ['allotted' => (int) $days->max('a'), 'picked_up' => (int) $days->max('p')]);

        return view('blocks.index', ['rows' => $rows, 'counts' => $counts, 'status' => $status, 'q' => $q, 'selected' => (int) session('selected', 0)]);
    }

    /** Blok kodu biçimine göre öneri (ReservationOptions::blockCode); tesiste kullanılan kodsa 2, 3 … eklenir. */
    private function suggestCode(int $propertyId, int $profileId, string $name, ?string $start): string
    {
        $company = $profileId ? DB::table('pms_profiles')->where('property_id', $propertyId)->where('id', $profileId)->value('display_name') : null;
        $date = $start && $start !== 'x' ? CarbonImmutable::parse($start) : null;
        $base = ReservationOptions::blockCode(ReservationOptions::get($propertyId)['block_code_format'], $company, $name, null, $date);
        if ($base === '') {
            return '';
        }
        $code = $base;
        for ($n = 2; DB::table('pms_blocks')->where('property_id', $propertyId)->where('code', $code)->exists() && $n < 1000; $n++) {
            $code = substr($base, 0, 20 - strlen((string) $n)).$n;
        }

        return $code;
    }

    public function create(Request $request): View
    {
        $type = $request->query('type') === 'allotment' ? 'allotment' : 'group';
        $bd = app(Property::class)->current_business_date;

        return $this->form(new Block(['type' => $type, 'status' => 'tentative', 'block_status' => 'INI', 'start_date' => $bd, 'end_date' => $bd->copy()->addDays(3),
            'include_in_meal_plan' => ReservationOptions::get(app(Property::class)->id)['block_meal_plan_default']]), []);
    }

    public function edit(Block $block): View
    {
        $this->own($block);

        return $this->form($block, BlockService::headerCounts($block->id));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, Block $block): RedirectResponse
    {
        $this->own($block);

        return $this->save($request, $block);
    }

    public function show(Request $request, Block $block): View
    {
        $this->own($block);
        // Fidelio grubundan bağla (docs/28 §28.2 4b): yalnız düzenleme yetkisiyle; grup seçilince üyeleri, otomatik bağlama yok
        $fidelio = Gate::allows('permission', 'reservations.edit') ? FidelioGroupMembers::unlinked($block) : collect();
        $group = trim((string) $request->query('fidelio_group', ''));
        $members = DB::table('pms_reservations as r')->join('pms_profiles as g', 'g.id', '=', 'r.profile_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_room_types as t', 't.id', '=', 'r.room_type_id')
            ->where('r.block_id', $block->id)->orderBy('t.sort')->orderBy('rm.number')->orderBy('r.id')
            ->get(['r.id', 'r.confirmation_number', 'r.status', 'r.arrival_date', 'r.departure_date', 'r.adults', 'r.children', 'g.display_name', 'rm.number as room', 'rm.hk_status', 't.code as room_type']);
        $master = $this->blocks->master($block);
        $routed = $master ? DB::table('pms_routing_rules')->where('target_folio_id', $master->id)->where('is_active', true)->pluck('source_reservation_id')->flip() : collect();

        return view('blocks.show', [
            'block' => $block, 'summary' => $this->blocks->summary($block), 'members' => $members, 'master' => $master, 'routed' => $routed,
            'fidelioGroups' => $fidelio->countBy('group_name')->sortKeys()->all(), 'fidelioGroup' => $group,
            'fidelioMembers' => $group === '' ? collect() : $fidelio->where('group_name', $group)->values(),
            'agent' => $block->profile_id ? DB::table('pms_profiles')->where('id', $block->profile_id)->value('display_name') : null,
            'rate' => DB::table('pms_rate_codes')->where('id', $block->rate_code_id)->first(['code', 'name']),
            'types' => DB::table('pms_reservation_types')->where('property_id', $block->property_id)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'bd' => app(Property::class)->current_business_date,
            'grid' => DB::table('pms_block_inventory')->where('block_id', $block->id)->orderBy('date')->get(['room_type_id', 'date', 'allotted', 'picked_up', 'released', 'rate_override'])
                ->groupBy('room_type_id')->map(fn ($rows) => $rows->keyBy(fn ($r) => substr((string) $r->date, 0, 10))),
        ]);
    }

    /** Kotadan rezervasyon (rooming list). */
    public function pickUp(Request $request, Block $block): RedirectResponse
    {
        $open = DB::table('pms_block_statuses')->where('property_id', $block->property_id)->where('code', $block->block_status)->value('open_for_pickup');
        if ($block->block_status && ! $open) {
            return back()->with('error', __('pms.block.err_pickup', ['code' => $block->block_status]));
        }
        $this->own($block);
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        foreach (['arrival_date', 'departure_date'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);   // Düşük r
        }
        $data = $request->validate([
            'room_type_id' => ['required', 'integer', Rule::exists('pms_block_inventory', 'room_type_id')->where('block_id', $block->id)],
            'count' => ['nullable', 'integer', 'min:0', 'max:200'], 'names' => ['nullable', 'string', 'max:20000'],
            'adults' => ['required', 'integer', 'min:1', 'max:6'],
            'reservation_type_id' => ['required', 'integer', Rule::exists('pms_reservation_types', 'id')->where('property_id', $p->id)],
            'arrival_date' => ['required', 'date'], 'departure_date' => ['required', 'date', 'after:arrival_date'],
        ]);
        try {
            $created = $this->blocks->pickUp($block, (int) $data['room_type_id'], (int) ($data['count'] ?? 0), preg_split('/\R/', (string) ($data['names'] ?? '')), $data, $request->user()->id);
        } catch (ReservationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.block.picked', ['count' => count($created)]));
    }

    /**
     * Fidelio grubundan bağla: seçilen rezervasyonlar bloğa bağlanır (kartın "Bloğa bağla"sı gibi, fiyat değişmez). Yalnız seçilen grubun
     * bağlanmamış üyeleri kabul edilir; başka grubun ya da bağlanamayan rezervasyon ayrı hata satırıdır.
     */
    public function attachGroup(Request $request, Block $block): RedirectResponse
    {
        $this->own($block);
        $data = $request->validate(['fidelio_group' => ['required', 'string', 'max:200'], 'ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']], [], ['fidelio_group' => __('pms.block.fidelio_group.title')]);
        $allowed = FidelioGroupMembers::unlinked($block)->where('group_name', $data['fidelio_group'])->pluck('id')->flip();
        [$done, $errors, $warnings] = [0, [], []];
        foreach (array_unique(array_map('intval', $data['ids'])) as $id) {
            $r = Reservation::query()->where('property_id', $block->property_id)->find($id);
            if (! $r || ! $allowed->has($id)) {
                $errors[] = __('pms.block.fidelio_group.not_member', ['res' => $r->confirmation_number ?? '#'.$id, 'group' => $data['fidelio_group']]);

                continue;
            }
            try {
                $res = $this->blocks->attach($r, (int) $block->id, false, $request->user()->id);
                $done++;
                $warnings = array_merge($warnings, (array) ($res['warnings'] ?? []));
            } catch (ReservationException $e) {
                $errors[] = $r->confirmation_number.': '.$e->getMessage();
            }
        }
        $back = redirect()->route('blocks.show', [$block, 'fidelio_group' => $data['fidelio_group']])->with('status', __('pms.block.fidelio_group.attached', ['count' => $done]));

        return $errors ? $back->with('error', implode(' · ', $errors))->with('warning', $warnings) : $back->with('warning', $warnings);
    }

    /** Toplu işlemler: oda ata, giriş, ana hesaba yönlendir / kaldır. */
    public function bulk(Request $request, Block $block): RedirectResponse
    {
        $this->own($block);
        $data = $request->validate(['action' => ['required', Rule::in(['assign', 'check_in', 'check_out', 'route', 'unroute'])], 'ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']],
            ['ids.required' => __('pms.block.select_members')]);
        $ids = array_map('intval', $data['ids']);
        $user = $request->user()->id;
        switch ($data['action']) {
            case 'assign':
                $r = $this->blocks->autoAssign($block, $ids, $user);

                $back = back()->with('status', __('pms.block.assigned', ['count' => $r['assigned']]));

                return $r['skipped'] ? $back->with('error', __('pms.block.no_room_for', ['list' => implode(', ', $r['skipped'])])) : $back;
            case 'check_in':
            case 'check_out':
                $in = $data['action'] === 'check_in';
                abort_unless(Gate::allows('permission', $in ? 'reservations.checkin' : 'reservations.checkout'), 403);
                $confirmed = $request->boolean('alerts_seen');
                // Early Arrival / Late Departure Ask: listede gösterilen tutarlar geri gelir; yazmamak ayrı yetki ister (yetkisizin seçimi yok sayılır)
                $fees = [];
                $post = $request->boolean('fee_post') || ! EarlyLateDecision::canCancel();
                foreach ($confirmed ? array_filter((array) $request->input('fee_shown'), 'is_string') : [] as $shown) {
                    [$id, $amount] = array_pad(explode(':', $shown, 2), 2, '');
                    if (is_numeric($amount)) {
                        $fees[(int) $id] = new EarlyLateDecision($post, round((float) $amount, 2), canCancel: ! $post);
                    }
                }
                $r = $in ? $this->blocks->checkInMany($block, $ids, $user, $confirmed, Gate::allows('permission', 'reservations.dirty_check_in'), $fees)
                    : $this->blocks->checkOutMany($block, $ids, $user, $confirmed, $fees);

                $back = back()->with('status', __($in ? 'pms.block.checked_in' : 'pms.block.checked_out', ['count' => $in ? $r['checked_in'] : $r['checked_out']]));
                if ($r['held']) {   // HATA-57: uyarılı / depozitolu üyeler — tekli işlemdeki gibi "yine de" onayı ister
                    $back->with('alerts', array_values($r['held']))->with('alerts_confirm', route('blocks.bulk', $block))
                        ->with('alerts_fields', ['action' => $data['action'], 'ids' => array_keys($r['held'])]
                            + ($r['fees'] ? ['fee_shown' => array_map(fn ($id, $amount) => $id.':'.$amount, array_keys($r['fees']), $r['fees'])] : []))
                        ->with('alerts_fee', $r['fees'] ? ['type' => $in ? 'early_arrival' : 'late_departure', 'can_cancel' => EarlyLateDecision::canCancel()] : null)
                        ->with('alerts_button', __($in ? 'pms.block.check_in_anyway' : 'pms.opt.check_out_anyway'));
                }

                $errors = array_merge($r['errors'], ($r['dirty_skipped'] ?? []) ? [__('pms.block.dirty_skipped', ['list' => implode(', ', $r['dirty_skipped'])])] : []);

                return $errors ? $back->with('error', implode(' · ', $errors)) : $back;
            case 'route':
                $master = $this->blocks->routeToMaster($block, $ids, $user);

                return back()->with('status', __('pms.block.routed', ['count' => count($ids), 'folio' => $master->folio_number]));
            default:
                return back()->with('status', __('pms.block.unrouted', ['count' => $this->blocks->removeRouting($block, $ids)]));
        }
    }

    /** Gece gece kota tablosu. */
    public function inventory(Request $request, Block $block): RedirectResponse
    {
        $this->own($block);
        // Düşük (b): gece fiyatı (boş = fiyat kodu); Türkçe tutar biçimi
        $rates = array_map(fn ($days) => array_map(fn ($v) => trim((string) $v) === '' ? '' : AmountInput::normalize(trim((string) $v)), (array) $days), (array) $request->input('rate', []));
        $request->merge(['rate' => $rates]);
        $data = $request->validate(['q' => ['required', 'array'], 'q.*' => ['array'], 'q.*.*' => ['nullable', 'integer', 'min:0', 'max:999'],
            'rate' => ['nullable', 'array'], 'rate.*' => ['array'], 'rate.*.*' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'overbook_reason' => ['nullable', 'string', 'max:200']], [], ['rate.*.*' => __('pms.block.night_rate')]);
        try {
            $changed = $this->blocks->saveInventory($block, $data['q'], $data['rate'] ?? [], $data['overbook_reason'] ?? null);
        } catch (BlockOverbookingException $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('block_overbook', 'grid');
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.block.grid_saved', ['count' => $changed]))->with('warning', $this->blocks->takeWarnings());
    }

    private function save(Request $request, ?Block $block): RedirectResponse
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        foreach (['start_date', 'end_date', 'cutoff_date', 'rooming_list_due', 'deposit_due_date'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);
        }
        // Suite8 Block code format: yeni blokta kod boşsa ya da biçimden kendiliğinden dolduysa (code_auto) biçimle üretilir; kullanılıyorsa
        // sonuna sıra numarası eklenir (kod tekildir). Elle yazılan kod olduğu gibi denetlenir.
        if (! $block && (trim((string) $request->input('code')) === '' || $request->boolean('code_auto'))) {
            $request->merge(['code' => $this->suggestCode($p->id, (int) $request->input('profile_id'), (string) $request->input('name'), $request->input('start_date'))]);
        }
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code'))),
            'attrition_pct' => trim((string) $request->input('attrition_pct')) === '' ? null : str_replace(',', '.', trim((string) $request->input('attrition_pct')))]);
        $own = fn (string $table) => Rule::exists($table, 'id')->where('property_id', $p->id);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('pms_blocks', 'code')->where('property_id', $p->id)->ignore($block?->id)],
            'name' => ['required', 'string', 'max:150'], 'type' => ['required', Rule::in(BlockService::TYPES)], 'block_status' => ['required', Rule::exists('pms_block_statuses', 'code')->where('property_id', $p->id)->where('is_active', true)],
            'profile_id' => ['required', 'integer', $own('pms_profiles'), new NotMergedProfile],
            'start_date' => ['required', 'date'], 'end_date' => ['required', 'date', 'after:start_date'], 'cutoff_date' => ['nullable', 'date'], 'release_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rate_code_id' => ['required', 'integer', $own('pms_rate_codes')], 'market_segment_id' => ['required', 'integer', $own('pms_market_segments')],
            'source_code_id' => ['required', 'integer', $own('pms_source_codes')], 'contract_number' => ['nullable', 'string', 'max:50'], 'notes' => ['nullable', 'string', 'max:2000'],
            'rooms' => ['nullable', 'array'], 'rooms.*' => ['nullable', 'integer', 'min:0', 'max:500'],
            'rooming_list_due' => ['nullable', 'date'], 'deposit_due_date' => ['nullable', 'date'], 'attrition_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'overbook_reason' => ['nullable', 'string', 'max:200'],
            'nationality_code' => ['sometimes', 'nullable', 'string', Rule::exists('pms_countries', 'code')], 'include_in_meal_plan' => ['sometimes', 'boolean'],
        ], [], ['nationality_code' => __('pms.block.nationality'), 'include_in_meal_plan' => __('pms.block.meal_plan'), 'code' => __('pms.common.code'), 'name' => __('pms.common.name'), 'profile_id' => __('pms.block.agent'), 'end_date' => __('pms.block.end'),
            'rooming_list_due' => __('pms.block.rooming_due'), 'deposit_due_date' => __('pms.block.deposit_due'), 'attrition_pct' => __('pms.block.attrition')]);
        // Fidelio Block Status: kodun rezervasyon durumu bloğun durumunu ve müsaitlikten düşüp düşmeyeceğini belirler
        $bs = DB::table('pms_block_statuses')->where('property_id', $p->id)->where('code', $data['block_status'])->first();
        if (! $block && ! $bs->can_start) {
            return back()->withInput()->withErrors(['block_status' => __('pms.block.err_start', ['code' => $bs->code])]);
        }
        $data['status'] = match ($bs->reservation_status) {
            'definite' => 'definite', 'cancelled' => 'cancelled', default => 'tentative'
        };
        $data['deducts_inventory'] = in_array($bs->reservation_status, ['tentative', 'definite'], true);
        $rooms = array_map('intval', array_filter($data['rooms'] ?? [], fn ($n) => (int) $n > 0));
        $validTypes = DB::table('pms_room_types')->where('property_id', $p->id)->pluck('id')->all();
        $rooms = array_intersect_key($rooms, array_flip($validTypes));
        $reason = $data['overbook_reason'] ?? null;
        unset($data['rooms'], $data['overbook_reason']);
        $data['release_days'] = (int) ($data['release_days'] ?? 0);
        try {
            $saved = $this->blocks->save($p->id, $data, $rooms, $block, $request->user()->id, $reason);
        } catch (BlockOverbookingException $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('block_overbook', 'form');
        } catch (ReservationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('blocks.show', $saved)->with('status', __('pms.common.saved', ['name' => $saved->code]))->with('warning', $this->blocks->takeWarnings());
    }

    private function form(Block $block, array $rooms): View
    {
        $p = app(Property::class)->id;
        $list = fn (string $table, string $order = 'code') => DB::table($table)->where('property_id', $p)->whereNull('deleted_at')->orderBy($order)->get(['id', 'code', 'name']);

        return view('blocks.form', [
            'block' => $block, 'rooms' => $rooms, 'options' => ReservationOptions::get($p),
            'countries' => DB::table('pms_countries')->orderBy('code')->get(['code', 'name_en', 'name_tr']),
            'blockStatuses' => DB::table('pms_block_statuses')->where('property_id', $p)->where('is_active', true)->orderBy('sort')->get(),
            'roomTypes' => DB::table('pms_room_types')->where('property_id', $p)->whereNull('deleted_at')->orderBy('sort')->get(['id', 'code', 'name']),
            // Birleştirilmiş profil listede yok; bloğun kayıtlı profili öyleyse seçili kalır, nedeni yazılır (ProfileOptions)
            'firms' => ProfileOptions::get(DB::table('pms_profiles')->where('property_id', $p)->whereIn('type', ['travel_agent', 'company', 'source'])
                ->where('status', '!=', 'inactive')->orderBy('display_name'), $block->profile_id, ['id', 'display_name', 'type']),
            'rates' => $list('pms_rate_codes'), 'segments' => $list('pms_market_segments', 'sort'), 'sources' => $list('pms_source_codes', 'sort'),
        ]);
    }

    private function own(Block $block): void
    {
        abort_unless((int) $block->property_id === (int) app(Property::class)->id, 404);
    }
}
