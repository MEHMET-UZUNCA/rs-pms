<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio aktarımı: uyarlanır parti büyüklüğü (docs/06 §6.6). Varsayılan (Suite8): 100'den başlar, hızlı ve dolu partiden sonra
 * adım adım (10) büyür, yavaşlayınca küçülür; alt / üst sınır, hedef süre, en kısa aralık. batch_size şimdiki büyüklüktür.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->boolean('adaptive')->default(true)->after('batch_size');
            $table->unsignedInteger('start_batch')->default(100)->after('adaptive');
            $table->unsignedInteger('step')->default(10)->after('start_batch');
            $table->unsignedInteger('min_batch')->default(20)->after('step');
            $table->unsignedInteger('max_batch')->default(2000)->after('min_batch');
            $table->unsignedSmallInteger('target_seconds')->default(20)->after('max_batch');
            $table->unsignedSmallInteger('min_every_minutes')->default(2)->after('every_minutes');
            $table->unsignedSmallInteger('fast_streak')->default(0)->after('failures_in_row');
            $table->string('trend', 4)->nullable()->after('fast_streak');   // up / down / same
        });
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn(['adaptive', 'start_batch', 'step', 'min_batch', 'max_batch', 'target_seconds', 'min_every_minutes', 'fast_streak', 'trend']);
        });
    }
};
