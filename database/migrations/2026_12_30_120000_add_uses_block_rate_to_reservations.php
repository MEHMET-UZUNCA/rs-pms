<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Blok üyesi blok gece fiyatında mı. Var olan bütün üyeler true kalır: bugüne kadar blok gece fiyatı her üyeye uygulanıyordu, hiçbirinin fiyatı
 * değişmez. Yalnız "Blok fiyatını uygula" işaretlenmeden bloğa bağlanan rezervasyonda false olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_reservations', ['uses_block_rate' => fn (Blueprint $t) => $t->boolean('uses_block_rate')->default(true)]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_reservations', ['uses_block_rate']);
    }
};
