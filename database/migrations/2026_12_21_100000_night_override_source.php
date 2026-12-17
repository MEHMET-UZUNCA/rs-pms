<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-95: elle fiyatlı gecenin kaynağı. card = kart elle fiyatı (bütün konaklama, SORU-2 sabit fiyat), night = gece fiyatı sekmesi
 * (SORU-19/7), board = Multiboard pansiyon farkı, fixed = sabit fiyat uzatması, legacy = eski PMS eşitlemesi / aktarım ve bu sütundan önceki
 * nedensiz kayıtlar. Sabit fiyat uzatması kaynağa bakar, nedene bakmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_reservation_nights', function (Blueprint $table) {
            $table->string('override_source', 10)->nullable()->after('override_reason_code_id');
        });
        DB::table('pms_reservation_nights')->where('is_overridden', true)->whereNotNull('override_reason_code_id')->update(['override_source' => 'night']);
        DB::table('pms_reservation_nights')->where('is_overridden', true)->whereNull('override_reason_code_id')->update(['override_source' => 'legacy']);
    }

    public function down(): void
    {
        Schema::table('pms_reservation_nights', function (Blueprint $table) {
            $table->dropColumn('override_source');
        });
    }
};
