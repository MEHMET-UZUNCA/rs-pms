<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-19 / 3b: promosyonlar (Suite8 Promotions). Rezervasyona bir promosyon bağlanır; geçerli olduğu fiyat kodları ayrı tabloda
 * (boş = bütün fiyat kodları). Gece başına indirim pms_reservation_night_promotions'ta.
 */
return new class extends Migration
{
    public function up(): void
    {
        // SQLite: yabancı anahtar eklemek tabloyu yeniden kurar ve pro_isv görünümleri bozulur (vergi muafiyeti göçündeki gibi yalnız dizin)
        $fk = DB::getDriverName() !== 'sqlite';
        Schema::table('pms_reservations', function (Blueprint $table) use ($fk) {
            $fk ? $table->foreignId('promotion_id')->nullable()->after('rate_code_id')->constrained('pms_promotions')->nullOnDelete()
                : $table->unsignedBigInteger('promotion_id')->nullable()->index();
        });
        Schema::create('pms_promotion_rate_codes', function (Blueprint $table) {
            $table->foreignId('promotion_id')->constrained('pms_promotions')->cascadeOnDelete();
            $table->foreignId('rate_code_id')->constrained('pms_rate_codes')->cascadeOnDelete();
            $table->primary(['promotion_id', 'rate_code_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_promotion_rate_codes');
        $fk = DB::getDriverName() !== 'sqlite';
        Schema::table('pms_reservations', function (Blueprint $table) use ($fk) {
            $fk ? $table->dropForeign(['promotion_id']) : $table->dropIndex(['promotion_id']);
            $table->dropColumn('promotion_id');
        });
    }
};
