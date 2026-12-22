<?php

namespace App\Support;

use App\Domain\Core\Models\Property;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Giriş ekranının görünümü (Ayarlar → Logo ve giriş ekranı): karartma oranı, karşılama başlığı ve metni; pms_settings "login.appearance"
 * anahtarında. Fotoğraf ve logo dosyaları: Branding.
 */
class LoginAppearance
{
    public const KEY = 'login.appearance';

    public const DISK = Branding::DISK;

    public const DIR = Branding::DIR;

    public const DEFAULTS = ['overlay' => 45, 'title' => null, 'subtitle' => null];

    /** Giriş ekranında tesis henüz seçilmemiştir; tek tesisli kurulumda ilk tesis. */
    public static function property(): ?Property
    {
        return Property::query()->orderBy('id')->first();
    }

    /** @return array<string, mixed> */
    public static function get(?int $propertyId = null): array
    {
        $propertyId ??= self::property()?->id;
        $stored = $propertyId ? DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value') : null;
        $stored = is_string($stored) ? (array) json_decode($stored, true) : [];

        return array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    /** @return array<string, ?string> yüklenmiş dosyaların sürümü (null: varsayılan) */
    public static function files(): array
    {
        return ['logo' => Branding::version('logo'), 'background' => Branding::version('background')];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, ?string>  $oldFiles  yüklemeden önceki files(): değişen logo / fotoğraf da denetim kaydına girer
     */
    public static function save(int $propertyId, array $values, ?int $userId, array $oldFiles): void
    {
        $old = self::get($propertyId);
        $value = array_replace($old, array_intersect_key($values, self::DEFAULTS));
        $changed = array_filter($value + self::files(), fn ($v, $k) => (($old + $oldFiles)[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', array_intersect_key($old + $oldFiles, $changed), $changed, self::KEY, $propertyId);
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($value), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }
}
