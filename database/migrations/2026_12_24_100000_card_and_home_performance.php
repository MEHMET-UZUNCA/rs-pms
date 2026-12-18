<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performans (yük testi: kart, ana ekran, folyo p95 ~1 sn). MariaDB / MySQL'de çevrimiçi (ALGORITHM=INPLACE, LOCK=NONE); süre docs/15.
 *  - pms_reservation_nights (room_id, stay_date): kartta uygun oda listesi ve oda atamada çakışma denetimi (oda × gün) tablo taramadan.
 *  - pms_profiles.birth_mmdd (sanal sütun, ay * 100 + gün) + (property_id, birth_mmdd): ana ekrandaki doğum günü listesi bütün profilleri
 *    taramadan. Sanal: yazılmaz, doğum tarihinden hesaplanır.
 *
 * down() MariaDB'de güvenli (1553): oda yabancı anahtarı bileşik dizini kullanıyor olabilir — önce tek sütunlu dizin açılır.
 */
return new class extends Migration
{
    private const NIGHTS_INDEX = 'pms_res_nights_room_date_idx';

    private const BIRTH_INDEX = 'pms_profiles_birth_mmdd_idx';

    public function up(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if (! Schema::hasIndex('pms_reservation_nights', self::NIGHTS_INDEX)) {
            $mysql ? DB::statement('ALTER TABLE `pms_reservation_nights` ADD INDEX `'.self::NIGHTS_INDEX.'` (`room_id`, `stay_date`), ALGORITHM=INPLACE, LOCK=NONE')
                : Schema::table('pms_reservation_nights', fn (Blueprint $t) => $t->index(['room_id', 'stay_date'], self::NIGHTS_INDEX));
        }
        if (! Schema::hasColumn('pms_profiles', 'birth_mmdd')) {
            DB::statement($mysql
                ? 'ALTER TABLE `pms_profiles` ADD COLUMN `birth_mmdd` SMALLINT UNSIGNED AS (MONTH(`birth_date`) * 100 + DAYOFMONTH(`birth_date`)) VIRTUAL'
                : "ALTER TABLE pms_profiles ADD COLUMN birth_mmdd INTEGER GENERATED ALWAYS AS (CAST(strftime('%m%d', birth_date) AS INTEGER)) VIRTUAL");
        }
        if (! Schema::hasIndex('pms_profiles', self::BIRTH_INDEX)) {
            $mysql ? DB::statement('ALTER TABLE `pms_profiles` ADD INDEX `'.self::BIRTH_INDEX.'` (`property_id`, `birth_mmdd`), ALGORITHM=INPLACE, LOCK=NONE')
                : Schema::table('pms_profiles', fn (Blueprint $t) => $t->index(['property_id', 'birth_mmdd'], self::BIRTH_INDEX));
        }
    }

    public function down(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        foreach ([['pms_reservation_nights', self::NIGHTS_INDEX, 'room_id'], ['pms_profiles', self::BIRTH_INDEX, 'property_id']] as [$table, $name, $first]) {
            if (! Schema::hasIndex($table, $name)) {
                continue;
            }
            // MariaDB / MySQL yabancı anahtarın dizini olarak bunu kullanmış olabilir (kendi dizinini kaldırır): önce tek sütunlu dizin
            if ($mysql && ! Schema::hasIndex($table, [$first])) {
                Schema::table($table, fn (Blueprint $t) => $t->index([$first]));
            }
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
        if (Schema::hasColumn('pms_profiles', 'birth_mmdd')) {
            Schema::table('pms_profiles', fn (Blueprint $t) => $t->dropColumn('birth_mmdd'));
        }
    }
};
