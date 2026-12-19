<?php

namespace App\Domain\NightAudit\Services;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Support\ShareRoom;
use Illuminate\Support\Facades\DB;

/**
 * Günlük istatistiğin toplam ve oda tipi satırları (pms_daily_statistics, dimension = total / room_type). docs/03.
 * Gece kapanışının istatistik adımı yazar (toplam + oda tipi); pms:statistics-backfill geçmiş günlerde yalnız oda tipi satırlarını yeniden
 * yazar (toplam satırına dokunmaz). HATA-131: oda tipi satırının oda gecesi / kişisi toplam satırındaki gibi (günübirlik hariç), geliri o
 * günün gelir kayıtlarından (kaydın gecesinin, yoksa rezervasyonun oda tipi; oda dışı gelir dahil); oda tipine bağlanamayan gelir ''
 * anahtarlı satırda. Böylece oda tipi satırları toplanınca toplam satırını verir. Envanteri olmayan gün (Fidelio geçmişi): gecesi / geliri
 * olan oda tipleri envanteri 0 ile yazılır. HATA-139: paylaşımlı oda bir oda sayılır (ShareRoom), kişiler ayrı ayrı.
 */
class DailyStatistics
{
    /**
     * pms_daily_revenue: günün gelir kayıtları işlem kodu ve satış noktası bazında (sil + yeniden yaz). Toplam satırıyla aynı kayıt kümesi
     * (property, business_date, type = revenue): Manager raporu ile Daily Revenue raporu tutar (Suite8). Gece kapanışı ve
     * pms:statistics-backfill --overwrite --totals yazar. @return int yazılan satır
     */
    public function writeRevenue(int $propertyId, string $bd): int
    {
        DB::table('pms_daily_revenue')->where('property_id', $propertyId)->where('business_date', $bd)->delete();
        $rows = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy('p.transaction_code_id', 'p.outlet_id')
            ->selectRaw('p.transaction_code_id, p.outlet_id, COUNT(*) AS c, SUM(p.net_amount) AS net, SUM(p.tax_amount) AS tax, SUM(p.amount) AS gross')->get();
        foreach ($rows as $row) {
            DB::table('pms_daily_revenue')->insert(['property_id' => $propertyId, 'business_date' => $bd, 'transaction_code_id' => $row->transaction_code_id,
                'outlet_id' => $row->outlet_id, 'postings_count' => $row->c, 'net_amount' => $row->net, 'tax_amount' => $row->tax, 'gross_amount' => $row->gross,
                'created_at' => now(), 'updated_at' => now()]);
        }

        return $rows->count();
    }

