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
 * - Anonimleştirme kaldırıldı (kullanıcı kararı: misafir verisi silinmez); önceki sürümde anonimleştirilmiş profil yeniden okunmaz.
 */
class LegacyRawRecords
{
    public const TABLE = 'pms_legacy_raw_records';

    /** @param list<array<string, mixed>> $rows kaydın satırları (rezervasyonda gece satırları) */
    public static function store(int $propertyId, string $entity, string $view, string $legacyId, array $rows, string $system = 'fidelio'): void
    {
        if (! $rows) {
            return;
        }
        $data = json_encode(self::compose($view, $rows), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $key = ['property_id' => $propertyId, 'legacy_system' => $system, 'entity' => $entity, 'legacy_id' => $legacyId];
        // Rezervasyonun misafir profili: RS PMS'te rezervasyonu olmayan (geçmiş) ham kayıtlar da misafirinden bulunur
        $profile = $entity === 'reservations' ? trim((string) ($rows[0]['PROFILE_ID'] ?? '')) : '';
        $values = ['data' => $data, 'read_at' => now(), 'profile_legacy_id' => $profile !== '' ? $profile : null];
        if ($entity === 'reservations') {   // Fidelio grubu: blok kartında grupla süzülür (otomatik bağlama yok)
            $values['group_name'] = self::groupOf(json_decode($data, true) ?: []);
        }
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

    /**
     * Ham rezervasyon kaydının Fidelio grup adı (GROUPNAME; gece satırlarında farklıysa ilk dolu gece). Yoksa null.
     *
     * @param  array<string, mixed>  $raw  compose() çıktısı
     */
    public static function groupOf(array $raw): ?string
    {
        $values = array_merge([$raw['common']['GROUPNAME'] ?? null], array_map(fn ($r) => $r['GROUPNAME'] ?? null, (array) ($raw['rows'] ?? [])));
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                return mb_substr($v, 0, 200);
            }
        }

        return null;
    }

    /** Rezervasyonun Fidelio grup adı (ham kayıttan; çok odalıda ana numara). Fidelio rezervasyonu değilse ya da grubu yoksa null. */
    public static function groupName(int $propertyId, ?string $legacySystem, ?string $legacyId): ?string
    {
        if ($legacySystem !== 'fidelio' || $legacyId === null || $legacyId === '') {
            return null;
        }
        $v = DB::table(self::TABLE)->where(['property_id' => $propertyId, 'legacy_system' => $legacySystem, 'entity' => 'reservations',
            'legacy_id' => (string) preg_replace('/-\d+$/', '', $legacyId)])->value('group_name');

        return $v === null ? null : (string) $v;
    }

    /** @return array{view: string, common: array<string, string>, rows?: list<array<string, string>>, read_at: string}|null */
    public static function get(int $propertyId, string $entity, string $legacyId, string $system = 'fidelio'): ?array
    {
        $row = DB::table(self::TABLE)->where(['property_id' => $propertyId, 'legacy_system' => $system, 'entity' => $entity, 'legacy_id' => $legacyId])->first();

        return $row ? (array) json_decode((string) $row->data, true) + ['read_at' => (string) $row->read_at] : null;
    }
}
