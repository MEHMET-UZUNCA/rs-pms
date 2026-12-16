<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EKSIK-74: oda durumu (house status) ve gelen / çıkan listeleri giriş / çıkış iş gününe göre sayar. Dizinsiz 349 ms → 30 ms.
 * MariaDB / MySQL'de çevrimiçi eklenir (ALGORITHM=INPLACE, LOCK=NONE).
 */
return new class extends Migration
{
    private const INDEXES = [
        ['pms_reservations', 'pms_res_checkin_bd_idx', ['property_id', 'check_in_business_date']],
        ['pms_reservations', 'pms_res_checkout_bd_idx', ['property_id', 'check_out_business_date']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $name, $columns]) {
            if (Schema::hasIndex($table, $name)) {
                continue;
            }
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `$table` ADD INDEX `$name` (`".implode('`, `', $columns).'`), ALGORITHM=INPLACE, LOCK=NONE');
            } else {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $name, $columns]) {
            if (! Schema::hasIndex($table, $name)) {
                continue;
            }
            // MariaDB / MySQL yabancı anahtarın dizini olarak bunu kullanmış olabilir (kendi dizinini kaldırır): önce tek sütunlu dizin
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasIndex($table, [$columns[0]])) {
                Schema::table($table, fn (Blueprint $t) => $t->index([$columns[0]]));
            }
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }
};
