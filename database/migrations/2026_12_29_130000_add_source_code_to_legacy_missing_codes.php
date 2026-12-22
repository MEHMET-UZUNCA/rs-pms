<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Eksik kodun Fidelio kodu: eslesme.json kodu çevirdiyse (AAA → BBB) eksik olan RS PMS'te aranan BBB'dir (code), Fidelio'daki AAA burada.
 * Ekran ikisini birlikte gösterir; "Tanımı aç" BBB'yi açar.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_legacy_missing_codes', ['source_code' => fn (Blueprint $t) => $t->string('source_code', 50)->nullable()]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_legacy_missing_codes', ['source_code']);
    }
};
