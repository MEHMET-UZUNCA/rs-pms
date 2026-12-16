<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-50: canlı eşitleme kaynaktaki satırın özetini tutar; değişmemiş rezervasyon yeniden aktarılmaz.
 * RS PMS'te elle değişiklik özeti siler (Reservation::booted), sonraki tur yeniden değerlendirir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_reservations', 'legacy_hash')) {
            Schema::table('pms_reservations', fn (Blueprint $table) => $table->char('legacy_hash', 40)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('pms_reservations', fn (Blueprint $table) => $table->dropColumn('legacy_hash'));
    }
};
