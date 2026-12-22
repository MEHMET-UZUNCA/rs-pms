<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio geçmiş konaklamaları (pms_legacy_stays, salt okunur): çıkış yapmış (CALCULATEDSTATUS 5 / 6 / 9), no-show (13), iptal (12).
 *
 * - Kaynak: aktarımın RS PMS'e almadığı rezervasyonların ham kaydı (FidelioImporter::storeRawOnly → LegacyRawRecords). Aktarım her partide
 *   yazar; var olan ham kayıtlardan yeniden kurmak için Fidelio'ya gidilmez (rebuild, pms:legacy-stays).
 * - RS PMS rezervasyonu olmaz: pms_reservations / geceler / folyo yazılmaz; doluluk, müsaitlik, istatistik, kasa, gece kapanışı ve Simphony
 *   ad araması bu tabloyu okumaz. Profil istatistik toplamları zaten Fidelio istatistiğinden (pms_profile_stats) gelir: buradan toplanmaz.
 * - Aynı Fidelio rezervasyonu RS PMS'te de varsa (ör. eşitleme çıkışı) RS PMS kaydı kazanır: yazılmaz, listede gösterilmez.
 * - Tutar: gece tutarları toplamı (elle tutar önce), rezervasyonun para biriminde (yerel değilse dövizli kolonlar; FidelioImporter ile aynı).
 * - Anonim profilin geçmişi yazılmaz; anonimleştirmede silinir (ProfileAnonymizer). Birleştirmede kalan profile taşınır (ProfileMergeService).
 */
final class LegacyStays
{
    public const TABLE = 'pms_legacy_stays';

    /** Fidelio etkin durumu (FidelioImporter::statusCalc, aktarımla aynı kural) → geçmiş durumu */
    public const STATUSES = [5 => 'checked_out', 6 => 'checked_out', 9 => 'checked_out', 13 => 'no_show', 12 => 'cancelled'];

    /**
     * Gece satırlarından geçmiş satırı (profil başına; misafir rolü). Durum geçmiş değilse ya da tarih yoksa null.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    public static function values(int $propertyId, string $legacyId, array $rows, string $baseCurrency, string $system = FidelioImporter::SYSTEM): ?array
    {
        if (! $rows) {
            return null;
        }
        $s = function (array $row, string $column): ?string {
            $v = isset($row[$column]) ? trim((string) $row[$column]) : '';

            return $v === '' || Str::upper($v) === 'NULL' ? null : $v;
        };
        $head = $rows[0];
        $calc = FidelioImporter::statusCalc($s($head, 'CALCULATEDSTATUS'), $s($head, 'CALCULATEDSTATUSTEXT'), $s($head, 'RESERVATIONSTATUS'));
        $status = self::STATUSES[$calc] ?? null;
        $arrival = FidelioImporter::date($s($head, 'ARRIVALDATE'));
        $departure = FidelioImporter::date($s($head, 'DEPARTUREDATE'));
        $profile = $s($head, 'PROFILE_ID');
        if ($status === null || $arrival === null || $departure === null || $profile === null) {
            return null;
        }
        $dayUse = FidelioImporter::dayUse($calc, $arrival, $departure);
        $raw = $s($head, 'CURRENCY');
        $currency = $raw === null ? $baseCurrency : ((new FidelioCurrency)->code($raw) ?? Str::upper($raw));
        $foreign = $currency !== $baseCurrency;
        $nights = [];
        foreach ($rows as $r) {
            $date = FidelioImporter::date($s($r, 'DETAIL_DATE')) ?? $arrival;
            if (! $dayUse && ($date < $arrival || $date >= $departure)) {
                continue;
            }
            $amount = FidelioImporter::number($s($r, $foreign ? 'FOREIGNRATEMANUAL' : 'RATEMANUAL'))
                ?? FidelioImporter::number($s($r, $foreign ? 'FOREIGNRATECODEAMOUNT' : 'RATECODEAMOUNT')) ?? 0.0;
            $nights[$date] = ['amount' => $amount, 'room' => $s($r, 'ROOMNUMBER')];
        }
        ksort($nights);
        $rooms = array_values(array_filter(array_column($nights, 'room')));
        $count = max(1, (int) $s($head, 'NOOFROOMS'));   // çok odalı: tutar bütün odaların (gece tutarı oda başınadır)
        $cut = fn (?string $v, int $n) => $v === null ? null : mb_substr($v, 0, $n);

        return [
            'property_id' => $propertyId, 'legacy_system' => $system, 'legacy_id' => $legacyId,
            'confirmation_number' => $legacyId, 'external_reference' => $cut($s($head, 'CRSRESNR'), 50),
            'profile_legacy_id' => $profile, 'role' => 'guest',
            'arrival_date' => $arrival, 'departure_date' => $departure,
            'nights' => $dayUse ? 0 : count($nights), 'is_day_use' => $dayUse,
            'room_number' => $cut($rooms ? end($rooms) : $s($head, 'ROOMNUMBER'), 20),
            'room_type_code' => $cut($s($head, 'ROOMTYPE'), 20), 'rate_code' => $cut($s($head, 'RATECODE'), 50),
            'adults' => (int) $s($head, 'NOOFADULTS'), 'children' => (int) $s($head, 'CHILDREN'),
            'rooms' => $count, 'amount' => round(array_sum(array_column($nights, 'amount')) * $count, 2), 'currency_code' => $cut($currency, 10),
            'agent_legacy_id' => $cut($s($head, 'AGENTNAME_ID'), 50), 'agent_name' => $cut($s($head, 'AGENTNAME') ?? $s($head, 'DISPAGENTNAME'), 150),
            'company_legacy_id' => $cut($s($head, 'COMPANYNAME_ID'), 50), 'company_name' => $cut($s($head, 'COMPANYNAME') ?? $s($head, 'DISPCOMPANYNAME'), 150),
            'status' => $status,
        ];
    }

    /**
     * Satırı yazar (aynı rezervasyon + profil varsa günceller). Misafir satırında rezervasyonun misafiri Fidelio'da değiştiyse eski misafirin
     * satırı silinir (rezervasyon başına tek misafir satırı).
     */
    public static function store(array $values, ?int $profileId): void
    {
        $key = array_intersect_key($values, array_flip(['property_id', 'legacy_system', 'legacy_id', 'profile_legacy_id']));
        if (($values['role'] ?? 'guest') === 'guest') {
            DB::table(self::TABLE)->where('property_id', $key['property_id'])->where('legacy_system', $key['legacy_system'])->where('legacy_id', $key['legacy_id'])
                ->where('role', 'guest')->where('profile_legacy_id', '<>', $key['profile_legacy_id'])->delete();
        }
        $values = ['profile_id' => $profileId, 'updated_at' => now()] + $values;
        $id = DB::table(self::TABLE)->where($key)->value('id');
        $id ? DB::table(self::TABLE)->where('id', $id)->update($values) : DB::table(self::TABLE)->insert($values + ['created_at' => now()]);
    }

