<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konaklama geçmişi kesim günü aktarım başına bir kez okunur ve imleçte durur (docs/06): Fidelio gün sonu yapsa da aktarım boyunca
 * kaymaz. En yeniden başlatınca yeniden okunur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->date('stats_cutoff')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn('stats_cutoff');
        });
    }
};
