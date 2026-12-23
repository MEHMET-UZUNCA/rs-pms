<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Housekeeping\Services\HouseStatusService;
use App\Domain\Housekeeping\Services\TurndownService;
use App\Domain\Reservations\Services\QueueService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Kat Hizmetleri (Fidelio "Housekeeping" / Room Status): odaların temizlik durumu, işaretleri, boş/dolu bilgisi, bugünkü giriş/çıkış,
 * birden çok odaya durum verme, OOO/OOS girişi ve kaldırma.
 */
class HousekeepingController extends Controller
{
    public const FILTERS = ['vd' => 'vacant_dirty', 'vc' => 'vacant_clean', 'od' => 'occupied_dirty', 'oc' => 'occupied_clean', 'ins' => 'inspected',
        'arr' => 'arrivals', 'dep' => 'departures', 'ooo' => 'out_of_order', 'mur' => 'make_up_room', 'dnd' => 'do_not_disturb'];

    /** HATA-143: kuyruktaki (Queue Rooms) rezervasyonun odası — ayrı süzgeç (Alt+1…0 kısayolları ilk on süzgeçte kalır). */
    public const QUEUE_FILTER = 'q';

    public function __construct(private readonly HousekeepingService $hk) {}

    public function index(Request $request): View
    {
        $property = app(Property::class);
        $bd = $property->current_business_date->toDateString();
        $filter = array_key_exists((string) $request->query('f'), self::FILTERS) || $request->query('f') === self::QUEUE_FILTER ? $request->query('f') : null;
        $floor = (int) $request->query('floor');
        $block = (int) $request->query('block');

        $rooms = DB::table('pms_rooms as r')->join('pms_room_types as t', 't.id', '=', 'r.room_type_id')
            ->leftJoin('pms_floors as f', 'f.id', '=', 'r.floor_id')->leftJoin('pms_buildings as b', 'b.id', '=', 'r.building_id')
            ->where('r.property_id', $property->id)->where('r.is_active', true)->where('r.is_pseudo', false)
            ->when($floor, fn ($q) => $q->where('r.floor_id', $floor))->when($block, fn ($q) => $q->where('r.building_id', $block))
            ->orderBy('r.number')
            ->leftJoin('pms_users as sfu', 'sfu.id', '=', 'r.service_flag_by')
            ->get(['r.id', 'r.number', 'r.fo_status', 'r.hk_status', 'r.hk_flag', 'r.service_status', 'r.service_flag', 'r.service_flag_at', 'r.service_flag_source', 'r.service_flag_source_name', 'sfu.username as service_flag_user', 'r.hk_status_changed_at', 't.code as type',
                'f.code as floor', 'b.code as block']);
        // İçerideki misafirler ayrı okunur: odayı paylaşanlar tek satırda (adlar yan yana, kişiler toplanır; herkes çıkınca "çıkacak")
        $inHouse = DB::table('pms_reservations as ih')->leftJoin('pms_profiles as ihp', 'ihp.id', '=', 'ih.profile_id')
            ->where('ih.property_id', $property->id)->where('ih.status', 'in_house')->whereNotNull('ih.room_id')->orderBy('ih.id')
            ->get(['ih.room_id', 'ihp.display_name', 'ih.departure_date', 'ih.adults', 'ih.children'])->groupBy('room_id');

        $arrivals = DB::table('pms_reservations as a')->join('pms_profiles as p', 'p.id', '=', 'a.profile_id')
            ->where('a.property_id', $property->id)->whereIn('a.status', ['confirmed', 'tentative'])->where('a.arrival_date', $bd)->whereNotNull('a.room_id')
            ->orderBy('a.id')->get(['p.display_name', 'a.room_id'])->groupBy('room_id')->map(fn ($g) => $g->pluck('display_name')->implode(' / '));
        // HATA-143 — Varsayılan (Suite8): misafiri resepsiyonda bekleyen (kuyruktaki) odalar kat hizmetlerinde işaretli, önce temizlenir
        $queued = app(QueueService::class)->byRoom($property->id);
        $outages = DB::table('pms_room_outages as o')->leftJoin('pms_reason_codes as rc', 'rc.id', '=', 'o.reason_code_id')
            ->whereIn('o.room_id', $rooms->pluck('id'))->whereNull('o.released_at')->where('o.date_to', '>', $bd)
            ->orderBy('o.date_from')->get(['o.*', 'rc.name as reason'])->groupBy('room_id');

        $rooms = $rooms->map(function ($r) use ($arrivals, $bd, $outages, $queued, $inHouse) {
            $guests = $inHouse[$r->id] ?? collect();
            $r->guest = $guests->pluck('display_name')->implode(' / ') ?: null;
            $r->departure_date = $guests->max('departure_date');
            [$r->adults, $r->children] = [(int) $guests->sum('adults'), (int) $guests->sum('children')];
            $r->arrival = $arrivals[$r->id] ?? null;
            $r->queued = $queued[$r->id] ?? null;
            $r->departing = $r->departure_date && $r->departure_date <= $bd;
            $r->outage = $outages[$r->id][0] ?? null;

            return $r;
        });
        $counts = [
            'vacant_clean' => $rooms->where('fo_status', 'vacant')->whereIn('hk_status', ['clean', 'inspected'])->count(),
            'vacant_dirty' => $rooms->where('fo_status', 'vacant')->whereIn('hk_status', ['dirty', 'pickup'])->count(),
            'occupied_clean' => $rooms->where('fo_status', 'occupied')->whereIn('hk_status', ['clean', 'inspected'])->count(),
            'occupied_dirty' => $rooms->where('fo_status', 'occupied')->whereIn('hk_status', ['dirty', 'pickup'])->count(),
            'inspected' => $rooms->where('hk_status', 'inspected')->count(),
            'arrivals' => $rooms->whereNotNull('arrival')->count(),
            'departures' => $rooms->where('departing', true)->count(),
            'out_of_order' => $rooms->where('service_status', '!=', 'in_service')->count(),
            'make_up_room' => $rooms->where('service_flag', 'mur')->count(),
            'do_not_disturb' => $rooms->where('service_flag', 'dnd')->count(),
            'queued' => $rooms->whereNotNull('queued')->count(),
        ];
        $rooms = $rooms->filter(fn ($r) => match ($filter) {
            'vd' => $r->fo_status === 'vacant' && in_array($r->hk_status, ['dirty', 'pickup'], true),
            'vc' => $r->fo_status === 'vacant' && in_array($r->hk_status, ['clean', 'inspected'], true),
            'od' => $r->fo_status === 'occupied' && in_array($r->hk_status, ['dirty', 'pickup'], true),
            'oc' => $r->fo_status === 'occupied' && in_array($r->hk_status, ['clean', 'inspected'], true),
            'ins' => $r->hk_status === 'inspected', 'arr' => (bool) $r->arrival, 'dep' => $r->departing,
            'ooo' => $r->service_status !== 'in_service' || $r->outage, 'mur' => $r->service_flag === 'mur', 'dnd' => $r->service_flag === 'dnd', 'q' => (bool) $r->queued, default => true,
        })->values();

        return view('housekeeping.index', [
            'rooms' => $rooms, 'counts' => $counts, 'filter' => $filter, 'floor' => $floor, 'block' => $block, 'businessDate' => $property->current_business_date,
            'codes' => DB::table('pms_hk_status_codes')->where('property_id', $property->id)->where('is_active', true)->orderBy('sort')->get(),
            'floors' => DB::table('pms_floors')->where('property_id', $property->id)->orderBy('sort')->get(['id', 'name']),
            'blocks' => DB::table('pms_buildings')->where('property_id', $property->id)->orderBy('code')->get(['id', 'name']),
            'reasons' => DB::table('pms_reason_codes')->where('property_id', $property->id)->where('category', 'room_status')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'requires_note']),
            'house' => app(HouseStatusService::class)->compute($property->id),   // alt durum çubuğu (Fidelio)
        ]);
    }

    /**
     * Suite8 4415 HSK Rooms per Search (Rooms Management Manual s.39): ekrandaki aramanın (durum süzgeci, blok, kat) sonucu yazdırılır;
     * satırlar ve süzgeç ekranla aynı (index). Başlıkta numara, parametre satırında süzgeç.
     */
    public function print(Request $request): View
    {
        $data = $this->index($request)->getData();
        $codes = $data['codes']->where('kind', 'status')->keyBy('maps_to');
        $rows = $data['rooms']->map(fn ($r) => [
            'room' => $r->number, 'room_type' => $r->type, 'floor' => $r->block.$r->floor, 'fo_status' => __('pms.hk.fo_status.'.$r->fo_status),
            'hk_status' => trim(($codes[$r->hk_status]->code ?? '').' '.__('pms.hk.hk_status.'.$r->hk_status)),
            'flag' => implode(' ', array_filter([$r->service_flag ? strtoupper($r->service_flag) : '', (string) $r->hk_flag])),
            'outage' => $r->outage ? strtoupper($r->outage->type).' '.CarbonImmutable::parse($r->outage->date_from)->format('d.m').'–'.CarbonImmutable::parse($r->outage->date_to)->format('d.m') : '',
            'guest' => $r->guest, 'persons' => $r->guest ? $r->adults.($r->children ? '+'.$r->children : '') : '',
            'movement' => implode(' ', array_filter([$r->departing ? __('pms.reports.due_out') : '', $r->arrival ? __('pms.reports.arrival_today').': '.$r->arrival : '',
                $r->queued ? __('pms.hkscreen.queue') : ''])),
        ]);
        $filter = $data['filter'];
        $params = array_filter([
            __('pms.reports.hk_filter').': '.($filter ? __($filter === self::QUEUE_FILTER ? 'pms.hkscreen.filters.q' : (in_array($filter, ['mur', 'dnd'], true) ? 'pms.hk2.filters.'.$filter : 'pms.hkscreen.filters.'.$filter)) : __('pms.common.all')),
            $data['block'] ? __('pms.reports.col.block').': '.$data['blocks']->firstWhere('id', $data['block'])?->name : null,
            $data['floor'] ? __('pms.hkscreen.floor').': '.$data['floors']->firstWhere('id', $data['floor'])?->name : null,
        ]);

        return view('housekeeping.print', ['businessDate' => $data['businessDate'], 'params' => $params, 'result' => [
            'columns' => [['room', 'text'], ['room_type', 'text'], ['floor', 'text'], ['fo_status', 'text'], ['hk_status', 'text'], ['flag', 'text'], ['outage', 'text'],
                ['guest', 'text'], ['persons', 'text'], ['movement', 'text']],
            'rows' => $rows->values()->all(), 'totals' => ['room' => __('pms.reports.total'), 'room_type' => $rows->count(), 'guest' => $rows->whereNotNull('guest')->count()],
        ]]);
    }

    /**
     * Telefon ekranı (kat görevlisi / teknik servis sahada): büyük oda kartları, kata ve duruma göre süzme, dokunarak durum değiştirme,
     * arıza bildirimi (teknik servise misafir isteği olarak). Misafir adı gösterilmez; yalnız dolu / boş, gelecek / çıkacak.
     */
    public function mobile(Request $request): View
    {
        $tab = (string) $request->query('f', 'dirty');   // sekme, istek değiştirilmeden önce okunur
        $data = $this->index($request->merge(['f' => in_array($tab, ['vd', 'od', 'dep', 'arr', 'ins', 'mur', 'dnd', self::QUEUE_FILTER], true) ? $tab : null]))->getData();
        $dirty = $tab === 'dirty';
        if ($dirty) {
            $data['rooms'] = $data['rooms']->filter(fn ($r) => in_array($r->hk_status, ['dirty', 'pickup'], true))->values();
        }

        // HATA-143: kuyruktaki odalar listenin başında (en uzun bekleyen önce), sonra oda numarası
        $data['rooms'] = $data['rooms']->sortBy(fn ($r) => [$r->queued ? 0 : 1, $r->queued?->queued_at ?? '', $r->number])->values();

        // Kat hizmetlerine açılmış misafir istekleri (temizlik, havlu …): oda kartında görünür, tabletten tamamlanır
        $requests = DB::table('pms_traces')->where('property_id', app(Property::class)->id)->where('department', 'housekeeping')
            ->whereIn('status', ['open', 'in_progress'])->whereNotNull('room_id')->orderBy('trace_date')->orderBy('trace_time')->get(['id', 'room_id', 'message', 'priority', 'trace_time', 'status'])
            ->groupBy('room_id');
        if ($tab === 'requests') {
            $data['rooms'] = $data['rooms']->filter(fn ($r) => isset($requests[$r->id]))->values();
        }

        // Turndown sekmesi (ayar açıkken): bu akşamın listesi, oda kartı yerine yapıldı / reddetti düğmeleri
        $property = app(Property::class);
        $turndownOn = TurndownService::enabled($property->id);
        $turndown = $turndownOn ? app(TurndownService::class)->list($property->id, $property->current_business_date->toDateString(), $data['floor'] ?: null) : collect();

        return view('housekeeping.mobile', $data + ['tab' => match (true) {
            $tab === 'requests' => 'requests', $tab === 'turndown' && $turndownOn => 'turndown', $dirty => 'dirty', default => $data['filter'] ?? 'all',
        }, 'requests' => $requests, 'turndownOn' => $turndownOn, 'turndown' => $turndown]);
    }

    public function status(Request $request): RedirectResponse
    {
        $property = app(Property::class);
        $data = $request->validate(['rooms' => ['required', 'array', 'min:1'], 'rooms.*' => ['integer'], 'code' => ['required', 'string', 'max:10']],
            ['rooms.required' => __('pms.hkscreen.select_rooms')]);
        // DND kodu oda servis işaretine yazılır: ayrı yetki (housekeeping.service_flags); "kaldır" servis işaretini de yetkiliyse kaldırır
        $canFlags = Gate::allows('permission', 'housekeeping.service_flags');
        if (strtoupper($data['code']) === 'DND' && ! $canFlags) {
            return back()->with('error', __('pms.hk2.no_flag_permission'));
        }
        // Düşük s — Varsayılan (Suite8): Inspected vermek ayrı amir yetkisi (housekeeping.inspect); görevli yalnız Clean / Dirty verir
        $inspects = DB::table('pms_hk_status_codes')->where('property_id', $property->id)->where('code', $data['code'])->where('kind', 'status')->value('maps_to') === 'inspected';
        abort_if($inspects && ! Gate::allows('permission', 'housekeeping.inspect'), 403);
        try {
            $count = $data['code'] === 'CLEAR'
                ? $this->hk->clearFlag($property->id, $data['rooms'], $request->user()->id, $canFlags)
                : $this->hk->setStatus($property->id, $data['rooms'], $data['code'], $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hkscreen.updated', ['count' => $count]));
    }

    public function outage(Request $request): RedirectResponse
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        foreach (['date_from', 'date_to'] as $f) {
            // Düşük r: gg.aa.yyyy ya da ISO kabul edilir, ISO saklanır; çözülemeyen değer 'date' kuralında 422 olur ("next monday" gibi ham değer geçmez, veritabanına gitmez)
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);
        }
        $data = $request->validate([
            'rooms' => ['required', 'array', 'min:1'], 'rooms.*' => ['integer'], 'type' => ['required', Rule::in(['ooo', 'oos', 'OOO', 'OOS'])],
            'date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after:date_from'],
            // B7: yalnız etkin oda durum sebebi (Kod tabloları → Oda durum sebepleri); "not zorunlu" sebepte not istenir
            'reason_code_id' => ['required', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $property->id)->where('category', 'room_status')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:500'],
            'return_hk_status' => ['nullable', Rule::in(HousekeepingService::RETURN_HK_STATUSES)],
        ], ['rooms.required' => __('pms.hkscreen.select_rooms')], ['date_from' => __('pms.hkscreen.from'), 'date_to' => __('pms.hkscreen.to')]);
        if (($data['return_hk_status'] ?? null) === 'inspected' && ! Gate::allows('permission', 'housekeeping.inspect')) {   // Düşük s
            throw ValidationException::withMessages(['return_hk_status' => __('pms.insp.no_permission')]);
        }
        if (trim((string) ($data['note'] ?? '')) === '' && DB::table('pms_reason_codes')->where('id', $data['reason_code_id'])->value('requires_note')) {
            throw ValidationException::withMessages(['note' => __('pms.hkscreen.note_required')]);
        }
        try {
            DB::transaction(function () use ($data, $property, $request) {
                foreach ($data['rooms'] as $roomId) {
                    $this->hk->putOutOfOrder($property->id, (int) $roomId, $data['type'], $data['date_from'], $data['date_to'], (int) $data['reason_code_id'], $data['note'] ?? null, $request->user()->id, $data['return_hk_status'] ?? 'dirty');
                }
            });
        } catch (HousekeepingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hkscreen.outage_saved', ['count' => count($data['rooms'])]));
    }

    public function release(Request $request, int $outage): RedirectResponse
    {
        try {
            $this->hk->release(app(Property::class)->id, $outage, $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hkscreen.released'));
    }
}
