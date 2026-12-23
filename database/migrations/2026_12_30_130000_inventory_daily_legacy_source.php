<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Geçmiş günlerin Fidelio'dan yazılan envanteri (tamamlama imleci, docs/06 §6.10) RS PMS'in kendi satırından ayrılır: yeniden okumada
 * yalnız Fidelio'nun yazdığı satır güncellenir, RS PMS'in satırına dokunulmaz (inceleme Dev2). Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_inventory_daily', [
            'legacy_system' => fn (Blueprint $t) => $t->string('legacy_system', 20)->nullable(),   // 'fidelio': tamamlama imleci yazdı
        ]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_inventory_daily', ['legacy_system']);
    }
};
