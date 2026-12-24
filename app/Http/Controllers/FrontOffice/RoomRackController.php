<?php

namespace App\Http\Controllers\FrontOffice;

use App\Domain\Core\Models\Property;
use App\Domain\Inventory\Models\Room;
use App\Domain\Inventory\Support\RoomConnections;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Exceptions\RoomMoveReasonRequired;
use App\Domain\Reservations\Exceptions\RoomTypeChangeRequired;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BookingRules;
use App\Domain\Reservations\Services\ReservationService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Oda Planı (Fidelio "Room Rack", Ctrl+L): odalar × günler. Odası atanmış rezervasyonlar çubuk olarak (In House / Expected / Tentative),
 * arızalı (OOO) ve hizmet dışı (OOS) dönemler gri; satırda oda tipi ve kat hizmeti durumu; altta günlük doluluk ve odası atanmamış rezervasyonlar.
 */
class RoomRackController extends Controller
{
    public const SPANS = [7, 14, 30];

    public const HK_FILTERS = ['clean', 'dirty', 'inspected', 'pickup'];

    public function index(Request $request): View
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        $start = BusinessDateInput::parse($request->query('from'), $bd) ?? $bd;
        $span = in_array((int) $request->query('days'), self::SPANS, true) ? (int) $request->query('days') : 14;
        $end = $start->addDays($span);   // hariç
        $typeId = (int) $request->query('room_type');
        $floorId = (int) $request->query('floor');
        $grouped = $request->boolean('group');   // oda tipine göre gruplu
        // Suite8 Room Plan süzgeçleri: kat hizmeti durumu, yalnız boş odalar (görünen dönemin tamamında rezervasyon / OOO-OOS yok), oda özelliği
        $hkStatus = in_array($request->query('hk'), self::HK_FILTERS, true) ? (string) $request->query('hk') : '';
        $vacantOnly = $request->boolean('vacant');
        $featureId = (int) $request->query('feature');

        $rooms = DB::table('pms_rooms as r')->join('pms_room_types as t', 't.id', '=', 'r.room_type_id')
            ->leftJoin('pms_floors as f', 'f.id', '=', 'r.floor_id')
            ->where('r.property_id', $property->id)->where('r.is_active', true)->where('r.is_pseudo', false)
            ->when($typeId, fn ($q) => $q->where('r.room_type_id', $typeId))
            ->when($floorId, fn ($q) => $q->where('r.floor_id', $floorId))
            ->when($hkStatus, fn ($q) => $q->where('r.hk_status', $hkStatus))
            ->when($featureId, fn ($q) => $q->whereExists(fn ($e) => $e->from('pms_room_feature_room as fr')->whereColumn('fr.room_id', 'r.id')->where('fr.room_feature_id', $featureId)))
            ->when($grouped, fn ($q) => $q->orderBy('t.sort')->orderBy('t.code'))->orderBy('r.number')
            ->get(['r.id', 'r.number', 'r.fo_status', 'r.hk_status', 'r.service_status', 'r.service_flag', 't.code as type_code', 't.name as type_name', 'f.code as floor_code']);

        // Performans: aynı tarih yüzlerce çubukta tekrar eder; ayrıştırma tarih başına bir kez (Carbon::parse çubuk döngüsünün çoğunu alıyordu)
        $dates = [];
        $date = function ($value) use (&$dates): CarbonImmutable {
            $key = substr((string) $value, 0, 10);

            return $dates[$key] ??= CarbonImmutable::parse($key);
        };
        $offsets = [];
        $day = function ($value) use (&$offsets, $date, $start): int {
            $key = substr((string) $value, 0, 10);

            return $offsets[$key] ??= (int) $start->diffInDays($date($key), false);
        };
        $bar = function ($from, $to) use ($day, $span) {
            $a = max(0, $day($from));
            $b = min($span, $day($to));

            return $b > $a ? ['col' => $a, 'len' => $b - $a, 'cont_left' => $day($from) < 0, 'cont_right' => $day($to) > $span] : null;
        };

