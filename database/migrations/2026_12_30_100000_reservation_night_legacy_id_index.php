<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio gece kimliği (DETAIL_ID) ile arama: kimlik bildiriminin plakası (YDET_ID) ve gece promosyonları (RESDETAIL_ID) geceyi
 * pms_reservation_nights.legacy_id ile bulur (docs/06 §6.10). Dizinsiz her arama tabloyu baştan tarıyordu. Yeniden çalıştırılabilir
 * (dizin varsa geçilir). MariaDB / MySQL'de çevrimiçi eklenir (ALGORITHM=INPLACE, LOCK=NONE): tablo okunup yazılmaya devam eder; süre gece
 * sayısıyla doğru orantılı (yerel ölçüm docs/06 §6.10'da).
 */
return new class extends Migration
{
    private const TABLE = 'pms_reservation_nights';

    private const NAME = 'pms_res_nights_legacy_idx';

    public function up(): void
    {
        if (Schema::hasIndex(self::TABLE, self::NAME)) {
            return;
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `'.self::TABLE.'` ADD INDEX `'.self::NAME.'` (`property_id`, `legacy_id`), ALGORITHM=INPLACE, LOCK=NONE');
        } else {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->index(['property_id', 'legacy_id'], self::NAME));
        }
    }

    public function down(): void
    {
        // property_id yabancı anahtarı bu dizini kullanıyor olabilir: önce tek sütunlu dizin
        if (! Schema::hasIndex(self::TABLE, self::NAME)) {
            return;
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasIndex(self::TABLE, ['property_id'])) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->index(['property_id']));
        }
        Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropIndex(self::NAME));
    }
};
