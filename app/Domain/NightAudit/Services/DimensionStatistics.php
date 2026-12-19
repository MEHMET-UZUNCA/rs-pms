<?php

namespace App\Domain\NightAudit\Services;

use App\Domain\Reservations\Support\ShareRoom;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Günlük istatistiğin toplam / oda tipi dışındaki boyutları (Suite8 Statistics by Market, Source, Rate Code, Nationality, Travel Agent,
 * Company): pms_daily_statistics'e dimension = market_segment / source / rate_code / nationality / agent / company satırları. docs/03.
 *
 *  - Oda gecesi, kişi, ücretsiz / otel kullanımı: o gün yazılmış (posted) geceler, içeride ya da çıkmış rezervasyon; günübirlik geceler
 *    toplam satırındaki gibi satılan odaya / kişiye sayılmaz (HATA-116, HATA-131). Market ve fiyat kodu gecenin kendi değeri (gece gece
 *    değişebilir), diğerleri rezervasyonun / misafir profilinin.
 *  - Gelir: o iş gününün gelir kayıtları (pms_postings), kaydın rezervasyonu üzerinden; market kaydın market kodu (yoksa rezervasyonun),
 *    fiyat kodu kaydın gecesinin (yoksa rezervasyonun). Rezervasyonsuz hesap (FA) kayıtları market kodu yoksa '' anahtarına yazılır;
 *    böylece her boyutun satırları toplanınca toplam satırını verir (HATA-131).
 *  - Geliş / çıkış / no-show / iptal / walk-in / günübirlik: rezervasyon sayısı, rezervasyonun değeriyle.
 *  - Anahtar: kod (market, kaynak, fiyat kodu), ülke kodu (uyruk), profil id (acenta, şirket); değeri olmayanlar '' anahtarında.
 *  - rooms_available boyut satırında 0 (toplanınca anlamsız); occupancy_pct otelin o günkü satılabilir odasına oran.
 * Gece kapanışının istatistik adımında ve pms:statistics-backfill ile geçmiş günler için yazılır; sil + yeniden yaz (idempotent).
 */
class DimensionStatistics
{
    public const DIMENSIONS = ['market_segment', 'source', 'rate_code', 'nationality', 'agent', 'company'];

    private const BUCKETS = ['breakfast_revenue' => ['breakfast'], 'lunch_revenue' => ['lunch'], 'dinner_revenue' => ['dinner'],
        'fnb_revenue' => ['food', 'beverage'], 'minibar_revenue' => ['minibar'], 'telephone_revenue' => ['telephone'],
        'allinc_food_revenue' => ['allinc_food'], 'allinc_beverage_revenue' => ['allinc_beverage'], 'other_revenue' => ['spa', 'laundry', 'other']];

    /** Günde bu boyutlara yazılacak veri var mı (yazılmış gece ya da kayıt). */
    public function hasData(int $propertyId, string $bd): bool
    {
        return DB::table('pms_reservation_nights')->where('property_id', $propertyId)->where('stay_date', $bd)->where('status', 'posted')->exists()
            || DB::table('pms_postings')->where('property_id', $propertyId)->where('business_date', $bd)->exists();
    }