    /**
     * Ek misafir (PRO_ISV_MULTIGUEST_LIST): RS PMS'te rezervasyonu olmayan geçmiş konaklamanın misafir satırından ek misafir satırı.
     * Misafir satırı yoksa (geçmiş değil ya da henüz okunmadı) false.
     */
    public static function accompany(int $propertyId, string $legacyId, string $profileLegacy, ?int $profileId, string $system = FidelioImporter::SYSTEM): bool
    {
        $guest = DB::table(self::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('legacy_id', $legacyId)
            ->where('role', 'guest')->first();
        if (! $guest || $guest->profile_legacy_id === $profileLegacy) {
            return false;
        }
        $values = array_diff_key((array) $guest, array_flip(['id', 'created_at', 'updated_at', 'profile_id']));
        self::store(['profile_legacy_id' => $profileLegacy, 'role' => 'accompanying'] + $values, $profileId);

        return true;
    }

    /**
     * Ham kayıtlardan yeniden kurar (Fidelio'ya gidilmez): RS PMS'te rezervasyonu olmayan bütün rezervasyon ham kayıtları. Anonim profilin
     * ve RS PMS'te rezervasyonu olan kaydın satırı yazılmaz (varsa silinir).
     *
     * @return array{written: int, skipped: int, removed: int}
     */
    public static function rebuild(int $propertyId, string $system = FidelioImporter::SYSTEM): array
    {
        $out = ['written' => 0, 'skipped' => 0, 'removed' => 0];
        $base = (string) DB::table('pms_properties')->where('id', $propertyId)->value('base_currency');
        DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('entity', 'reservations')
            ->orderBy('id')->chunkById(500, function ($chunk) use ($propertyId, $system, $base, &$out) {
                $ids = $chunk->pluck('legacy_id')->map(fn ($v) => (string) $v)->all();
                $known = array_fill_keys(DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $system)
                    ->whereIn('legacy_id', $ids)->pluck('legacy_id')->map(fn ($v) => (string) $v)->all(), true);
                foreach ($chunk as $rec) {
                    $legacy = (string) $rec->legacy_id;
                    $values = isset($known[$legacy]) ? null : self::values($propertyId, $legacy, self::expand((array) json_decode((string) $rec->data, true)), $base, $system);
                    $profileId = $values ? self::profileOf($propertyId, (string) $values['profile_legacy_id'], $system) : null;
                    // Anonimlik işlem içinde, profil kilitlenip ham kayıt yeniden bakılarak denetlenir: araya giren anonimleştirme satırı geri yazdırmaz
                    $written = DB::transaction(function () use ($values, $profileId, $propertyId, $system, $legacy) {
                        $anonymous = $profileId && DB::table('pms_profiles')->where('id', $profileId)->sharedLock()->value('anonymized_at') !== null;
                        $raw = DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)
                            ->where('entity', 'reservations')->where('legacy_id', $legacy)->sharedLock()->exists();
                        if ($values === null || $anonymous || ! $raw) {
                            // RS PMS'te var ya da geçmiş değil: bütün satırlar; anonim misafir / ham kayıt yok: yalnız misafir satırı (ek misafirinki kalır)
                            return -DB::table(self::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('legacy_id', $legacy)
                                ->when($values !== null, fn ($q) => $q->where('role', 'guest'))->delete();
                        }
                        self::store($values, $profileId);

                        return true;
                    });
                    if ($written === true) {
                        $out['written']++;
                    } else {
                        $out['removed'] -= (int) $written;
                        $out['skipped']++;
                    }
                }
            });

        return $out;
    }

