<?php

namespace App\Domain\Core\Services\Scan;

use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Tarama klasörü ayarları (pms_settings "scan.inbox", tesis başına) ve klasörün son durumu ("scan.inbox_health").
 *  - inbox_path: sunucuda bağlı (mount) klasör; SMB paylaşımını IT ekibi fstab ile bağlar, kimlik bilgisi uygulamada tutulmaz (docs/23).
 *  - enabled: pms:scan-inbox komutu bu tesisi tarar.
 *  - auto_link: Varsayılan KAPALI. Açıkken yalnız MRZ kontrol haneleri tutan, skoru ≥ 95 ve tek adaylı tarama otomatik eşleşir.
 */
class ScanInboxSettings
{
    public const KEY = 'scan.inbox';

    public const HEALTH_KEY = 'scan.inbox_health';

    public const AUTO_LINK_SCORE = 95;

    public const DEFAULTS = ['inbox_path' => null, 'enabled' => false, 'auto_link' => false];

    /** @return array{inbox_path: ?string, enabled: bool, auto_link: bool} */
    public static function get(int $propertyId): array
    {
        $stored = json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);

        return array_replace(self::DEFAULTS, array_intersect_key(is_array($stored) ? $stored : [], self::DEFAULTS));
    }

    /** @param array<string, mixed> $values */
    public static function save(int $propertyId, array $values, ?int $userId): void
    {
        $old = self::get($propertyId);
        $new = array_replace($old, array_intersect_key($values, self::DEFAULTS));
        $changed = array_filter($new, fn ($v, $k) => $old[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', array_intersect_key($old, $changed), $changed, self::KEY, $propertyId);
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($new), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** @return array{ok: ?bool, error: ?string, since: ?string, checked_at: ?string} ok null = hiç denetlenmedi */
    public static function health(int $propertyId): array
    {
        $stored = json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::HEALTH_KEY)->value('value'), true);

        return array_replace(['ok' => null, 'error' => null, 'since' => null, 'checked_at' => null], is_array($stored) ? $stored : []);
    }

    /** @param array{ok: ?bool, error: ?string, since: ?string, checked_at: ?string} $health */
    public static function storeHealth(int $propertyId, array $health): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::HEALTH_KEY],
            ['value' => json_encode($health), 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * Ekranlar için ağ yolu hatası: tarama açık ve son denetim başarısızsa hata kodu (pms.scan.errors.*), değilse null.
     */
    public static function pathError(int $propertyId): ?string
    {
        if (! self::get($propertyId)['enabled']) {
            return null;
        }
        $h = self::health($propertyId);

        return $h['ok'] === false ? ($h['error'] ?? 'missing') : null;
    }
}