        $bars = [];
        DB::table('pms_reservations as res')->join('pms_profiles as p', 'p.id', '=', 'res.profile_id')
            ->where('res.property_id', $property->id)->whereIn('res.room_id', $rooms->pluck('id'))
            ->whereIn('res.status', ['confirmed', 'tentative', 'waitlist', 'in_house'])
            ->where('res.arrival_date', '<', $end->toDateString())
            ->where(fn ($q) => $q->where('res.departure_date', '>', $start->toDateString())->orWhere(fn ($d) => $d->where('res.is_day_use', true)->where('res.arrival_date', '>=', $start->toDateString()))
                ->orWhere('res.status', 'in_house'))   // H2-4: çıkışı bugün / geçmiş, henüz çıkmamış misafir
            ->get(['res.id', 'res.room_id', 'res.status', 'res.arrival_date', 'res.departure_date', 'res.is_day_use', 'res.adults', 'res.children', 'p.display_name'])
            ->each(function ($r) use (&$bars, $bar, $date, $bd) {
                // günübirlik (geliş = çıkış): Suite8 Room Plan'daki gibi o günün hücresinde görünür
                $to = $r->is_day_use && $r->departure_date <= $r->arrival_date ? $date($r->arrival_date)->addDay()->toDateString() : $r->departure_date;
                // H2-4 — Varsayılan (Suite8): içerideki misafir çıkış yapılana dek oda onundur; çıkışı bugün ya da geçmişse çubuk iş günü sütununu da kaplar
                if ($r->status === 'in_house' && substr((string) $to, 0, 10) <= $bd->toDateString()) {
                    $to = $bd->addDay()->toDateString();
                }
                if ($b = $bar($r->arrival_date, $to)) {
                    $bars[$r->room_id][] = $b + ['kind' => $r->status === 'in_house' ? 'in_house' : ($r->status === 'confirmed' ? 'confirmed' : 'tentative'),
                        'label' => $r->display_name, 'id' => $r->id, 'status' => $r->status, 'day_use' => (bool) $r->is_day_use, 'arrival' => substr((string) $r->arrival_date, 0, 10),
                        'departure' => substr((string) $r->departure_date, 0, 10), 'title' => $r->display_name.' · '.$date($r->arrival_date)->format('d.m').
                        '–'.$date($r->departure_date)->format('d.m').' · '.$r->adults.($r->children ? '+'.$r->children : '').($r->is_day_use ? ' · '.__('pms.rack.day_use') : '')];
                }
            });
        DB::table('pms_room_outages')->whereIn('room_id', $rooms->pluck('id'))->whereNull('released_at')
            ->where('date_from', '<', $end->toDateString())->where('date_to', '>', $start->toDateString())
            ->get(['room_id', 'type', 'date_from', 'date_to', 'note'])
            ->each(function ($o) use (&$bars, $bar) {
                if ($b = $bar($o->date_from, $o->date_to)) {
                    $bars[$o->room_id][] = $b + ['kind' => strtolower($o->type) === 'oos' ? 'oos' : 'ooo', 'label' => strtoupper($o->type).($o->note ? ' · '.$o->note : ''),
                        'id' => null, 'title' => strtoupper($o->type).' '.$o->note];
                }
            });

        if ($vacantOnly) {
            // HATA-133: içeride misafiri olan oda çıkış yapılana dek boş değildir — bugün (ya da daha önce) çıkacak olup henüz çıkmamış misafirin
            // çubuğu görünen dönemde olmasa da (çıkış günü çizilmez). Dönem ileride başlıyorsa çubuklar yeter (çıkış günü odası boş sayılır).
            $inHouse = $start->gt($bd) ? collect() : DB::table('pms_reservations')->where('property_id', $property->id)->where('status', 'in_house')
                ->whereIn('room_id', $rooms->pluck('id'))->pluck('room_id')->flip();
            $rooms = $rooms->reject(fn ($r) => ! empty($bars[$r->id]) || $inHouse->has($r->id))->values();
        }

        // Günlük özet: dolu oda (atanmış rezervasyon) ve odası atanmamış rezervasyon sayısı
        $days = [];
        $active = DB::table('pms_reservations')->where('property_id', $property->id)->whereIn('status', ['confirmed', 'tentative', 'waitlist', 'in_house'])
            ->where('arrival_date', '<', $end->toDateString())->where('departure_date', '>', $start->toDateString())
            ->get(['id', 'room_id', 'share_group_id', 'arrival_date', 'departure_date']);
        $total = DB::table('pms_rooms')->where('property_id', $property->id)->where('is_active', true)->where('is_pseudo', false)->count();
        for ($i = 0; $i < $span; $i++) {
            $d = $start->addDays($i)->toDateString();
            $on = $active->filter(fn ($r) => $r->arrival_date <= $d && $r->departure_date > $d);
            $occupied = $on->whereNotNull('room_id')->unique('room_id')->count();   // odayı paylaşanlar tek oda
            $days[] = ['date' => $start->addDays($i), 'occupied' => $occupied, 'unassigned' => $on->whereNull('room_id')->unique(fn ($r) => $r->share_group_id ?: -$r->id)->count(),
                'pct' => $total ? round($occupied * 100 / $total) : 0];
        }

