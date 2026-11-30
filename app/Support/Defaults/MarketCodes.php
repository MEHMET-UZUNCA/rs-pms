<?php

namespace App\Support\Defaults;

use Illuminate\Support\Facades\DB;

/**
 * Rocks Hotel pazar grupları (Fidelio Main Market Segments; pasif "Other" alınmadı) ve pazar kodları (Fidelio Market Code) — otelin Fidelio listesi.
 * Kodlar en çok 3 karakter. Seeder yalnız eksikleri ekler; reset() listeyi Fidelio'daki haline döndürür (ad, grup, sıra,
 * etkin) ve listede olmayan kodları pasif yapar (kullanılmış olabilecekleri için silmez).
 */
class MarketCodes
{
    /** @var list<array{0: string, 1: string}> */
    public const GROUPS = [
        ['AGT', 'AGENCY'], ['CAS', 'CASINO'], ['CRP', 'CORPORATE'], ['IND', 'INDIVIDUAL'],
        ['FOO', 'FOREIGN MARKET'], ['HUC', 'HOUSE & COMP'],
    ];

    /** @var list<array{0: string, 1: string, 2: ?string}> kod, ad, grup kodu (RCK: Fidelio'da pasif "Other" grubunda; grupsuz) */
    public const SEGMENTS = [
        ['AGI', 'AGENCY INDIVIDUAL', 'AGT'], ['CAS', 'CASINO', 'CAS'], ['COG', 'CORPORATE', 'CRP'], ['IND', 'INDIVIDUAL', 'IND'],
        ['WLK', 'WALK IN', 'IND'], ['FOO', 'FOREIGN EUROPEAN MARKET', 'FOO'], ['FOA', 'FOREIGN MIDDLE EAST', 'FOO'],
        ['FOB', 'FOREIGN BRITISH MARKET', 'FOO'], ['FOI', 'FOREIGN ISRAIL MARKET', 'FOO'], ['RCK', 'ROCKS HOTEL', null],
        ['CMP', 'COMPLIMENTARY', 'HUC'], ['HUS', 'HOUSE USE', 'HUC'], ['DOY', 'DAV OZLEM YALCINKAYA', 'CAS'],
        ['DOS', 'OSMAN IHLAMUR', 'CAS'], ['DOK', 'OZDEMIR KAYAN', 'CAS'], ['ISK', 'ISMAIL DUZARAT', 'CAS'],
        ['MSU', 'MURAT SUTEMMEZ', 'CAS'], ['DAK', 'BRIANKATZ', 'CAS'],
    ];

    public static function seed(int $propertyId): void
    {
        self::apply($propertyId, false);
    }

    public static function reset(int $propertyId): void
    {
        self::apply($propertyId, true);
    }

    private static function apply(int $propertyId, bool $reset): void
    {
        $groups = [];
        foreach (self::GROUPS as $i => [$code, $name]) {
            $groups[$code] = self::put('pms_market_groups', $propertyId, $code, ['name' => $name, 'sort' => $i + 1], $reset);
        }
        foreach (self::SEGMENTS as $i => [$code, $name, $group]) {
            self::put('pms_market_segments', $propertyId, $code, ['name' => $name, 'market_group_id' => $group ? $groups[$group] : null, 'sort' => $i + 1], $reset);
        }
        if ($reset) {
            foreach (['pms_market_groups' => array_column(self::GROUPS, 0), 'pms_market_segments' => array_column(self::SEGMENTS, 0)] as $table => $codes) {
                DB::table($table)->where('property_id', $propertyId)->whereNotIn('code', $codes)->update(['is_active' => false, 'updated_at' => now()]);
            }
        }
    }

    /** @param array<string, mixed> $values */
    private static function put(string $table, int $propertyId, string $code, array $values, bool $reset): int
    {
        $row = DB::table($table)->where('property_id', $propertyId)->where('code', $code)->first(['id']);
        if (! $row) {
            return (int) DB::table($table)->insertGetId(['property_id' => $propertyId, 'code' => $code, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now()] + $values);
        }
        if ($reset) {
            DB::table($table)->where('id', $row->id)->update($values + ['is_active' => true, 'deleted_at' => null, 'updated_at' => now()]);
        }

        return (int) $row->id;
    }
}
