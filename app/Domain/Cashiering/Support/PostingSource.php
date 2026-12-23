<?php

namespace App\Domain\Cashiering\Support;

use Illuminate\Support\Facades\DB;

/**
 * HATA-160: başka folyoya yönlendirilmiş / aktarılmış kaydın kaynağı — "oda no + misafir" (Suite8 ana folyoda böyle gösterir). Yalnız okur:
 * yeni kayıtta origin_reservation_id, eski gece kayıtlarında reservation_night_id'nin rezervasyonu; aktarılmış, çevrilmiş, düzeltilmiş ya da
 * indirimli kayıtta aslına giden zincir. Kaynağı folyonun kendi rezervasyonu olan ya da hiç yazılmamış (eski) kayıtta boştur, tahmin edilmez.
 * Oda, kaydın gecesinin odasıdır; gece bağı yoksa (minibar, restoran, sabit ücret, elle kayıt) o günün gecesinin, o da yoksa rezervasyonun odası.
 */
final class PostingSource
{
    /**
     * @param  iterable<int>  $postingIds
     * @return array<int, string> kayıt id => "101 · Yılmaz, Ali"
     */
    public static function labels(iterable $postingIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', collect($postingIds)->all()))));
        $found = [];     // istenen kayıt => [rezervasyon, gece]
        $walk = array_combine($ids, $ids);   // istenen kayıt => zincirde bakılan kayıt
        for ($n = 0; $walk && $n < 20; $n++) {
            $rows = collect();
            foreach (array_chunk(array_values(array_unique($walk)), 1000) as $chunk) {   // nights:all — kaydın gecesi iptal edilmiş olsa da kaynağı gösterilir
                $rows = $rows->concat(DB::table('pms_postings as p')->leftJoin('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')
                    ->whereIn('p.id', $chunk)->get(['p.id', 'p.transfer_from_id', 'p.reversal_of_id', 'p.adjustment_of_id', 'p.discount_of_id', 'p.business_date', 'p.stay_date', 'p.origin_reservation_id', 'n.reservation_id as night_reservation_id', 'n.room_id']));
            }
            $rows = $rows->keyBy('id');
            $next = [];
            foreach ($walk as $id => $current) {
                $row = $rows->get($current);
                $source = $row ? ($row->origin_reservation_id ?? $row->night_reservation_id) : null;
                if ($source) {
                    // Zincirin aslındaki kaynak geçerlidir (eski kayıtta kopyanın kaynağı ana folyonun rezervasyonu olabilir)
                    $found[$id] = [(int) $source, (int) $row->night_reservation_id === (int) $source ? $row->room_id : null, substr((string) ($row->stay_date ?? $row->business_date), 0, 10)];
                }
                // Aktarılmış kopyada ve ters kayıtta gece yok: odası (ve eski kayıtta kaynağı) zincirin aslındadır
                $parent = $row ? ($row->transfer_from_id ?? $row->reversal_of_id ?? $row->adjustment_of_id ?? $row->discount_of_id) : null;
                if ($parent && ! $row->night_reservation_id) {
                    $next[$id] = (int) $parent;
                }
            }
            $walk = $next;
        }
        if (! $found) {
            return [];
        }
        $own = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->whereIn('p.id', array_keys($found))->pluck('f.reservation_id', 'p.id');
        $found = array_filter($found, fn ($f, $id) => (int) ($own[$id] ?? 0) !== $f[0], ARRAY_FILTER_USE_BOTH);
        $reservations = DB::table('pms_reservations as r')->leftJoin('pms_profiles as g', 'g.id', '=', 'r.profile_id')
            ->whereIn('r.id', array_unique(array_column($found, 0)) ?: [0])->get(['r.id', 'r.room_id', 'r.confirmation_number', 'g.display_name'])->keyBy('id');
        // Gece bağı olmayan kayıt: o günün gecesindeki oda (sonradan oda değişmiş olabilir)
        $days = [];
        foreach (array_filter($found, fn ($f) => ! $f[1]) as $f) {
            $days[$f[2]][$f[0]] = $f[0];
        }
        foreach ($days as $day => $list) {   // nights:all — iptal gecenin odası boştur, aşağıda elenir
            $days[$day] = DB::table('pms_reservation_nights')->where('stay_date', $day)->whereIn('reservation_id', $list)->whereNotNull('room_id')->pluck('room_id', 'reservation_id')->all();
        }
        $found = array_map(fn ($f) => [$f[0], $f[1] ?? $days[$f[2]][$f[0]] ?? null], $found);
        $rooms = DB::table('pms_rooms')->whereIn('id', $reservations->pluck('room_id')->merge(array_column($found, 1))->filter()->unique()->all() ?: [0])->pluck('number', 'id');

        return array_filter(array_map(function ($f) use ($reservations, $rooms) {
            $r = $reservations->get($f[0]);

            return $r ? implode(' · ', array_filter([$rooms[$f[1] ?? $r->room_id] ?? null, $r->display_name ?: $r->confirmation_number])) : null;
        }, $found));
    }
}