    /** @return array<string, int> boyut => yazılan satır */
    public function write(int $propertyId, string $bd): array
    {
        DB::table('pms_daily_statistics')->where('property_id', $propertyId)->where('business_date', $bd)->whereIn('dimension', self::DIMENSIONS)->delete();
        $available = (int) DB::table('pms_daily_statistics')->where('property_id', $propertyId)->where('business_date', $bd)->where('dimension', 'total')->value('rooms_available')
            ?: (int) DB::table('pms_inventory_daily')->where('property_id', $propertyId)->where('date', $bd)->sum('physical_rooms');

        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->leftJoin('pms_market_segments as ms', 'ms.id', '=', 'n.market_segment_id')->leftJoin('pms_source_codes as sc', 'sc.id', '=', 'r.source_code_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->where('n.property_id', $propertyId)->where('n.stay_date', $bd)->where('n.status', 'posted')->whereIn('r.status', ['in_house', 'checked_out'])
            ->where('r.is_day_use', false)   // HATA-131: toplam satırı gibi
            ->get(['n.adults', 'n.children', 'n.is_complimentary', 'n.is_house_use', DB::raw(ShareRoom::primaryFlag('n').' AS is_primary'), 'ms.code as market_segment', 'sc.code as source', 'rc.code as rate_code',
                'p.nationality_code as nationality', 'r.agent_profile_id as agent', 'r.company_profile_id as company']);

        $postings = DB::table('pms_postings as x')->join('pms_transaction_codes as t', 't.id', '=', 'x.transaction_code_id')
            ->leftJoin('pms_reservations as r', 'r.id', '=', 'x.reservation_id')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')   // HATA-131: FA kayıtları da
            ->leftJoin('pms_reservation_nights as n', 'n.id', '=', 'x.reservation_night_id')   // nights:all — kaydın bağlı olduğu gece (fiyat kodu için)
            ->leftJoin('pms_market_segments as ms', 'ms.id', '=', DB::raw('COALESCE(x.market_segment_id, r.market_segment_id)'))
            ->leftJoin('pms_source_codes as sc', 'sc.id', '=', 'r.source_code_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', DB::raw('COALESCE(n.rate_code_id, r.rate_code_id)'))
            ->where('x.property_id', $propertyId)->where('x.business_date', $bd)->where('t.type', 'revenue')
            ->get(['x.net_amount', 'x.amount', 't.revenue_bucket', 'ms.code as market_segment', 'sc.code as source', 'rc.code as rate_code',
                'p.nationality_code as nationality', 'r.agent_profile_id as agent', 'r.company_profile_id as company']);

        $reservations = fn ($query) => $query->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->leftJoin('pms_market_segments as ms', 'ms.id', '=', 'r.market_segment_id')->leftJoin('pms_source_codes as sc', 'sc.id', '=', 'r.source_code_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'r.rate_code_id')
            ->get(['r.id', 'ms.code as market_segment', 'sc.code as source', 'rc.code as rate_code', 'p.nationality_code as nationality',
                'r.agent_profile_id as agent', 'r.company_profile_id as company']);
        $base = fn () => DB::table('pms_reservations as r')->where('r.property_id', $propertyId);
        $movements = [
            'arrivals' => $reservations($base()->where('r.check_in_business_date', $bd)),
            'departures' => $reservations($base()->where('r.check_out_business_date', $bd)),
            'no_shows' => $reservations($base()->where('r.status', 'no_show')->where('r.arrival_date', $bd)),
            'walk_ins' => $reservations($base()->where('r.is_walk_in', true)->where('r.check_in_business_date', $bd)),
            'rooms_day_use' => $reservations($base()->where('r.is_day_use', true)->where('r.check_in_business_date', $bd)),
            'cancellations' => $reservations($base()->whereIn('r.id', DB::table('pms_reservation_status_logs')->where('to_status', 'cancelled')
                ->where('business_date', $bd)->select('reservation_id'))),
        ];

        $written = [];
        $rows = [];   // performans: günün bütün boyut satırları toplu eklenir
        foreach (self::DIMENSIONS as $dimension) {
            $key = fn ($row) => (string) ($row->{$dimension} ?? '');
            $byNight = $nights->groupBy($key);
            $byPosting = $postings->groupBy($key);
            $byMovement = array_map(fn (Collection $rows) => $rows->groupBy($key), $movements);
            $keys = $byNight->keys()->merge($byPosting->keys())->merge(collect($byMovement)->flatMap(fn ($g) => $g->keys()))->unique()->values();
            foreach ($keys as $k) {
                $n = $byNight->get($k, collect());
                $x = $byPosting->get($k, collect());
                $sum = fn (array $buckets, string $col = 'net_amount') => round((float) $x->whereIn('revenue_bucket', $buckets)->sum($col), 2);
                // HATA-139: paylaşımlı oda birincil paylaşanın boyutuna bir oda; kişi ve gelir herkesin kendi boyutunda
                $rooms = $n->filter(fn ($night) => (int) $night->is_primary === 1);
                $sold = $rooms->count();
                $room = $sum(['room']);
                $rows[] = [
                    'property_id' => $propertyId, 'business_date' => $bd, 'dimension' => $dimension, 'dimension_key' => mb_substr((string) $k, 0, 50),
                    'rooms_sold' => $sold, 'rooms_comp' => $rooms->where('is_complimentary', true)->count(), 'rooms_house_use' => $rooms->where('is_house_use', true)->count(),
                    'adults' => (int) $n->sum('adults'), 'children' => (int) $n->sum('children'),
                    'room_revenue' => $room, 'room_revenue_gross' => $sum(['room'], 'amount'),
                    'total_revenue' => round((float) $x->sum('net_amount'), 2), 'total_revenue_gross' => round((float) $x->sum('amount'), 2),
                    'adr' => $sold > 0 ? round($room / $sold, 2) : 0, 'revpar' => $available > 0 ? round($room / $available, 2) : 0,
                    'occupancy_pct' => $available > 0 ? round($sold / $available * 100, 2) : 0,
                    'created_at' => now(), 'updated_at' => now(),
                ] + array_map(fn ($buckets) => $sum($buckets), self::BUCKETS)
                  + array_map(fn ($groups) => $groups->get($k, collect())->count(), $byMovement);
            }
            $written[$dimension] = $keys->count();
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('pms_daily_statistics')->insert($chunk);
        }

        return $written;
    }
}
