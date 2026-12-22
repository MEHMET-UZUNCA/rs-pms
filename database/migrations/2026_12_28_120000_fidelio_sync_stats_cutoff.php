<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Konaklama geçmişi kesim günü aktarım başına bir kez okunur ve imleçte durur (docs/06): Fidelio gün sonu yapsa da aktarım boyunca
 * kaymaz. En yeniden başlatınca yeniden okunur.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fidelio_sync_cursors', ['stats_cutoff' => fn (Blueprint $t) => $t->date('stats_cutoff')->nullable()]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fidelio_sync_cursors', ['stats_cutoff']);
    }
};
