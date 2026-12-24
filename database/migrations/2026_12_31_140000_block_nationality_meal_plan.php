<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Suite8 Global Settings → Reservation 1: grubun uyruğu (Groups Nationality Handling) ve bloğun öğün planına eklenmesi (Add to mealplan).
 * Var olan bloklarda uyruk boş, öğün planı işareti kapalı kalır. Varsayılanlı / boş geçilebilir, dizinsiz ve yabancı anahtarsız sütunlar:
 * MariaDB tabloyu yeniden kurmadan ekler, süren aktarımı bekletmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_blocks', [
            'nationality_code' => fn (Blueprint $t) => $t->char('nationality_code', 2)->nullable(),
            'include_in_meal_plan' => fn (Blueprint $t) => $t->boolean('include_in_meal_plan')->default(false),
        ]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_blocks', ['nationality_code', 'include_in_meal_plan']);
    }
};
