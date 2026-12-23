<?php

namespace App\Domain\Migration;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * "Fidelio kaydı" ekranı (profil / rezervasyon kartı, salt okunur): ham kayıttaki (LegacyRawRecords) her kolon, değeri, RS PMS'teki
 * karşılığı (FidelioColumns, docs/fidelio/kolon-kolon.md) ve "kullanılmıyor" işareti.
 *
 * - Kaydın bütün view'ları ayrı bölümdür (ENTITIES); ham kaydı olmayan view'ın bölümü çıkmaz.
 * - Kullanılmıyor: aktarımın o kayıtta okumadığı dolu kolon (veri farkı kaydı pms_legacy_extras, tür "unmapped") ya da belgede karşılığı
 *   "Kullanılmaz" olan kolon. Türetilen kolon (açıklama, ad türevi) kullanılıyor sayılır.
 * - Kart numaraları ham kayıtta zaten maskelidir (LegacyRawRecords::compose); burada açılmaz.
 * - KVKK: anonimleştirilmiş profilde ve misafiri anonim olan rezervasyonda gösterilmez (ham kayıt da silinmiştir).
 */
final class LegacyRawRecordView
{
    public const SYSTEM = 'fidelio';

    /** Aynı Fidelio kimliğiyle (PROFILE_ID / RESERVATION_ID) saklanan view'lar, ekrandaki sırayla: kaydın kendisi, sonra bağlı view'lar. */
    private const ENTITIES = [
        'profiles' => ['profiles', 'identities', 'links', 'cards'],
        'reservations' => ['reservations', 'guests'],
    ];

    /** @return list<array<string, mixed>>|null bölümler (build); hiç ham kayıt yoksa null */
    public static function forProfile(Profile $profile): ?array
    {
        if ($profile->legacy_system !== self::SYSTEM || $profile->legacy_id === null || $profile->anonymized_at !== null) {
            return null;
        }

        return self::sections((int) $profile->property_id, 'profiles', (string) $profile->legacy_id);
    }

    /** @return list<array<string, mixed>>|null */
    public static function forReservation(Reservation $reservation): ?array
    {
        if ($reservation->legacy_system !== self::SYSTEM || $reservation->legacy_id === null) {
            return null;
        }
        if ($reservation->profile_id && DB::table('pms_profiles')->where('id', $reservation->profile_id)->whereNotNull('anonymized_at')->exists()) {
            return null;
        }

        return self::sections((int) $reservation->property_id, 'reservations', self::baseId($reservation));
    }

    /** Çok odalı Fidelio rezervasyonu RS PMS'te oda başına kayıttır (123, 123-2, …); ham kayıt ve folyo arşivi ana RESERVATION_ID'de */
    public static function baseId(Reservation $reservation): string
    {
        return (string) preg_replace('/-\d+$/', '', (string) $reservation->legacy_id);
    }

    /** @return list<array<string, mixed>>|null */
    public static function sections(int $propertyId, string $kind, string $legacyId): ?array
    {
        return array_values(array_filter(array_map(fn ($entity) => self::build($propertyId, $entity, $legacyId), self::ENTITIES[$kind]))) ?: null;
    }

    /**
     * @return array{entity: string, view: string, read_at: string, common: list<array{column: string, value: string, target: ?string, unused: bool}>,
     *               varying: list<array{column: string, target: ?string, unused: bool}>, rows: list<array<string, string>>, unused: int}|null
     */
    public static function build(int $propertyId, string $entity, string $legacyId): ?array
    {
        $raw = LegacyRawRecords::get($propertyId, $entity, $legacyId, self::SYSTEM);
        if ($raw === null) {
            return null;
        }
        $view = (string) $raw['view'];
        $issues = (array) json_decode((string) DB::table('pms_legacy_extras')->where('property_id', $propertyId)->where('entity', $entity)
            ->where('legacy_id', $legacyId)->value('issues'), true);
        $unmapped = [];
        foreach ($issues as $key) {
            [$column, $kind] = array_pad(explode('|', (string) $key, 2), 2, '');
            if ($kind === 'unmapped') {
                $unmapped[$column] = true;
            }
        }
        $unused = fn (string $column) => isset($unmapped[$column]) || FidelioColumns::unused($view, $column);
        $common = [];
        foreach ((array) $raw['common'] as $column => $value) {
            $common[] = ['column' => (string) $column, 'value' => (string) $value, 'target' => FidelioColumns::label(FidelioColumns::target($view, (string) $column)), 'unused' => $unused((string) $column)];
        }
        $rows = array_values(array_map(fn ($r) => array_map('strval', (array) $r), (array) ($raw['rows'] ?? [])));
        $varying = [];
        foreach ($rows as $r) {
            foreach (array_keys($r) as $column) {
                $varying[$column] ??= ['column' => (string) $column, 'target' => FidelioColumns::label(FidelioColumns::target($view, (string) $column)), 'unused' => $unused((string) $column)];
            }
        }

        return ['entity' => $entity, 'view' => $view, 'read_at' => (string) $raw['read_at'], 'common' => $common, 'varying' => array_values($varying), 'rows' => $rows,
            'unused' => count(array_filter($common, fn ($c) => $c['unused'])) + count(array_filter($varying, fn ($c) => $c['unused']))];
    }
}