    /** Toplam (isteğe bağlı) ve oda tipi satırlarını siler ve yeniden yazar. @return int yazılan oda tipi sayısı ('' satırı hariç) */
    public function write(int $propertyId, string $bd, bool $withTotal = true): int
    {
        $rows = DB::table('pms_inventory_daily as i')->join('pms_room_types as rt', 'rt.id', '=', 'i.room_type_id')
            ->where('i.property_id', $propertyId)->where('i.date', $bd)->select('i.*', 'rt.code', 'rt.beds')->get();
        // Envanter satırı olmayan (ör. Fidelio'dan aktarılan geçmiş gün) ama o gün gecesi ya da geliri olan oda tipleri envanteri 0 ile
        $used = DB::table('pms_reservation_nights')->where('property_id', $propertyId)->where('stay_date', $bd)->where('status', 'posted')->distinct()->pluck('room_type_id')
            ->merge(DB::table('pms_postings as p')->leftJoin('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')   // nights:all — kaydın gecesi
                ->leftJoin('pms_reservations as r', 'r.id', '=', 'p.reservation_id')->where('p.property_id', $propertyId)->where('p.business_date', $bd)
                ->selectRaw('DISTINCT COALESCE(n.room_type_id, r.room_type_id) AS t')->pluck('t'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->diff($rows->pluck('room_type_id')->map(fn ($id) => (int) $id));
        if ($used->isNotEmpty()) {
            $zero = ['physical_rooms' => 0, 'out_of_order' => 0, 'out_of_service' => 0, 'sold_tentative' => 0, 'block_remaining_definite' => 0, 'block_remaining_tentative' => 0];
            $rows = $rows->concat(DB::table('pms_room_types')->where('property_id', $propertyId)->whereIn('id', $used->all())->orderBy('id')->get(['id', 'code', 'beds'])
                ->map(fn ($t) => (object) ($zero + ['room_type_id' => $t->id, 'code' => $t->code, 'beds' => (int) $t->beds])));
        }

        // HATA-131: oda tipi satırının geliri de toplam satırı gibi o günün gelir kayıtlarından — kaydın gecesinin (yoksa rezervasyonun) oda
        // tipine. Oda tipine bağlanamayan kayıtlar (rezervasyonsuz hesap / FA, envanterde olmayan tip) '' anahtarlı oda tipi satırına; böylece
        // oda tipi satırları toplanınca toplam satırını verir.
        $typeIds = $rows->pluck('room_type_id')->map(fn ($id) => (string) $id)->all();
        $byType = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->leftJoin('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')->leftJoin('pms_reservations as r', 'r.id', '=', 'p.reservation_id')   // nights:all — kaydın bağlı olduğu gece (oda tipi için)
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy(DB::raw('COALESCE(n.room_type_id, r.room_type_id)'), 't.revenue_bucket')
            ->selectRaw('COALESCE(n.room_type_id, r.room_type_id) AS type_id, t.revenue_bucket AS bucket, SUM(p.net_amount) AS net_amount, SUM(p.amount) AS amount')->get()
            ->each(function ($row) use ($typeIds) {
                $row->type_key = in_array((string) $row->type_id, $typeIds, true) ? (string) $row->type_id : '';
            });
        // $type null: otelin bütün kayıtları (toplam satırı); dolu: o oda tipi anahtarının kayıtları
        $bucket = fn (array $buckets, string $col = 'net_amount', ?string $type = null) => $type === null
            ? (float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
                ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', 'revenue')->whereIn('t.revenue_bucket', $buckets)->sum("p.{$col}")
            : round((float) $byType->where('type_key', $type)->whereIn('bucket', $buckets)->sum($col), 2);
        $all = ['room', 'breakfast', 'lunch', 'dinner', 'allinc_food', 'allinc_beverage', 'food', 'beverage', 'minibar', 'telephone', 'spa', 'laundry', 'other'];
        // HATA-116: günübirlik oda satılan odaya (doluluk) sayılmaz, rooms_day_use'a sayılır; geliri oda gelirindedir (Suite8)
        $sold = fn (?int $typeId, bool $dayUse = false) => ReservationNight::query()->where('property_id', $propertyId)->where('stay_date', $bd)->where('status', 'posted')
            ->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['in_house', 'checked_out'])->where('is_day_use', $dayUse));
        // HATA-139 (Suite8): paylaşımlı oda bir oda sayılır (birincil paylaşanın gecesi); kişiler bütün gecelerden. Gece status süzgeci $sold'da
        $room = fn (?int $typeId, bool $dayUse = false) => $sold($typeId, $dayUse)->whereRaw(ShareRoom::primaryNight('pms_reservation_nights'));

        $insert = function (string $dimension, string $key, $inventory, ?int $typeId) use ($propertyId, $bd, $sold, $room, $bucket, $all) {
            $rev = $typeId === null ? null : ($typeId > 0 ? (string) $typeId : '');   // -1: oda tipine bağlanamayan gelir satırı
            $available = (int) $inventory->sum('physical_rooms');
            $roomsSold = $room($typeId)->count();
            $roomRevenue = $bucket(['room'], 'net_amount', $rev);
            $total = $bucket($all, 'net_amount', $rev);
            DB::table('pms_daily_statistics')->insert([
                'property_id' => $propertyId, 'business_date' => $bd, 'dimension' => $dimension, 'dimension_key' => $key,
                'rooms_available' => $available, 'rooms_ooo' => (int) $inventory->sum('out_of_order'), 'rooms_oos' => (int) $inventory->sum('out_of_service'),
                'rooms_sold' => $roomsSold, 'rooms_comp' => $room($typeId)->where('is_complimentary', true)->count(),
                'rooms_house_use' => $room($typeId)->where('is_house_use', true)->count(),
                                'beds_available' => (int) $inventory->sum(fn ($i) => $i->physical_rooms * $i->beds),
                'adults' => (int) (clone $sold($typeId))->sum('adults'), 'children' => (int) (clone $sold($typeId))->sum('children'),
                'arrivals' => Reservation::query()->where('property_id', $propertyId)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'departures' => Reservation::query()->where('property_id', $propertyId)->where('check_out_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'no_shows' => Reservation::query()->where('property_id', $propertyId)->where('status', 'no_show')->where('arrival_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                // L2: önceden hep 0 kalan sütunlar
                'walk_ins' => Reservation::query()->where('property_id', $propertyId)->where('is_walk_in', true)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'rooms_day_use' => Reservation::query()->where('property_id', $propertyId)->where('is_day_use', true)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'cancellations' => DB::table('pms_reservation_status_logs as l')->join('pms_reservations as r', 'r.id', '=', 'l.reservation_id')
                    ->where('r.property_id', $propertyId)->where('l.to_status', 'cancelled')->where('l.business_date', $bd)
                    ->when($typeId, fn ($q) => $q->where('r.room_type_id', $typeId))->distinct()->count('l.reservation_id'),
                'rooms_sold_tentative' => (int) $inventory->sum('sold_tentative'),
                'blocks_definite' => (int) $inventory->sum('block_remaining_definite'), 'blocks_tentative' => (int) $inventory->sum('block_remaining_tentative'),
                'room_revenue_gross' => $bucket(['room'], 'amount', $rev), 'total_revenue_gross' => $bucket($all, 'amount', $rev),
                'telephone_revenue' => $bucket(['telephone'], 'net_amount', $rev),
                'allinc_food_revenue' => $bucket(['allinc_food'], 'net_amount', $rev), 'allinc_beverage_revenue' => $bucket(['allinc_beverage'], 'net_amount', $rev),
                'room_revenue' => $roomRevenue,
                'breakfast_revenue' => $bucket(['breakfast'], 'net_amount', $rev), 'lunch_revenue' => $bucket(['lunch'], 'net_amount', $rev),
                'dinner_revenue' => $bucket(['dinner'], 'net_amount', $rev),
                'fnb_revenue' => $bucket(['food', 'beverage'], 'net_amount', $rev), 'minibar_revenue' => $bucket(['minibar'], 'net_amount', $rev),
                'other_revenue' => $bucket(['spa', 'laundry', 'other'], 'net_amount', $rev), 'total_revenue' => $total,
                'occupancy_pct' => $available > 0 ? round($roomsSold / $available * 100, 2) : 0,
                'adr' => $roomsSold > 0 ? round($roomRevenue / $roomsSold, 2) : 0,
                'revpar' => $available > 0 ? round($roomRevenue / $available, 2) : 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };

        DB::table('pms_daily_statistics')->where('property_id', $propertyId)->where('business_date', $bd)
            ->whereIn('dimension', $withTotal ? ['total', 'room_type'] : ['room_type'])->delete();
        if ($withTotal) {
            $insert('total', '', $rows, null);
        }
        foreach ($rows as $row) {
            $insert('room_type', $row->code, collect([$row]), (int) $row->room_type_id);
        }
        if ($byType->where('type_key', '')->contains(fn ($r) => (float) $r->net_amount != 0.0 || (float) $r->amount != 0.0)) {
            $insert('room_type', '', collect(), -1);   // envanteri / gecesi yok; yalnız gelir
        }

        return $rows->count();
    }
}