    /** Ham kayıt ({common, rows}) → gece satırları. @return list<array<string, string>> */
    public static function expand(array $raw): array
    {
        $common = (array) ($raw['common'] ?? []);

        return array_map(fn ($r) => $common + (array) $r, (array) ($raw['rows'] ?? [[]]));
    }

    /** Fidelio profil no → RS PMS'teki güncel profil (birleştirme izlenir). */
    public static function profileOf(int $propertyId, string $legacy, string $system = FidelioImporter::SYSTEM): ?int
    {
        $id = DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_system', $system)->where('legacy_id', $legacy)->value('id');
        for ($i = 0; $id !== null && $i < 10; $i++) {
            $next = DB::table('pms_profiles')->where('id', $id)->value('merged_into_id');
            if ($next === null) {
                break;
            }
            $id = (int) $next;
        }

        return $id !== null ? (int) $id : null;
    }

    /**
     * Profilin Fidelio numaraları: kendisi ve ona birleştirilmiş profiller (zincir). Profil eşleşmesi yazılmamış (henüz aktarılmamış profil)
     * satırlar bu numaralarla bulunur.
     *
     * @return list<string>
     */
    public static function legacyIdsOf(int $profileId): array
    {
        return DB::table('pms_profiles')->whereIn('id', self::mergedIds($profileId))->whereNotNull('legacy_id')->pluck('legacy_id')
            ->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    /**
     * Profil ve ona birleştirilmiş profiller (zincir). RS PMS birleştirmesi satırları taşır; Fidelio'daki birleştirme (MERGEDTO_PROFILE_ID,
     * aktarımda merged_into_id) taşımaz: satır düşen profilde kalır, bu kimliklerle bulunur.
     *
     * @return list<int>
     */
    public static function mergedIds(int $profileId): array
    {
        $ids = [$profileId];
        $frontier = [$profileId];
        for ($i = 0; $frontier && $i < 10; $i++) {
            $frontier = DB::table('pms_profiles')->whereIn('merged_into_id', $frontier)->pluck('id')->map(fn ($v) => (int) $v)->diff($ids)->values()->all();
            array_push($ids, ...$frontier);
        }

        return $ids;
    }

    /**
     * Anonimleştirme: verilen profillerin (anonimleştirme zinciri, ProfileMergeService::chainIds — yalnız bireysel) geçmiş satırları, profil
     * eşleşmesi yazılmamış olanlar Fidelio numaralarıyla.
     *
     * @param  list<int>  $profileIds
     */
    public static function forgetProfile(int $propertyId, array $profileIds): int
    {
        $legacyIds = DB::table('pms_profiles')->whereIn('id', $profileIds)->whereNotNull('legacy_id')->pluck('legacy_id')->map(fn ($v) => (string) $v)->all();

        return DB::table(self::TABLE)->where('property_id', $propertyId)
            ->where(fn ($q) => $q->whereIn('profile_id', $profileIds)->when($legacyIds, fn ($w) => $w->orWhereIn('profile_legacy_id', $legacyIds)))->delete();
    }

    /**
     * Birleştirmeden sonra: aynı konaklamanın profilde iki satırı kaldıysa (asıl misafir + ek misafir birleşti) misafir satırı kalır.
     */
    public static function dedupe(int $profileId): int
    {
        $n = 0;
        $dupes = DB::table(self::TABLE)->where('profile_id', $profileId)->groupBy('property_id', 'legacy_system', 'legacy_id')->havingRaw('COUNT(*) > 1')
            ->get(['property_id', 'legacy_system', 'legacy_id']);
        foreach ($dupes as $d) {
            $rows = DB::table(self::TABLE)->where('profile_id', $profileId)->where('property_id', $d->property_id)->where('legacy_system', $d->legacy_system)
                ->where('legacy_id', $d->legacy_id)->orderByRaw("CASE WHEN role = 'guest' THEN 0 ELSE 1 END")->orderBy('id')->pluck('id')->all();
            $n += DB::table(self::TABLE)->whereIn('id', array_slice($rows, 1))->delete();
        }

        return $n;
    }
}
