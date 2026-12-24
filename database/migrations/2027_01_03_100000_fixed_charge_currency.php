<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Suite8 Fixed Charges → Currency: sabit ücretin dövizi (boş = otel para birimi; var olan ücretler boş kalır, tutarları değişmez). Dizinsiz,
 * boş bırakılabilen tek sütun; aktarımın yazmadığı bir tabloda. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fixed_charges', ['currency_code' => fn (Blueprint $t) => $t->string('currency_code', 3)->nullable()]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fixed_charges', ['currency_code']);
    }
};
