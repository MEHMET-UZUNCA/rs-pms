<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio aktarımı: içerideki misafir geçişi (docs/06 §6.6). Durum süzgeci (CALCULATEDSTATUS) indekssizse view'ı tarar; bu yüzden yanına
 * geliş aralığı (iş gününden in_house_days gün geriye) eklenir ve kimlik listesi bir kez okunup burada tutulur, sayfa başına taranmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->unsignedSmallInteger('in_house_days')->default(60)->after('windows');
            $table->text('in_house_ids')->nullable()->after('in_house_days');
        });
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn(['in_house_days', 'in_house_ids']);
        });
    }
};
