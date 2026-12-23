<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Varlığın sonuna dek ilk aktarıldığı an (docs/06): profil sonradan en yeniden başlatılsa da rezervasyon aktarımı durmaz, profil kayıtları
 * zaten vardır. Güncellemeden önce bitmiş imlece yazılır. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fidelio_sync_cursors', ['first_done_at' => fn (Blueprint $t) => $t->dateTime('first_done_at')->nullable()]);
        DB::table('pms_fidelio_sync_cursors')->whereNull('first_done_at')->where(fn ($q) => $q->where('status', 'done')->orWhereNotNull('floor_id'))
            ->update(['first_done_at' => DB::raw('COALESCE(last_run_at, updated_at)')]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fidelio_sync_cursors', ['first_done_at']);
    }
};
