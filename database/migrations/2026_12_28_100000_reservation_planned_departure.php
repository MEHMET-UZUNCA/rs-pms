<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Çıkış anında planlanan çıkış tarihi: çıkışın geri alınması (undo check-out) ve "erken çıkış" sayısı buna bakar. İlk planlanan tarih
 * (original_departure_date) konaklama uzatılınca / kısaltılınca eski kalır. Eski çıkışlarda boştur.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pms_reservations', 'planned_departure_date')) {
            return;   // yeniden çalıştırma
        }
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->date('planned_departure_date')->nullable()->after('original_departure_date'));
    }

    public function down(): void
    {
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropColumn('planned_departure_date'));
    }
};
