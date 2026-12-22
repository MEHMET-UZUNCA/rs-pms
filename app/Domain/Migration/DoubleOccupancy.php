<?php

namespace App\Domain\Migration;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aynı oda, aynı gece iki konaklayan (paylaşım grubu ortak değil): Fidelio'da SHARENUMBER'sız aynı odaya yazılmış iki misafir. Parti aktarımı
 * kaydı yine yazar (engellemez) ama sessiz geçmez: partinin sonucunda uyarı + sayı, mutabakatta liste (oda, geceler, iki onay numarası).
 *
 * Varsayılan (Suite8): yalnız gelecek ve içerideki geceler (gece >= iş günü), yalnız gelecek / içerideki rezervasyonlar (onaylı, kesin
 * olmayan, içeride). Günübirlik + konaklayan ve geçmiş geceler uyarı değildir; iptal edilmiş gece sayılmaz.
 */
final class DoubleOccupancy
{
    private const STATUSES = ['confirmed', 'tentative', 'in_house'];

    /** Tek sorguya bağlanan en çok rezervasyon id'si. */
    private const CHUNK = 1000;

    /**
     * Çakışan çiftler, çift ve oda başına gruplanmış (a < b).
     *
     * @param  list<int>|null  $ids  yalnız bu rezervasyonlardan birinin karıştığı çiftler (parti); null: hepsi
     * @return list<array{room: string, from: string, to: string, nights: int, a: string, b: string}>
     */
    public static function find(int $propertyId, string $from, ?array $ids = null): array
    {
        // Büyük CSV aktarımı: id listesi iki kez bağlanır, veritabanının yer tutucu sınırı (65.535) aşılmasın diye parça parça sorulur.
        // Üyeleri ayrı parçalara düşen çift iki kez gelir: çift + gece anahtarıyla bir kez sayılır.
        $rows = [];
        foreach ($ids === null ? [null] : array_chunk(array_values(array_unique($ids)), self::CHUNK) as $part) {
            foreach (self::nights($propertyId, $from, $part) as $r) {
                $rows[$r->a_id.'|'.$r->b_id.'|'.$r->room.'|'.substr((string) $r->stay_date, 0, 10)] = $r;
            }
        }
        uasort($rows, fn ($x, $y) => strcmp((string) $x->room, (string) $y->room) ?: strcmp((string) $x->stay_date, (string) $y->stay_date)
            ?: [(int) $x->a_id, (int) $x->b_id] <=> [(int) $y->a_id, (int) $y->b_id]);
        $out = [];
        foreach ($rows as $r) {
            $key = $r->a_id.'|'.$r->b_id.'|'.$r->room;
            $date = substr((string) $r->stay_date, 0, 10);
            $out[$key] ??= ['room' => (string) $r->room, 'from' => $date, 'to' => $date, 'nights' => 0, 'a' => (string) $r->a, 'b' => (string) $r->b];
            $out[$key]['to'] = max($out[$key]['to'], $date);
            $out[$key]['nights']++;
        }

        return array_values($out);
    }

    /** @param  list<int>|null  $ids */
    private static function nights(int $propertyId, string $from, ?array $ids): Collection
    {
        return DB::table('pms_reservation_nights as n1')
            ->join('pms_reservation_nights as n2', fn ($j) => $j->on('n2.room_id', '=', 'n1.room_id')->on('n2.stay_date', '=', 'n1.stay_date')
                ->on('n2.reservation_id', '>', 'n1.reservation_id'))
            ->join('pms_reservations as r1', 'r1.id', '=', 'n1.reservation_id')
            ->join('pms_reservations as r2', 'r2.id', '=', 'n2.reservation_id')
            ->join('pms_rooms as rm', 'rm.id', '=', 'n1.room_id')
            ->where('n1.property_id', $propertyId)->where('n1.stay_date', '>=', $from)
            ->where('n1.status', '<>', 'cancelled')->where('n2.status', '<>', 'cancelled')
            ->whereIn('r1.status', self::STATUSES)->whereIn('r2.status', self::STATUSES)
            ->where('r1.is_day_use', false)->where('r2.is_day_use', false)
            ->where(fn ($q) => $q->whereNull('r1.share_group_id')->orWhereNull('r2.share_group_id')->orWhereColumn('r1.share_group_id', '<>', 'r2.share_group_id'))
            ->when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('n1.reservation_id', $ids)->orWhereIn('n2.reservation_id', $ids)))
            ->get(['rm.number as room', 'n1.stay_date', 'r1.id as a_id', 'r2.id as b_id', 'r1.confirmation_number as a', 'r2.confirmation_number as b']);
    }
}
