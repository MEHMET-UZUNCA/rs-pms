<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hacim ölçümü (docs/15 §15.10) dizini. MariaDB / MySQL'de çevrimiçi eklenir (ALGORITHM=INPLACE, LOCK=NONE).
 *  - pms_postings (property_id, ledger, business_date, amount): defter bakiyeleri (gece kapanışı, Trial Balance denetim satırı, depozito
 *    defteri); misafir / depozito defterinin toplamı tablonun kendisine inmeden dizinden (220 bin kayıtta 0,39 → 0,10 sn).
 *  - pms_reservation_status_logs (business_date, to_status): günün iptalleri (gece kapanışı istatistiği her oda tipi için, boyut istatistiği);
 *    durum geçmişi her durum değişikliğiyle büyür, günlük sorgu tabloyu baştan sona okumasın.
 */
return new class extends Migration
{
    private const INDEXES = [
        ['pms_postings', 'pms_postings_ledger_cover_idx', ['property_id', 'ledger', 'business_date', 'amount']],
        ['pms_reservation_status_logs', 'pms_res_status_logs_day_idx', ['business_date', 'to_status']],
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
