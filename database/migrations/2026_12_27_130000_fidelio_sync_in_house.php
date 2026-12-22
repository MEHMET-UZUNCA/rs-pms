<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Fidelio aktarımı: içerideki misafir geçişi (docs/06 §6.6). Durum süzgeci (CALCULATEDSTATUS) indekssizse view'ı tarar; bu yüzden yanına
 * geliş aralığı (iş gününden in_house_days gün geriye) eklenir ve kimlik listesi bir kez okunup burada tutulur, sayfa başına taranmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fidelio_sync_cursors', [
            'in_house_days' => fn (Blueprint $t) => $t->unsignedSmallInteger('in_house_days')->default(60)->after('windows'),
            'in_house_ids' => fn (Blueprint $t) => $t->text('in_house_ids')->nullable()->after('in_house_days'),
        ]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fidelio_sync_cursors', ['in_house_days', 'in_house_ids']);
    }
};
