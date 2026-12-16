<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performans dizinleri (EKSIK-47 / EKSIK-48). MariaDB / MySQL'de çevrimiçi eklenir (ALGORITHM=INPLACE, LOCK=NONE): tablo okunur ve
 * yazılır durumda kalır. Süre docs/15'te (1 milyon kayıtlı pms_postings ~10–30 sn; geceler ~1–3 sn).
 *  - pms_reservation_nights (room_type_id, stay_date): müsaitlik hesabı (oda tipi × gün satış sayımı).
 *  - pms_postings (property_id, business_date, transaction_code_id, net_amount, amount, tax_amount, quantity): Manager raporu ve
 *    gece kapanışı rapor paketi; sorgu tablonun kendisine inmeden dizinden karşılanır (covering).
 */
return new class extends Migration
{
    private const INDEXES = [
        ['pms_reservation_nights', 'pms_res_nights_type_date_idx', ['room_type_id', 'stay_date']],
        ['pms_postings', 'pms_postings_day_code_cover_idx', ['property_id', 'business_date', 'transaction_code_id', 'net_amount', 'amount', 'tax_amount', 'quantity']],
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
