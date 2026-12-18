<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performans: Room Rack (yük testinin en yavaş ekranı). Etkin rezervasyonlar (durum + tarih aralığı) mülk + arrival_date diziniyle
 * yarı tabloyu tarıyordu; (property_id, status, departure_date, arrival_date, room_id) doluluk sorgusunu dizinden karşılar, çubuk
 * sorgusunu da daraltır. MariaDB / MySQL'de çevrimiçi (ALGORITHM=INPLACE, LOCK=NONE). down() 1553 kuralına uygun.
 */
return new class extends Migration
{
    private const INDEX = 'pms_res_rack_idx';

    public function up(): void
    {
        if (Schema::hasIndex('pms_reservations', self::INDEX)) {
            return;
        }
        $columns = ['property_id', 'status', 'departure_date', 'arrival_date', 'room_id'];
        in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? DB::statement('ALTER TABLE `pms_reservations` ADD INDEX `'.self::INDEX.'` (`'.implode('`, `', $columns).'`), ALGORITHM=INPLACE, LOCK=NONE')
            : Schema::table('pms_reservations', fn (Blueprint $t) => $t->index($columns, self::INDEX));
    }

    public function down(): void
    {
        if (! Schema::hasIndex('pms_reservations', self::INDEX)) {
            return;
        }
        // Mülk yabancı anahtarı bu dizini kullanıyor olabilir: önce tek sütunlu dizin (MariaDB 1553)
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasIndex('pms_reservations', ['property_id'])) {
            Schema::table('pms_reservations', fn (Blueprint $t) => $t->index(['property_id']));
        }
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropIndex(self::INDEX));
    }
};
