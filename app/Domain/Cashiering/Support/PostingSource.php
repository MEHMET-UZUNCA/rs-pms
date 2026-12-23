<?php

namespace App\Domain\Cashiering\Support;

use Illuminate\Support\Facades\DB;

/**
 * HATA-160: başka folyoya yönlendirilmiş / aktarılmış kaydın kaynağı — "oda no + misafir" (Suite8 ana folyoda böyle gösterir). Yalnız okur:
 * yeni kayıtta origin_reservation_id, eski gece kayıtlarında reservation_night_id'nin rezervasyonu; aktarılmış eski kayıtta aktarım zinciri.
 * Kaynağı folyonun kendi rezervasyonu olan kayıtta gösterilmez. Oda, gecenin odasıdır (gece yoksa rezervasyonun odası).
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
                    ->whereIn('p.id', $chunk)->get(['p.id', 'p.transfer_from_id', 'p.origin_reservation_id', 'n.reservation_id as night_reservation_id', 'n.room_id']));
            }
            $rows = $rows->keyBy('id');
            $next = [];
            foreach ($walk as $id => $current) {
                $row = $rows->get($current);
                $source = $row ? ($row->origin_reservation_id ?? $row->night_reservation_id) : null;
                if ($source) {
                    $found[$id] ??= [(int) $source, null];
                    $found[$id][1] = (int) $row->night_reservation_id === $found[$id][0] ? $row->room_id : null;
                }
                // Aktarılmış kopyada gece yok: odası (ve eski kopyada kaynağı) aktarım zincirinin aslındadır
                if ($row && ! $row->night_reservation_id && $row->transfer_from_id) {
                    $next[$id] = (int) $row->transfer_from_id;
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
        $rooms = DB::table('pms_rooms')->whereIn('id', $reservations->pluck('room_id')->merge(array_column($found, 1))->filter()->unique()->all() ?: [0])->pluck('number', 'id');

        return array_filter(array_map(function ($f) use ($reservations, $rooms) {
            $r = $reservations->get($f[0]);

            return $r ? implode(' · ', array_filter([$rooms[$f[1] ?? $r->room_id] ?? null, $r->display_name ?: $r->confirmation_number])) : null;
        }, $found));
    }
}