        return view('front-office.room-rack', [
            'rooms' => $rooms, 'bars' => $bars, 'days' => $days, 'start' => $start, 'span' => $span, 'businessDate' => $bd,
            'connections' => RoomConnections::map($property->id, $rooms->pluck('id')),   // B6
            'typeId' => $typeId, 'floorId' => $floorId, 'grouped' => $grouped, 'hkStatus' => $hkStatus, 'vacantOnly' => $vacantOnly, 'featureId' => $featureId,
            'features' => DB::table('pms_room_features')->where('property_id', $property->id)->orderBy('code')->get(['id', 'code', 'name']),
            'manualCodes' => DB::table('pms_transaction_codes')->where('property_id', $property->id)->whereNotIn('type', ['payment', 'deposit'])->where('is_active', true)
                ->where('manual_post_allowed', true)->where('disabled_in_billing', false)->whereNull('deleted_at')->orderByRaw('CAST(code AS UNSIGNED)')->get(['code', 'name']),
            'types' => DB::table('pms_room_types')->where('property_id', $property->id)->orderBy('sort')->get(['id', 'code']),
            'floors' => DB::table('pms_floors')->where('property_id', $property->id)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /**
     * Sürükle-bırak: rezervasyonu başka odaya ve / veya tarihe taşır, sağ kenardan çekince çıkış tarihi değişir.
     * Kurallar servisten gelir (dolu / çakışan / arızalı oda, içerideki misafirin giriş tarihi değişmez); hata olursa hiçbir şey değişmez.
     */
    /** Room Rack onay penceresi (HATA-140 oda tipi, HATA-141 fiyat kuralı): aynı taşımayı onay alanıyla yeniden gönderir. */
    private function confirm(Request $request, Reservation $reservation, Room $room, CarbonImmutable $arrival, CarbonImmutable $departure, string $kind, string $message, array $flag): array
    {
        $fields = array_filter(['change_room_type' => $request->boolean('change_room_type') ? 1 : null, 'rate_override' => $request->boolean('rate_override') ? 1 : null,
            'room_move_reason_id' => $request->integer('room_move_reason_id') ?: null]);

        return ['kind' => $kind, 'url' => route('front-office.room-rack.move', $reservation->id), 'message' => preg_replace('/^'.preg_quote(BookingRules::RATE_MARK, '/').'\s*/u', '', $message),
            'fields' => ['room_id' => $room->id, 'arrival_date' => $arrival->toDateString(), 'departure_date' => $departure->toDateString()] + $fields + $flag,
            'reasons' => $kind !== 'reason' ? null : DB::table('pms_reason_codes')->where('property_id', $reservation->property_id)->where('category', 'room_move')->where('is_active', true)
                ->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($x) => (array) $x)->all()];
    }

    public function move(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $property = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $property->id, 404);
        $data = $request->validate([
            'room_id' => ['required', 'integer'], 'arrival_date' => ['required', 'date'], 'departure_date' => ['required', 'date', 'after:arrival_date'],
            'room_move_reason_id' => ['nullable', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $property->id)->where('category', 'room_move')],
        ], [], ['room_move_reason_id' => __('pms.moves.reason')]);
        $reasonId = isset($data['room_move_reason_id']) ? (int) $data['room_move_reason_id'] : null;
        $room = Room::query()->where('property_id', $property->id)->findOrFail($data['room_id']);
        $arrival = CarbonImmutable::parse($data['arrival_date']);
        $departure = CarbonImmutable::parse($data['departure_date']);
        $user = $request->user()->id;
        $changeType = $request->boolean('change_room_type');   // HATA-140: kullanıcı oda tipinin değişmesini onayladı
        try {
            DB::transaction(function () use ($reservation, $room, $arrival, $departure, $service, $user, $changeType, $reasonId) {
                $service->lockForWrite($reservation, [$room->id]);   // hedef oda, müsaitlik yenilenmeden önce (tek kilit sırası)
                if (! $arrival->isSameDay($reservation->arrival_date) || ! $departure->isSameDay($reservation->departure_date)) {
                    if ($reservation->status === 'in_house' && ! $arrival->isSameDay($reservation->arrival_date)) {
                        throw new ReservationException(__('pms.rack.in_house_arrival'));
                    }
                    $service->changeDates($reservation, $arrival->toDateString(), $departure->toDateString(), $user);
                }
                $service->assignRoom($reservation->fresh(), $room, $user, $reasonId, changeType: $changeType);   // oda aynıysa da yeni tarihlerde çakışma kontrolü
            });
        } catch (RoomTypeChangeRequired $e) {
            // HATA-140, Varsayılan (Suite8): başka tipteki odaya taşıma oda tipini değiştirmeyi sorar (fiyat ve fiyat kodu aynı kalır)
            return back()->with('rack_confirm', $this->confirm($request, $reservation, $room, $arrival, $departure, 'type', $e->getMessage(), ['change_room_type' => 1]));
        } catch (RoomMoveReasonRequired $e) {   // Suite8: içerideki misafirin oda değişim nedeni sorulur
            return back()->with('rack_confirm', $this->confirm($request, $reservation, $room, $arrival, $departure, 'reason', $e->getMessage(), []));
        } catch (ReservationException $e) {
            // HATA-141: fiyat kodu kuralı / kısıtlama ihlali — yalnız reservations.rate_override yetkilisine "yine de taşı" sorulur
            if (str_starts_with($e->getMessage(), BookingRules::RATE_MARK) && Gate::allows('permission', 'reservations.rate_override') && ! $request->boolean('rate_override')) {
                return back()->with('rack_confirm', $this->confirm($request, $reservation, $room, $arrival, $departure, 'rate', $e->getMessage(), ['rate_override' => 1]));
            }

            return back()->with('error', $e->getMessage());
        }
        $reservation->refresh();

        return back()->with('status', __('pms.rack.moved', ['name' => $reservation->profile?->display_name, 'room' => $room->number,
            'from' => $reservation->arrival_date->format('d.m'), 'to' => $reservation->departure_date->format('d.m')]))->with('warning', $service->takeWarnings());   // HATA-117
    }
}
