<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Metin kolonlarının gerçek uzunluğu (karakter), veritabanından: MariaDB / MySQL information_schema. SQLite uzunluk saklamaz (sınır da
 * uygulamaz); orada boş döner, test MariaDB uzunluklarını fake() ile verir. Süreç içinde tablo başına bir kez okunur.
 */
class ColumnLengths
{
    /** @var array<string, array<string, int>> */
    private static array $cache = [];

    /** @var array<string, array<string, int>>|null */
    private static ?array $fake = null;

    /** @return array<string, int> kolon → en çok karakter */
    public static function of(string $table): array
    {
        if (self::$fake !== null) {
            return self::$fake[$table] ?? [];
        }
        if (isset(self::$cache[$table])) {
            return self::$cache[$table];
        }
        $out = [];
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $rows = DB::select('SELECT COLUMN_NAME AS c, CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS'
                .' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL', [$table]);
            foreach ($rows as $r) {
                $out[(string) $r->c] = (int) $r->n;
            }
        }

        return self::$cache[$table] = $out;
    }

    /** @param array<string, array<string, int>>|null $lengths */
    public static function fake(?array $lengths): void
    {
        self::$fake = $lengths;
    }
}
