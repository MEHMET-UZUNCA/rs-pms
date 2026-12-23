<?php

namespace App\Domain\Rates\Services;

use App\Domain\Migration\Sync\FidelioCompletion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Günlük müsaitliği (pms_inventory_daily) kaynak tablolardan yeniden hesaplar:
 * fiziksel oda − arızalı (OOO) − kesin satış − kesin blokta kalan = müsait. OOS ve opsiyonlar bilgi amaçlıdır.
 * Rezervasyon, blok ya da arıza değiştiğinde ilgili aralık için çağrılır; Rezervasyon → Müsaitlik ekranındaki *Yeniden hesapla*
 * gösterilen aralığı yeniden kurar (Fidelio'nun yazdığı geçmiş günün oda / OOO / OOS sayısı korunur).
 */
class AvailabilityService
{
    private const DEFINITE = ['confirmed', 'in_house'];

    private const TENTATIVE = ['tentative', 'inquiry'];

    /**
     * Aralığı toplu hesaplar (EKSIK-47): her kaynak tablo için tek gruplu sorgu, sonra tek upsert. Eskiden gün × oda tipi başına
     * altı sorgu yapılıyordu (14 gün × 10 tip = 840 sorgu).
     */
    public function rebuild(int $propertyId, CarbonInterface $from, CarbonInterface $to, ?int $roomTypeId = null): void
    {
        // HATA-53: sayım ve yazım oda tipi kilidi altında. Kilit çağıranın işlemi bitene kadar tutulur: aynı tipte eşzamanlı iki rezervasyon
        // sırayla sayılır, ikincisi birincinin satışını görür (MariaDB'de READ COMMITTED, config/database.php). SQLite'ta kilit yok sayılır.
        DB::transaction(fn () => $this->rebuildLocked($propertyId, $from, $to, $roomTypeId));
    }

    /**
     * Oda tipi satırlarını (id sırasıyla, kilitlenme döngüsü olmasın) FOR UPDATE ile kilitler. Envanteri değiştiren her yol rebuild'den geçer;
     * kendi rezervasyonunu yazıp sonra kilidi bekleyen işlem, kilidi aldığında öncekinin kaydedilmiş satışını sayar.
     *
     * @return list<int>
     */
    public static function lockRoomTypes(int $propertyId, ?int $roomTypeId = null): array
    {
        return DB::table('pms_room_types')->where('property_id', $propertyId)->where('is_pseudo', false)->whereNull('deleted_at')
            ->when($roomTypeId, fn ($q) => $q->where('id', $roomTypeId))->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function rebuildLocked(int $propertyId, CarbonInterface $from, CarbonInterface $to, ?int $roomTypeId): void
    {
        $roomTypes = self::lockRoomTypes($propertyId, $roomTypeId);
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = CarbonImmutable::parse($to)->startOfDay();
        if (! $roomTypes || $to->lt($from)) {
            return;
        }
        [$f, $t] = [$from->toDateString(), $to->toDateString()];
        $day = fn ($d) => substr((string) $d, 0, 10);

        $physical = DB::table('pms_rooms')->whereIn('room_type_id', $roomTypes)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')
            ->groupBy('room_type_id')->selectRaw('room_type_id, COUNT(*) AS c')->pluck('c', 'room_type_id')->all();

        $outages = DB::table('pms_room_outages as o')->join('pms_rooms as r', 'r.id', '=', 'o.room_id')
            ->whereIn('r.room_type_id', $roomTypes)->whereNull('o.released_at')->where('o.date_from', '<=', $t)->where('o.date_to', '>', $f)
            ->get(['r.room_type_id', 'o.type', 'o.date_from', 'o.date_to']);

        // Satış: kesin (düşen tip, kesin durum), opsiyon = düşen tipte opsiyon durumu + düşmeyen tipte her açık durum. Paylaşımlı oda tek oda.
        // HATA-153: iş gününden önceki günlerde çıkış yapmış misafirin gerçekten kalınan gecesi de satıştır (in_house gibi; çıkış tarihinden
        // önce, iptal olmayan). Bugün ve sonrası eskisi gibi: erken çıkışın kalan gecesi boşalır, aynı gün çıkan oda satılabilir. No-show satış
        // sayılmaz (istatistikteki kural: rooms_sold yalnız in_house / checked_out).
        $sold = [];
        $bd = substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);
        $definite = "'".implode("','", self::DEFINITE)."'";
        $tentative = "'".implode("','", self::TENTATIVE)."'";
        DB::table('pms_reservation_nights as n')
            ->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->join('pms_reservation_types as t', 't.id', '=', 'r.reservation_type_id')
            ->whereIn('n.room_type_id', $roomTypes)->whereBetween('n.stay_date', [$f, $t])->where('n.status', '<>', 'cancelled')   // HATA-102
            ->where('r.is_day_use', false)   // EKSIK-105: günübirlik oda gece satışından düşmez (raporlardaki gibi)
            ->where(fn ($q) => $q->whereIn('r.status', array_merge(self::DEFINITE, self::TENTATIVE))
                ->orWhere(fn ($q) => $q->where('r.status', 'checked_out')->where('n.stay_date', '<', $bd)->whereColumn('n.stay_date', '<', 'r.departure_date')))
            ->groupBy('n.room_type_id', 'n.stay_date', 'g')
            ->selectRaw("n.room_type_id, n.stay_date, CASE WHEN t.deducts_inventory = 0 THEN 'tn' WHEN r.status IN ($definite) OR r.status = 'checked_out' THEN 'def' WHEN r.status IN ($tentative) THEN 'td' END AS g,
                COUNT(DISTINCT CASE WHEN r.share_group_id IS NULL THEN -r.id ELSE r.share_group_id END) AS c")
            ->get()->each(function ($row) use (&$sold, $day) {
                $sold[(int) $row->room_type_id][$day($row->stay_date)][$row->g] = (int) $row->c;
            });

        $blocks = [];
        DB::table('pms_block_inventory as bi')->join('pms_blocks as b', 'b.id', '=', 'bi.block_id')
            ->whereIn('bi.room_type_id', $roomTypes)->whereBetween('bi.date', [$f, $t])->whereNull('b.deleted_at')->where('b.status', '<>', 'cancelled')
            ->groupBy('bi.room_type_id', 'bi.date')
            ->selectRaw("bi.room_type_id, bi.date,
                SUM(CASE WHEN b.status = 'definite' AND b.deducts_inventory = 1 AND bi.allotted > bi.picked_up + bi.released THEN bi.allotted - bi.picked_up - bi.released ELSE 0 END) AS def,
                SUM(CASE WHEN (b.status <> 'definite' OR b.deducts_inventory = 0) AND bi.allotted > bi.picked_up + bi.released THEN bi.allotted - bi.picked_up - bi.released ELSE 0 END) AS tent")
            ->get()->each(function ($row) use (&$blocks, $day) {
                $blocks[(int) $row->room_type_id][$day($row->date)] = [max(0, (int) $row->def), max(0, (int) $row->tent)];
            });

        $overbooking = [];
        DB::table('pms_overbooking_limits')->where('property_id', $propertyId)->whereIn('room_type_id', $roomTypes)->whereBetween('date', [$f, $t])
            ->get(['room_type_id', 'date', 'limit'])->each(function ($row) use (&$overbooking, $day) {
                $overbooking[(int) $row->room_type_id][$day($row->date)] = (int) $row->limit;
            });

        // Fidelio tamamlamasının yazdığı geçmiş gün (legacy_system dolu): oda / OOO / OOS sayısı Fidelio'nunki kalır, bugünkü oda tablosuyla
        // ezilmez (o günlerin istatistiği bundan hesaplanır); yalnız satış / blok kolonları yeniden yazılır (inceleme Dev4). Yalnız RS PMS'in ilk
        // kendi gününden önce: o günden sonrası her zaman bugünkü oda tablosundan (işaret yanlışlıkla kalmış olsa da).
        $legacy = [];
        DB::table('pms_inventory_daily')->where('property_id', $propertyId)->whereIn('room_type_id', $roomTypes)->whereBetween('date', [$f, $t])
            ->where('date', '<', FidelioCompletion::firstOwnDay($propertyId))->whereNotNull('legacy_system')->get(['room_type_id', 'date', 'physical_rooms', 'out_of_order', 'out_of_service'])
            ->each(function ($row) use (&$legacy, $day) {
                $legacy[(int) $row->room_type_id][$day($row->date)] = [(int) $row->physical_rooms, (int) $row->out_of_order, (int) $row->out_of_service];
            });

        $rows = [];
        $now = now();
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            foreach ($roomTypes as $typeId) {
                $ooo = $oos = 0;
                foreach ($outages as $o) {
                    if ((int) $o->room_type_id === $typeId && $day($o->date_from) <= $date && $day($o->date_to) > $date) {
                        $o->type === 'ooo' ? $ooo++ : ($o->type === 'oos' ? $oos++ : null);
                    }
                }
                $s = $sold[$typeId][$date] ?? [];
                [$blockDefinite, $blockTentative] = $blocks[$typeId][$date] ?? [0, 0];
                $soldDefinite = $s['def'] ?? 0;
                $count = (int) ($physical[$typeId] ?? 0);
                if (isset($legacy[$typeId][$date])) {
                    [$count, $ooo, $oos] = $legacy[$typeId][$date];
                }
                $rows[] = ['property_id' => $propertyId, 'room_type_id' => $typeId, 'date' => $date,
                    'physical_rooms' => $count, 'out_of_order' => $ooo, 'out_of_service' => $oos,
                    'sold_definite' => $soldDefinite, 'sold_tentative' => ($s['td'] ?? 0) + ($s['tn'] ?? 0),
                    'block_remaining_definite' => $blockDefinite, 'block_remaining_tentative' => $blockTentative,
                    'overbooking_limit' => $overbooking[$typeId][$date] ?? 0,
                    'available' => $count - $ooo - $soldDefinite - $blockDefinite, 'updated_at' => $now];
            }
        }
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('pms_inventory_daily')->upsert($chunk, ['property_id', 'room_type_id', 'date'],
                    ['physical_rooms', 'out_of_order', 'out_of_service', 'sold_definite', 'sold_tentative', 'block_remaining_definite',
                        'block_remaining_tentative', 'overbooking_limit', 'available', 'updated_at']);
            }
        });
    }

    /** Aralıkta her oda tipi × gün için satır var mı (EKSIK-47: GET yalnız okur; eksik gün varsa yalnız o aralık hesaplanır). */
    public function complete(int $propertyId, CarbonInterface $from, CarbonInterface $to): bool
    {
        $types = DB::table('pms_room_types')->where('property_id', $propertyId)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $days = (int) CarbonImmutable::parse($from)->startOfDay()->diffInDays(CarbonImmutable::parse($to)->startOfDay()) + 1;
        $have = DB::table('pms_inventory_daily as i')->join('pms_room_types as t', 't.id', '=', 'i.room_type_id')
            ->where('i.property_id', $propertyId)->where('t.is_pseudo', false)->whereNull('t.deleted_at')
            ->whereBetween('i.date', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])->count();

        return $have >= $types * $days;
    }
}
