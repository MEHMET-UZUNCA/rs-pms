<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anonimleştirilmiş profil işareti (KVKK): Fidelio aktarımı, canlı eşitleme, tarama ve belge ekleme bu profili yeniden doldurmaz.
 * Önceden anonimleştirilmiş profiller değişiklik kaydındaki "anonymized" satırından işaretlenir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_profiles', function (Blueprint $table) {
            $table->timestamp('anonymized_at')->nullable();
        });
        DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('action', 'anonymized')->orderBy('id')
            ->select(['id', 'auditable_id', 'created_at'])->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    DB::table('pms_profiles')->where('id', $r->auditable_id)->whereNull('anonymized_at')->update(['anonymized_at' => $r->created_at ?? now()]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('pms_profiles', function (Blueprint $table) {
            $table->dropColumn('anonymized_at');
        });
    }
};
