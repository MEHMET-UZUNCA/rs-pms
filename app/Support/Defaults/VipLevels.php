<?php

namespace App\Support\Defaults;

use Illuminate\Support\Facades\DB;

/**
 * Rocks Hotel VIP kodları — Fidelio Marketing Info → VIP Codes'taki etkin kodlar (1–6). Pasif kodlardan eski profil ve rezervasyonlarda
 * kullanılan 11 ve 13 pasif satır olarak eklenir (aktarımda kod bulunur, yeni seçimde çıkmaz); 0, 12, 14–16 alınmadı.
 * Her kodun ekranlarda ayrı rengi var. Seeder yalnız eksikleri ekler; reset() listeyi bu hale döndürür.
 */
class VipLevels
{
    /** @var list<array{0: string, 1: string, 2: string}> kod, ad, renk */
    public const LEVELS = [
        ['1', 'VIP 1', '#2563eb'], ['2', 'VIP 2 MANAGEMENT', '#7c3aed'], ['3', 'VIP 3 SINGER & CELEBRITY', '#dc2626'],
        ['4', 'VIP 4 REPEAT-SUITE-FOREIGN', '#059669'], ['5', 'VIP 5 HONEYMOON', '#db2777'], ['6', 'VIP 6 ANN-BIRTHDAY', '#d97706'],
    ];

    /** @var list<array{0: string, 1: string, 2: string}> Fidelio'da pasif, eski kayıtlarda kullanılan kodlar (pasif eklenir) */
    public const LEGACY = [['11', 'VIP 11', '#64748b'], ['13', 'VIP 13', '#475569']];

    public static function seed(int $propertyId): void
    {
        self::apply($propertyId, false);
    }

    /** Listeyi Fidelio'daki haline döndürür; listede olmayan kod kullanılmamışsa silinir, kullanılmışsa pasif olur. */
    public static function reset(int $propertyId): void
    {
        self::apply($propertyId, true);
        $others = DB::table('pms_vip_levels')->where('property_id', $propertyId)->whereNotIn('code', array_column(array_merge(self::LEVELS, self::LEGACY), 0))->pluck('id');
        foreach ($others as $id) {
            $used = DB::table('pms_profiles')->where('vip_level_id', $id)->exists() || DB::table('pms_reservations')->where('vip_level_id', $id)->exists();
            $used ? DB::table('pms_vip_levels')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()])
                : DB::table('pms_vip_levels')->where('id', $id)->delete();
        }
    }

    /** Eski kayıtların pasif kodları (11, 13): yoksa pasif eklenir; var olana dokunulmaz (yeniden çalıştırılabilir). */
    public static function seedLegacy(int $propertyId): void
    {
        foreach (self::LEGACY as $i => [$code, $name, $color]) {
            if (! DB::table('pms_vip_levels')->where('property_id', $propertyId)->where('code', $code)->exists()) {
                DB::table('pms_vip_levels')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'color' => $color, 'sort' => count(self::LEVELS) + $i + 1,
                    'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private static function apply(int $propertyId, bool $reset): void
    {
        self::seedLegacy($propertyId);
        foreach (self::LEVELS as $i => [$code, $name, $color]) {
            $values = ['name' => $name, 'color' => $color, 'sort' => $i + 1];
            $id = DB::table('pms_vip_levels')->where('property_id', $propertyId)->where('code', $code)->value('id');
            if (! $id) {
                DB::table('pms_vip_levels')->insert(['property_id' => $propertyId, 'code' => $code, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()] + $values);
            } elseif ($reset) {
                DB::table('pms_vip_levels')->where('id', $id)->update($values + ['is_active' => true, 'deleted_at' => null, 'updated_at' => now()]);
            }
        }
    }
}
