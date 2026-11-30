<?php

namespace App\Support\Defaults;

use Illuminate\Support\Facades\DB;

/**
 * Rocks Hotel VIP kodları — Fidelio Marketing Info → VIP Codes'taki etkin kodlar (1–6); pasif olanlar (0, 11–16) alınmadı.
 * Her kodun ekranlarda ayrı rengi var. Seeder yalnız eksikleri ekler; reset() listeyi bu hale döndürür.
 */
class VipLevels
{
    /** @var list<array{0: string, 1: string, 2: string}> kod, ad, renk */
    public const LEVELS = [
        ['1', 'VIP 1', '#2563eb'], ['2', 'VIP 2 MANAGEMENT', '#7c3aed'], ['3', 'VIP 3 SINGER & CELEBRITY', '#dc2626'],
        ['4', 'VIP 4 REPEAT-SUITE-FOREIGN', '#059669'], ['5', 'VIP 5 HONEYMOON', '#db2777'], ['6', 'VIP 6 ANN-BIRTHDAY', '#d97706'],
    ];

    public static function seed(int $propertyId): void
    {
        self::apply($propertyId, false);
    }

    /** Listeyi Fidelio'daki haline döndürür; listede olmayan kod kullanılmamışsa silinir, kullanılmışsa pasif olur. */
    public static function reset(int $propertyId): void
    {
        self::apply($propertyId, true);
        $others = DB::table('pms_vip_levels')->where('property_id', $propertyId)->whereNotIn('code', array_column(self::LEVELS, 0))->pluck('id');
        foreach ($others as $id) {
            $used = DB::table('pms_profiles')->where('vip_level_id', $id)->exists() || DB::table('pms_reservations')->where('vip_level_id', $id)->exists();
            $used ? DB::table('pms_vip_levels')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()])
                : DB::table('pms_vip_levels')->where('id', $id)->delete();
        }
    }

    private static function apply(int $propertyId, bool $reset): void
    {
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
