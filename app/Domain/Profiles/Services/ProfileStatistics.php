<?php

namespace App\Domain\Profiles\Services;

use Illuminate\Support\Facades\DB;

/**
 * Suite8 profil istatistiği (Profile → Statistics / History): konaklama sayısı, gece, gelir (oda ve toplam, vergiler dahil), iptal ve
 * no-show sayısı, ilk ve son konaklama. Rezervasyon ve folyo kayıtlarından anlık hesaplanır (ayrı tablo güncel tutulmaz). Bireyde misafir,
 * şirket / acenta / kaynak / grupta o profile bağlı rezervasyonlar.
 */
class ProfileStatistics
{
    public const STAYED = ['in_house', 'checked_out'];

    /** @return array{stays: int, nights: int, room_revenue: float, total_revenue: float, cancellations: int, no_shows: int, first_stay: ?string, last_stay: ?string} */
    public static function for(int $profileId, string $column = 'profile_id'): array
    {
        $base = fn () => DB::table('pms_reservations')->where($column, $profileId);
        $stays = $base()->whereIn('status', self::STAYED)
            ->selectRaw('COUNT(*) AS stays, COALESCE(SUM(nights), 0) AS nights, MIN(arrival_date) AS first_stay, MAX(departure_date) AS last_stay')->first();
        $counts = $base()->whereIn('status', ['cancelled', 'no_show'])->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $revenue = DB::table('pms_postings as p')->join('pms_reservations as r', 'r.id', '=', 'p.reservation_id')
            ->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('r.'.$column, $profileId)->where('t.type', 'revenue')
            ->selectRaw("COALESCE(SUM(p.amount), 0) AS total, COALESCE(SUM(CASE WHEN t.revenue_bucket = 'room' THEN p.amount ELSE 0 END), 0) AS room")->first();

        return [
            'stays' => (int) $stays->stays, 'nights' => (int) $stays->nights,
            'room_revenue' => round((float) $revenue->room, 2), 'total_revenue' => round((float) $revenue->total, 2),
            'cancellations' => (int) ($counts['cancelled'] ?? 0), 'no_shows' => (int) ($counts['no_show'] ?? 0),
            'first_stay' => $stays->first_stay ? substr((string) $stays->first_stay, 0, 10) : null,
            'last_stay' => $stays->last_stay ? substr((string) $stays->last_stay, 0, 10) : null,
        ];
    }
}
