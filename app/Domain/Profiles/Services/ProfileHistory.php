<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\LegacyStays;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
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

        $rs->select([DB::raw("'rs' AS source"), 'r.id', 'r.confirmation_number', DB::raw('NULL AS legacy_id'), DB::raw('1 AS rooms'), 'r.arrival_date', 'r.departure_date', 'r.nights', 'r.status',
            'r.total_room_amount', DB::raw('NULL AS amount'), 'r.currency_code', 'g.display_name', 'rm.number AS room', 'rc.code AS rate_code', 'r.property_id']);
        if ($legacy) {
            $legacy->select([DB::raw("'fidelio' AS source"), 's.id', 's.confirmation_number', 's.legacy_id', 's.rooms', 's.arrival_date', 's.departure_date', 's.nights', 's.status',
                DB::raw('0 AS total_room_amount'), 's.amount', 's.currency_code', 'g.display_name', 's.room_number AS room', 's.rate_code', 's.property_id']);
            $rs->unionAll($legacy);
        }
        $rows = DB::query()->fromSub($rs, 'h')->orderByDesc('arrival_date')->orderBy('source')->orderByDesc('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        // RS PMS satırları: H2-6 oda geliri (kaydedilmiş / planlanan); Fidelio satırı kendi tutarı, para birimiyle
        $rsRows = ProfileStatistics::withRoomRevenue($rows->where('source', 'rs')->values())->keyBy('id');
        // "Fidelio kaydı" bağlantısı yalnız ham kaydı duran satırda (ör. asıl misafir anonimleştirilince ek misafirin satırı kalır, ham kayıt silinir)
        $legacyIds = $rows->where('source', 'fidelio')->pluck('legacy_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $raw = $legacyIds ? array_fill_keys(DB::table(LegacyRawRecords::TABLE)->where('property_id', $profile->property_id)->where('legacy_system', FidelioImporter::SYSTEM)
            ->where('entity', 'reservations')->whereIn('legacy_id', $legacyIds)->pluck('legacy_id')->map(fn ($v) => (string) $v)->all(), true) : [];
        // "Folyo hareketleri" bağlantısı: folyo arşivinde (docs/06 §6.11) hareketi ya da gece geliri olan satırda
        $numeric = array_values(array_filter($legacyIds, 'ctype_digit'));
        $folio = $numeric ? array_fill_keys(array_map('strval', array_merge(
            DB::table(LegacyFolio::POSTINGS)->where('property_id', $profile->property_id)->whereIn('posting_res_id', $numeric)->distinct()->pluck('posting_res_id')->all(),
            DB::table(LegacyFolio::REVENUE)->where('property_id', $profile->property_id)->whereIn('reservation_id', $numeric)->distinct()->pluck('reservation_id')->all())), true) : [];
        $extras = self::extras($rsRows->keys()->map(fn ($v) => (int) $v)->all());
        $rows = $rows->map(function ($r) use ($rsRows, $raw, $folio, $extras) {
            if ($r->source === 'rs') {
                $row = $rsRows[$r->id];
                $row->extras = $extras[(int) $r->id] ?? null;

                return $row;
            }
            $r->has_raw = isset($raw[(string) $r->legacy_id]);
            $r->has_folio = isset($folio[(string) $r->legacy_id]);
            $r->room_revenue = (float) $r->amount;
            $r->revenue_posted = $r->status === 'checked_out';

            return $r;
        });

        return new LengthAwarePaginator($rows, $total, $perPage, $page, ['pageName' => self::PAGE]);
    }

    /**
     * RS PMS konaklamasının trace / misafir isteği (pms_traces), özel isteği (pms_reservation_special_requests) ve notları (rezervasyon
     * notları, açıklama, iç not): misafir yeniden geldiğinde geçmiş istekler görülsün ("3 yıl önce sert yastık istedi"). Fidelio'nun trace /
     * tercih görünümleri henüz bilinmiyor: Fidelio satırında yok.
     *
     * @param  list<int>  $ids
     * @return array<int, array{traces: list<string>, requests: list<string>, notes: list<string>}>
     */
    public static function extras(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        $add = function (int $id, string $kind, ?string $text) use (&$out) {
            $text = trim((string) $text);
            if ($text !== '') {
                $out[$id] ??= ['traces' => [], 'requests' => [], 'notes' => []];
                $out[$id][$kind][] = $text;
            }
        };
        foreach (DB::table('pms_traces')->where('traceable_type', Reservation::class)->whereIn('traceable_id', $ids)->orderBy('trace_date')->orderBy('id')
            ->get(['traceable_id', 'trace_date', 'message']) as $t) {
            $add((int) $t->traceable_id, 'traces', Carbon::parse($t->trace_date)->format('d.m.Y').' '.$t->message);
        }
        foreach (DB::table('pms_reservation_special_requests as x')->join('pms_special_requests as q', 'q.id', '=', 'x.special_request_id')->whereIn('x.reservation_id', $ids)
            ->orderBy('x.id')->get(['x.reservation_id', 'q.code', 'q.name', 'x.note']) as $q) {
            $add((int) $q->reservation_id, 'requests', $q->name.($q->note ? ' ('.$q->note.')' : ''));
        }
        foreach (DB::table('pms_reservations')->whereIn('id', $ids)->get(['id', 'guest_comments', 'internal_notes']) as $r) {
            $add((int) $r->id, 'notes', $r->guest_comments);
            $add((int) $r->id, 'notes', $r->internal_notes);
        }
        foreach (DB::table('pms_notes')->where('notable_type', Reservation::class)->whereIn('notable_id', $ids)->orderBy('id')->get(['notable_id', 'note']) as $n) {
            $add((int) $n->notable_id, 'notes', $n->note);
        }

        return $out;
    }

    /** Profilin Fidelio geçmiş satırları (RS PMS'te aynı rezervasyon olanlar hariç); grup / kaynak profilinde kaynakta bilgi yok: null */
    public static function legacy(Profile $profile): ?Builder
    {
        $q = DB::table(LegacyStays::TABLE.' as s')->leftJoin('pms_profiles as g', 'g.id', '=', 's.profile_id')->where('s.property_id', $profile->property_id)
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pms_reservations as x')->whereColumn('x.property_id', 's.property_id')
                ->whereColumn('x.legacy_system', 's.legacy_system')->whereColumn('x.legacy_id', 's.legacy_id'));
        if ($profile->type === 'individual') {
            $legacyIds = LegacyStays::legacyIdsOf($profile->id);

            $ids = LegacyStays::mergedIds($profile->id);
            $mine = fn ($w, string $a) => $w->whereIn($a.'.profile_id', $ids)
                ->when($legacyIds, fn ($o) => $o->orWhere(fn ($n) => $n->whereNull($a.'.profile_id')->where($a.'.legacy_system', FidelioImporter::SYSTEM)->whereIn($a.'.profile_legacy_id', $legacyIds)));

            // Fidelio'da birleşmiş profil (merged_into_id) satırı taşınmaz: ona birleştirilmiş profillerinkiler de. Asıl misafir ile ek misafiri
            // birleşmişse aynı konaklamanın ek misafir satırı gösterilmez (satır silinmez; misafir satırı görünür). `replaced` (Fidelio'da misafiri
            // değişmiş) satır görünmez.
            return $q->whereIn('s.role', ['guest', 'accompanying'])->where(fn ($w) => $mine($w, 's'))
                ->where(fn ($w) => $w->where('s.role', 'guest')->orWhereNotExists(fn ($e) => $e->selectRaw('1')->from(LegacyStays::TABLE.' as s2')
                    ->whereColumn('s2.property_id', 's.property_id')->whereColumn('s2.legacy_system', 's.legacy_system')->whereColumn('s2.legacy_id', 's.legacy_id')
                    ->where('s2.role', 'guest')->where(fn ($w2) => $mine($w2, 's2'))));
        }
        $column = ['company' => 'company_legacy_id', 'travel_agent' => 'agent_legacy_id'][$profile->type] ?? null;
        // RS PMS'te açılmış (Fidelio numarası olmayan) profile birleştirilmiş Fidelio şirketi / acentası: onların numaraları
        $legacyIds = $column !== null ? LegacyStays::legacyIdsOf($profile->id) : [];
        if (! $legacyIds) {
            return null;
        }

        return $q->where('s.role', 'guest')->where('s.legacy_system', FidelioImporter::SYSTEM)->whereIn('s.'.$column, $legacyIds);
    }

    /** "Fidelio kaydı" ekranı: satır bu profilin listesinde mi */
    public static function owns(Profile $profile, string $legacyId): bool
    {
        return (bool) self::legacy($profile)?->where('s.legacy_id', $legacyId)->exists();
    }
}
