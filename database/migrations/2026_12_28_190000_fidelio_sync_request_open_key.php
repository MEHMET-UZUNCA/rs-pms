<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tür (ve varlık) başına tek açık istek (inceleme A6): açık (sırada / çalışıyor) istekte open_key dolu ve tekil, biten istekte NULL.
 * Eşzamanlı tıklamalar denetim ile ekleme arasında yarışsa da ikinci satır açılamaz. Önceden açılmış fazlalar "süresi doldu" olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_requests', function (Blueprint $table) {
            $table->string('open_key', 80)->nullable()->unique();
        });
        $seen = [];
        foreach (DB::table('pms_fidelio_sync_requests')->whereIn('status', ['queued', 'running'])->orderBy('id')->get() as $r) {
            $key = $r->property_id.':'.$r->kind.':'.($r->entity ?? '-');
            if (isset($seen[$key])) {
                DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->update(['status' => 'expired', 'finished_at' => now()]);

                continue;
            }
            $seen[$key] = true;
            DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->update(['open_key' => $key]);
        }
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_requests', function (Blueprint $table) {
            $table->dropUnique(['open_key']);
            $table->dropColumn('open_key');
        });
    }
};
