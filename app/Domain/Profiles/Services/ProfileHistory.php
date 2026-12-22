<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyStays;
use App\Domain\Profiles\Models\Profile;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Profil kartı "Geçmiş konaklamalar": RS PMS rezervasyonları ve Fidelio geçmiş konaklamaları (pms_legacy_stays, salt okunur) tek listede,
 * en yeni önce, sayfalı. Fidelio satırı "Fidelio" etiketlidir, RS PMS'te aynı rezervasyon varsa gösterilmez (RS PMS kaydı kazanır).
 * İstatistik satırı (ProfileStatistics::for) bu listeden toplanmaz: Fidelio toplamları pms_profile_stats'tan gelir (çift sayım olmaz).
 */
class ProfileHistory
{
    public const PER_PAGE = 20;

    public const PAGE = 'hpage';

    /** Profil tipine göre rezervasyon kolonu (Suite8: bireyde misafir, şirket / acenta / kaynak / grupta bağlı rezervasyonlar) */
    public static function column(Profile $profile): string
    {
        return match ($profile->type) {
            'company' => 'company_profile_id', 'travel_agent' => 'agent_profile_id', 'source' => 'source_profile_id', 'group' => 'group_profile_id', default => 'profile_id'
        };
    }

    public static function page(Profile $profile, int $page = 1, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $column = self::column($profile);
        $rs = DB::table('pms_reservations as r')->join('pms_profiles as g', 'g.id', '=', 'r.profile_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'r.rate_code_id')->where('r.'.$column, $profile->id);
        $legacy = self::legacy($profile);
        $total = (clone $rs)->count() + ($legacy ? (clone $legacy)->count() : 0);
        $page = max(1, $page);

        $rs->select([DB::raw("'rs' AS source"), 'r.id', 'r.confirmation_number', DB::raw('NULL AS legacy_id'), 'r.arrival_date', 'r.departure_date', 'r.nights', 'r.status',
            'r.total_room_amount', DB::raw('NULL AS amount'), DB::raw('NULL AS currency_code'), 'g.display_name', 'rm.number AS room', 'rc.code AS rate_code']);
        if ($legacy) {
            $legacy->select([DB::raw("'fidelio' AS source"), 's.id', 's.confirmation_number', 's.legacy_id', 's.arrival_date', 's.departure_date', 's.nights', 's.status',
                DB::raw('0 AS total_room_amount'), 's.amount', 's.currency_code', 'g.display_name', 's.room_number AS room', 's.rate_code']);
            $rs->unionAll($legacy);
        }
        $rows = DB::query()->fromSub($rs, 'h')->orderByDesc('arrival_date')->orderBy('source')->orderByDesc('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        // RS PMS satırları: H2-6 oda geliri (kaydedilmiş / planlanan); Fidelio satırı kendi tutarı, para birimiyle
        $rsRows = ProfileStatistics::withRoomRevenue($rows->where('source', 'rs')->values())->keyBy('id');
        $rows = $rows->map(function ($r) use ($rsRows) {
            if ($r->source === 'rs') {
                return $rsRows[$r->id];
            }
            $r->room_revenue = (float) $r->amount;
            $r->revenue_posted = $r->status === 'checked_out';

            return $r;
        });

        return new LengthAwarePaginator($rows, $total, $perPage, $page, ['pageName' => self::PAGE]);
    }

    /** Profilin Fidelio geçmiş satırları (RS PMS'te aynı rezervasyon olanlar hariç); grup / kaynak profilinde kaynakta bilgi yok: null */
    public static function legacy(Profile $profile): ?Builder
    {
        $q = DB::table(LegacyStays::TABLE.' as s')->leftJoin('pms_profiles as g', 'g.id', '=', 's.profile_id')->where('s.property_id', $profile->property_id)
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pms_reservations as x')->whereColumn('x.property_id', 's.property_id')
                ->whereColumn('x.legacy_system', 's.legacy_system')->whereColumn('x.legacy_id', 's.legacy_id'));
        if ($profile->type === 'individual') {
            $legacyIds = LegacyStays::legacyIdsOf($profile->id);

            return $q->where(fn ($w) => $w->where('s.profile_id', $profile->id)
                ->when($legacyIds, fn ($o) => $o->orWhere(fn ($n) => $n->whereNull('s.profile_id')->where('s.legacy_system', FidelioImporter::SYSTEM)->whereIn('s.profile_legacy_id', $legacyIds))));
        }
        $column = ['company' => 'company_legacy_id', 'travel_agent' => 'agent_legacy_id'][$profile->type] ?? null;
        if ($column === null || $profile->legacy_id === null || $profile->legacy_system !== FidelioImporter::SYSTEM) {
            return null;
        }

        return $q->where('s.role', 'guest')->where('s.legacy_system', FidelioImporter::SYSTEM)->whereIn('s.'.$column, LegacyStays::legacyIdsOf($profile->id));
    }

    /** "Fidelio kaydı" ekranı: satır bu profilin listesinde mi */
    public static function owns(Profile $profile, string $legacyId): bool
    {
        return (bool) self::legacy($profile)?->where('s.legacy_id', $legacyId)->exists();
    }
}
