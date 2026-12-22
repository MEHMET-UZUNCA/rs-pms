<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Eski PMS ham kaydı: kaydın Fidelio'dan okunan bütün satırı düz JSON olarak (pms_legacy_raw_records), varlıktan bağımsız.
 *
 * - Biçim: {"view": "...", "common": {kolon: değer}, "rows": [{kolon: değer}, …]}. Tek satırlı kayıtta (profil) bütün kolonlar
 *   `common`'dadır, `rows` yoktur. Çok satırlı kayıtta (rezervasyon geceleri) her satırda aynı olan kolonlar bir kez `common`'da,
 *   satırdan satıra değişenler satır sırasıyla `rows`'ta durur. Boş değer (boş, yalnız boşluk, "NULL") yazılmaz.
 * - Kart numarasına benzeyen değer (13–19 hane, Luhn) maskelenir (üyelik kartı view'ı hariç).
 * - Her okumada güncellenir; kayıt RS PMS'teki değişiklik yüzünden yazılmasa da (ekran "Fidelio'da ne var" gösterir).
 *   Veri farkı sayaçlarından (LegacyGapRecorder, pms_legacy_extras) ayrıdır: ham kaydın yazılması sayaçları etkilemez.
 * - Profile bağlı view'lar (PROFILE_CHILDREN) profil kimliğiyle ayrı kayıttır. Anonimleştirilen profilin, bu kayıtlarının ve rezervasyonlarının ham kaydı silinir (ProfileAnonymizer); anonim profil yeniden okunmaz.
 */
class LegacyRawRecords
{
    public const TABLE = 'pms_legacy_raw_records';

    /** Profil kimliğiyle (PROFILE_ID) saklanan, profile bağlı view'lar: kimlik bildirimi, bağlar, kartlar (anonimleştirmede profille silinir) */
    public const PROFILE_CHILDREN = ['identities', 'links', 'cards'];

    /** @param list<array<string, mixed>> $rows kaydın satırları (rezervasyonda gece satırları) */
    public static function store(int $propertyId, string $entity, string $view, string $legacyId, array $rows, string $system = 'fidelio'): void
    {
        if (! $rows) {
            return;
        }
        $data = json_encode(self::compose($view, $rows), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $key = ['property_id' => $propertyId, 'legacy_system' => $system, 'entity' => $entity, 'legacy_id' => $legacyId];
        // Rezervasyonun misafir profili: anonimleştirmede RS PMS'te rezervasyonu olmayan (geçmiş) ham kayıtlar da bulunur
        $profile = $entity === 'reservations' ? trim((string) ($rows[0]['PROFILE_ID'] ?? '')) : '';
        $values = ['data' => $data, 'read_at' => now(), 'profile_legacy_id' => $profile !== '' ? $profile : null];
        $id = DB::table(self::TABLE)->where($key)->value('id');
        $id
            ? DB::table(self::TABLE)->where('id', $id)->update($values)
            : DB::table(self::TABLE)->insert($key + $values);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{view: string, common: array<string, string>, rows?: list<array<string, string>>}
     */
    public static function compose(string $view, array $rows): array
    {
        $clean = array_map(function (array $row) use ($view) {
            $out = [];
            foreach ($row as $column => $value) {
                $v = trim((string) $value);
                if ($v !== '' && Str::upper($v) !== 'NULL') {
                    $out[(string) $column] = $view === 'PRO_ISV_MEMBERCARDINFO' ? $v : LegacyGapRecorder::maskCards($v);
                }
            }

            return $out;
        }, array_values($rows));
        $common = $clean[0];
        foreach (array_slice($clean, 1) as $row) {
            $common = array_intersect_assoc($common, $row);
        }
        $out = ['view' => $view, 'common' => $common];
        if (count($clean) > 1) {
            $out['rows'] = array_map(fn ($row) => array_diff_key($row, $common), $clean);
        }

        return $out;
    }

    /** @return array{view: string, common: array<string, string>, rows?: list<array<string, string>>, read_at: string}|null */
    public static function get(int $propertyId, string $entity, string $legacyId, string $system = 'fidelio'): ?array
    {
        $row = DB::table(self::TABLE)->where(['property_id' => $propertyId, 'legacy_system' => $system, 'entity' => $entity, 'legacy_id' => $legacyId])->first();

        return $row ? (array) json_decode((string) $row->data, true) + ['read_at' => (string) $row->read_at] : null;
    }

    /** Ham kayıtlardaki bütün değerler (anonimleştirmede rapor örneklerinden çıkarmak için). @return list<string> */
    public static function values(int $propertyId, string $entity, array $legacyIds, string $system = 'fidelio'): array
    {
        $values = [];
        foreach (array_chunk($legacyIds, 500) as $ids) {
            foreach (DB::table(self::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('entity', $entity)->whereIn('legacy_id', $ids)->pluck('data') as $data) {
                $raw = (array) json_decode((string) $data, true);
                foreach (array_merge([(array) ($raw['common'] ?? [])], (array) ($raw['rows'] ?? [])) as $row) {
                    foreach ((array) $row as $v) {
                        $values[] = (string) $v;
                    }
                }
            }
        }

        return $values;
    }

    /**
     * Profilin misafiri olduğu rezervasyonların ham kayıtları (RS PMS'te rezervasyonu olmayan geçmiş kayıtlar dahil).
     *
     * @param  list<string>  $profileLegacyIds
     * @return list<string> rezervasyon legacy_id
     */
    public static function reservationsOf(int $propertyId, array $profileLegacyIds, string $system = 'fidelio'): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_filter($profileLegacyIds, fn ($v) => $v !== '')), 500) as $ids) {
            array_push($out, ...DB::table(self::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('entity', 'reservations')
                ->whereIn('profile_legacy_id', $ids)->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());
        }

        return $out;
    }

    /** @param list<string> $legacyIds */
    public static function forget(int $propertyId, string $entity, array $legacyIds, string $system = 'fidelio'): void
    {
        foreach (array_chunk($legacyIds, 500) as $ids) {
            DB::table(self::TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->where('entity', $entity)->whereIn('legacy_id', $ids)->delete();
        }
    }
}
