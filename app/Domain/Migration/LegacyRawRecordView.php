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
 * - Rezervasyonda gece promosyonları (gece başına ham kayıt, rezervasyon ham kaydının DETAIL_ID'leri) tek bölümdür; RS PMS'te gecesi olan
 *   satırın durumu yazılır (sayılıyor / RS PMS satırı sayılıyor, bilgi / Fidelio'da artık yok). Sanal numaralar ana RESERVATION_ID'de.
 * - Kimliksiz satır ("bos:" anahtarı) Veri farkı'ndan tek bölüm olarak açılır (orphans / orphan).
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
        'reservations' => ['reservations', 'guests', 'promotions', 'virtual_numbers'],
    ];

    /** Kimliği / günü boş satır ("bos:" + özet anahtarı, FidelioProisvExtras::orphan): Veri farkı'ndan açılır. */
    public const ORPHAN_ENTITIES = ['promotions' => 'PRO_ISV_PROMOTIONS', 'virtual_numbers' => 'PRO_ISV_VIRTUALNUMBERS',
        'room_beds' => 'PRO_ISV_DAILY_ROOMBED_RMTYP', 'ooo_beds' => 'PRO_ISV_OOOROOMBEDS_ROOMTYPE'];

    public const ORPHAN_KEY = '/^bos:[0-9a-f]{16}$/';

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
        return array_values(array_filter(array_map(fn ($entity) => $entity === 'promotions' ? self::promotions($propertyId, $legacyId)
            : self::build($propertyId, $entity, $legacyId), self::ENTITIES[$kind]))) ?: null;
    }

    /** Kimliksiz satırlar (Veri farkı → aç): en yeni okunan önce. @return list<object{id, entity, legacy_id, read_at}> */
    public static function orphans(int $propertyId, int $limit = 200): array
    {
        return DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', self::SYSTEM)
            ->whereIn('entity', array_keys(self::ORPHAN_ENTITIES))->where('legacy_id', 'like', 'bos:%')
            ->orderByDesc('read_at')->orderByDesc('id')->limit($limit)->get(['id', 'entity', 'legacy_id', 'read_at'])->all();
    }

    /** @return list<array<string, mixed>>|null kimliksiz satırın tek bölümü */
    public static function orphan(int $propertyId, string $entity, string $key): ?array
    {
        if (! isset(self::ORPHAN_ENTITIES[$entity]) || ! preg_match(self::ORPHAN_KEY, $key)) {
            return null;
        }
        $section = self::build($propertyId, $entity, $key);

        return $section ? [$section] : null;
    }

    /**
     * Gece promosyonları (PRO_ISV_PROMOTIONS ham kaydı gece başına, RESDETAIL_ID = rezervasyon ham kaydının DETAIL_ID'si) tek bölümde,
     * gece sırasıyla. RS PMS'te gecesi olan satırın durumu (paralel dönem kararı, ProisvViews::$ownPromotionFirst):
     * counted (Fidelio satırı sayılıyor), info (gecede RS PMS'in kendi satırı sayılıyor, Fidelio satırı bilgi), removed (Fidelio'da artık yok).
     *
     * @return array<string, mixed>|null
     */
    public static function promotions(int $propertyId, string $legacyId): ?array
    {
        $reservation = LegacyRawRecords::get($propertyId, 'reservations', $legacyId, self::SYSTEM);
        $nights = [];
        foreach ($reservation ? LegacyStays::expand($reservation) : [] as $row) {
            if (($n = trim((string) ($row['DETAIL_ID'] ?? ''))) !== '') {
                $nights[$n] = true;
            }
        }
        $nights = array_map('strval', array_keys($nights));
        if (! $nights) {
            return null;
        }
        $raws = DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', self::SYSTEM)->where('entity', 'promotions')
            ->whereIn('legacy_id', $nights)->get(['legacy_id', 'data', 'read_at'])->keyBy(fn ($r) => (string) $r->legacy_id);
        if ($raws->isEmpty()) {
            return null;
        }
        $state = self::promotionStates($propertyId, $raws->keys()->all());
        $rows = $states = [];
        foreach ($nights as $night) {
            if (! isset($raws[$night])) {
                continue;
            }
            foreach (LegacyStays::expand((array) json_decode((string) $raws[$night]->data, true)) as $row) {
                $rows[] = array_map('strval', $row);
                $states[] = $state[$night] ?? null;
            }
        }
        $section = self::assemble($propertyId, 'promotions', 'PRO_ISV_PROMOTIONS', (string) $raws->max('read_at'), [], $rows, $raws->keys()->all());

        return $section + ['states' => array_filter($states) ? $states : null];
    }

    /** @param list<string> $nights @return array<string, string> gece legacy_id → counted / info / removed */
    private static function promotionStates(int $propertyId, array $nights): array
    {
        // Fidelio kaydının bütün geceleri gösterilir; iptal gecenin satırı da Fidelio'dan geldiği durumuyla (toplam değil)
        $lines = DB::table('pms_reservation_night_promotions as np')->join('pms_reservation_nights as n', 'n.id', '=', 'np.reservation_night_id')   // nights:all
            ->where('n.property_id', $propertyId)->whereIn('n.legacy_id', $nights)->get(['n.legacy_id', 'np.legacy_system', 'np.removed_at'])
            ->groupBy(fn ($l) => (string) $l->legacy_id);
        $out = [];
        foreach ($lines as $night => $list) {
            $fidelio = $list->whereNotNull('legacy_system');
            if ($fidelio->isEmpty()) {
                continue;
            }
            $out[$night] = $list->contains(fn ($l) => $l->legacy_system === null && $l->removed_at === null) ? 'info'
                : ($fidelio->contains(fn ($l) => $l->removed_at === null) ? 'counted' : 'removed');
        }

        return $out;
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
        $rows = array_values(array_map(fn ($r) => array_map('strval', (array) $r), (array) ($raw['rows'] ?? [])));

        return self::assemble($propertyId, $entity, (string) $raw['view'], (string) $raw['read_at'], (array) $raw['common'], $rows, [$legacyId]);
    }

    /**
     * Bölüm: ortak kolonlar, satır satır değişenler, RS PMS karşılığı ve "kullanılmıyor" (kayıtların veri farkı "unmapped" ya da belgede "Kullanılmaz").
     *
     * @param  array<string, mixed>  $commonRaw
     * @param  list<array<string, string>>  $rows
     * @param  list<string>  $legacyIds  veri farkı kayıtları
     * @return array<string, mixed>
     */
    private static function assemble(int $propertyId, string $entity, string $view, string $readAt, array $commonRaw, array $rows, array $legacyIds): array
    {
        $unmapped = [];
        foreach (DB::table('pms_legacy_extras')->where('property_id', $propertyId)->where('entity', $entity)->whereIn('legacy_id', $legacyIds)->pluck('issues') as $json) {
            foreach ((array) json_decode((string) $json, true) as $key) {
                [$column, $kind] = array_pad(explode('|', (string) $key, 2), 2, '');
                if ($kind === 'unmapped') {
                    $unmapped[$column] = true;
                }
            }
        }
        $unused = fn (string $column) => isset($unmapped[$column]) || FidelioColumns::unused($view, $column);
        $common = [];
        foreach ($commonRaw as $column => $value) {
            $common[] = ['column' => (string) $column, 'value' => (string) $value, 'target' => FidelioColumns::label(FidelioColumns::target($view, (string) $column)), 'unused' => $unused((string) $column)];
        }
        $varying = [];
        foreach ($rows as $r) {
            foreach (array_keys($r) as $column) {
                $varying[$column] ??= ['column' => (string) $column, 'target' => FidelioColumns::label(FidelioColumns::target($view, (string) $column)), 'unused' => $unused((string) $column)];
            }
        }

        return ['entity' => $entity, 'view' => $view, 'read_at' => $readAt, 'common' => $common, 'varying' => array_values($varying), 'rows' => $rows,
            'unused' => count(array_filter($common, fn ($c) => $c['unused'])) + count(array_filter($varying, fn ($c) => $c['unused']))];
    }
}
