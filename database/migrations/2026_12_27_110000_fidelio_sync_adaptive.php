<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Fidelio aktarımı: uyarlanır parti büyüklüğü (docs/06 §6.6). Varsayılan (Suite8): 100'den başlar, hızlı ve dolu partiden sonra
 * adım adım (10) büyür, yavaşlayınca küçülür; alt / üst sınır, hedef süre, en kısa aralık. batch_size şimdiki büyüklüktür.
 */
return new class extends Migration
{
    private const TABLE = 'pms_fidelio_sync_cursors';

    public function up(): void
    {
        // Her sütun ayrı adım: yarıda kalırsa yeniden çalıştırma kaldığı yerden sürer
        MigrationSteps::addColumns(self::TABLE, [
            'adaptive' => fn (Blueprint $t) => $t->boolean('adaptive')->default(true)->after('batch_size'),
            'start_batch' => fn (Blueprint $t) => $t->unsignedInteger('start_batch')->default(100)->after('adaptive'),
            'step' => fn (Blueprint $t) => $t->unsignedInteger('step')->default(10)->after('start_batch'),
            'min_batch' => fn (Blueprint $t) => $t->unsignedInteger('min_batch')->default(20)->after('step'),
            'max_batch' => fn (Blueprint $t) => $t->unsignedInteger('max_batch')->default(2000)->after('min_batch'),
            'target_seconds' => fn (Blueprint $t) => $t->unsignedSmallInteger('target_seconds')->default(20)->after('max_batch'),
            'min_every_minutes' => fn (Blueprint $t) => $t->unsignedSmallInteger('min_every_minutes')->default(2)->after('every_minutes'),
            'fast_streak' => fn (Blueprint $t) => $t->unsignedSmallInteger('fast_streak')->default(0)->after('failures_in_row'),
            'trend' => fn (Blueprint $t) => $t->string('trend', 4)->nullable()->after('fast_streak'),   // up / down / same
        ]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns(self::TABLE, ['adaptive', 'start_batch', 'step', 'min_batch', 'max_batch', 'target_seconds', 'min_every_minutes', 'fast_streak', 'trend']);
    }
};
