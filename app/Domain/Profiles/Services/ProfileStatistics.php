<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Reservations\Services\ContractExchangeRate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 profil istatistiği (Profile → Statistics / History): konaklama sayısı, gece, gelir (oda ve toplam, vergiler dahil), iptal ve
 * no-show sayısı, ilk ve son konaklama. Rezervasyon ve folyo kayıtlarından anlık hesaplanır (ayrı tablo güncel tutulmaz). Bireyde misafir,
 * şirket / acenta / kaynak / grupta o profile bağlı rezervasyonlar. Bireyde eski PMS geçmişi (pms_profile_stats: Fidelio'da kesimden önce
 * ayrılmış, RS PMS'e rezervasyon olarak aktarılmamış konaklamalar) eklenir; çift sayım olmaz.
 */
class ProfileStatistics
{
    public const STAYED = ['in_house', 'checked_out'];

    /** H2-6: konaklama geçmişinde kaydedilmiş (posted) gelir gösterilen durumlar; gelecek konaklamada planlanan tutar */
    public const POSTED_STATUSES = ['in_house', 'checked_out', 'no_show'];

    private const ROOM_AMOUNT = "CASE WHEN t.revenue_bucket = 'room' THEN p.amount ELSE 0 END";

    /** Gelir kayıtları (istatistik satırı ve konaklama geçmişi aynı kaynaktan) */
    private static function revenue(): Builder
    {
        return DB::table('pms_postings as p')->join('pms_reservations as r', 'r.id', '=', 'p.reservation_id')
            ->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('t.type', 'revenue');
    }

    /**
     * H2-6 — Varsayılan (Suite8): konaklama geçmişinin oda geliri. Başlamış / bitmiş konaklamada (içeride, çıkış yapmış, no-show) kaydedilmiş oda
     * geliri (istatistik satırıyla aynı kaynak), gelecek konaklamada planlanan tutar (total_room_amount). Satırlara `room_revenue` ve `revenue_posted` ekler.
     *
     * @param  Collection<int, object>  $rows  id, property_id, status, arrival_date, currency_code, total_room_amount
     * @return Collection<int, object>
     */
    public static function withRoomRevenue(Collection $rows): Collection
    {
        $ids = $rows->filter(fn ($r) => in_array($r->status, self::POSTED_STATUSES, true))->pluck('id');
        $posted = $ids->isEmpty() ? collect() : self::revenue()->whereIn('r.id', $ids)->groupBy('r.id')
            ->selectRaw('r.id, COALESCE(SUM('.self::ROOM_AMOUNT.'), 0) AS room')->pluck('room', 'id');

        // FD-11: yazılmamış konaklama rezervasyonun sözleşme kuruyla (ContractExchangeRate), sözleşmesizde geliş günü kuruyla
        $contract = DB::table('pms_reservations')->whereIn('id', $rows->reject(fn ($r) => in_array($r->status, self::POSTED_STATUSES, true))->pluck('id')->all() ?: [0])
            ->pluck('fx_contract_date', 'id');

        return $rows->map(function ($r) use ($posted, $contract) {
            $r->revenue_posted = in_array($r->status, self::POSTED_STATUSES, true);
            $r->room_revenue = $r->revenue_posted ? round((float) ($posted[$r->id] ?? 0), 2) : round((float) $r->total_room_amount
                * (float) (ContractExchangeRate::rate((object) ['property_id' => $r->property_id, 'fx_contract_date' => $contract[$r->id] ?? null],
                    $r->currency_code, substr((string) $r->arrival_date, 0, 10)) ?? 0), 2);

            return $r;
        });
    }

    /** @return array{stays: int, nights: int, room_revenue: float, total_revenue: float, cancellations: int, no_shows: int, first_stay: ?string, last_stay: ?string} */
    public static function for(int $profileId, string $column = 'profile_id'): array
    {
        $base = fn () => DB::table('pms_reservations')->where($column, $profileId);
        $stays = $base()->whereIn('status', self::STAYED)
            ->selectRaw('COUNT(*) AS stays, COALESCE(SUM(nights), 0) AS nights, MIN(arrival_date) AS first_stay, MAX(departure_date) AS last_stay')->first();
        $counts = $base()->whereIn('status', ['cancelled', 'no_show'])->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $revenue = self::revenue()->where('r.'.$column, $profileId)
            ->selectRaw('COALESCE(SUM(p.amount), 0) AS total, COALESCE(SUM('.self::ROOM_AMOUNT.'), 0) AS room')->first();

        $legacy = $column === 'profile_id' ? DB::table('pms_profile_stats')->where('profile_id', $profileId)->first() : null;
        $first = array_filter([$stays->first_stay ? substr((string) $stays->first_stay, 0, 10) : null, $legacy?->first_stay_date ? substr((string) $legacy->first_stay_date, 0, 10) : null]);
        $last = array_filter([$stays->last_stay ? substr((string) $stays->last_stay, 0, 10) : null, $legacy?->last_stay_date ? substr((string) $legacy->last_stay_date, 0, 10) : null]);

        return [
            'stays' => (int) $stays->stays + (int) ($legacy->stays ?? 0), 'nights' => (int) $stays->nights + (int) ($legacy->nights ?? 0),
            'room_revenue' => round((float) $revenue->room + (float) ($legacy->room_revenue ?? 0), 2),
            'total_revenue' => round((float) $revenue->total + (float) ($legacy->total_revenue ?? 0), 2),
            'cancellations' => (int) ($counts['cancelled'] ?? 0) + (int) ($legacy->cancellations ?? 0), 'no_shows' => (int) ($counts['no_show'] ?? 0) + (int) ($legacy->no_shows ?? 0),
            'first_stay' => $first ? min($first) : null,
            'last_stay' => $last ? max($last) : null,
        ];
    }
}
