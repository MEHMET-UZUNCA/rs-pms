<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yeniden çalıştırılabilir göç adımları: MariaDB DDL'i geri almaz, güncelleme bir göçün ortasında durursa göç yeniden çalıştırılınca
 * yapılmış adım atlanır, eksik adım yapılır. Her sütun, yabancı anahtar ve dizin ayrı adımdır (tek ALTER'a toplanmaz); down() da
 * yarımdan çalışır (olmayanı düşürmeye çalışmaz).
 */
final class MigrationSteps
{
    /** @param array<string, \Closure(Blueprint): mixed> $columns sütun adı → tanım (sırayla; "after" önceki adımın sütununa dayanabilir) */
    public static function addColumns(string $table, array $columns): void
    {
        foreach ($columns as $name => $define) {
            if (! Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $define($t));
            }
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $indexes  önce düşürülecek dizinler (SQLite dizinli sütunu düşüremez)
     */
    public static function dropColumns(string $table, array $columns, array $indexes = []): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        foreach ($indexes as $index) {
            self::dropIndex($table, $index);
        }
        foreach ($columns as $name) {
            if (Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($name));
            }
        }
    }

    /** @param \Closure(Blueprint): mixed $define */
    public static function index(string $table, string $name, \Closure $define): void
    {
        if (! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }

    public static function dropIndex(string $table, string $name): void
    {
        if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }

    /** Yabancı anahtar sütun(lar)ında yoksa eklenir. @param list<string> $columns @param \Closure(Blueprint): mixed $define */
    public static function foreign(string $table, array $columns, \Closure $define): void
    {
        if (! in_array($columns, array_column(Schema::getForeignKeys($table), 'columns'), true)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }
}
