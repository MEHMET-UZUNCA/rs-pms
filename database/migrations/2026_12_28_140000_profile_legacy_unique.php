<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Profilde (tesis, eski sistem, eski kimlik) tekil (docs/06): aynı Fidelio profili iki kez açılamaz (parti ile canlı eşitleme yarışı).
 * Var olan tekrarlar silinmez ve birleştirilmez: en eski satır kalır, diğerleri "fidelio_dup" sistemine ayrılır (profil olarak durur,
 * personel Profiller ekranından birleştirir) ve pms_settings "legacy_duplicate_profiles"a yazılır; Fidelio aktarımı ekranı uyarır.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dups = DB::table('pms_profiles')->whereNotNull('legacy_system')->whereNotNull('legacy_id')
            ->select(['property_id', 'legacy_system', 'legacy_id'])->groupBy('property_id', 'legacy_system', 'legacy_id')->havingRaw('COUNT(*) > 1')->get();
        $report = [];
        foreach ($dups as $d) {
            $ids = DB::table('pms_profiles')->where('legacy_system', $d->legacy_system)->where('legacy_id', $d->legacy_id)
                ->where(fn ($q) => $d->property_id === null ? $q->whereNull('property_id') : $q->where('property_id', $d->property_id))
                ->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
            $kept = array_shift($ids);
            DB::table('pms_profiles')->whereIn('id', $ids)->update(['legacy_system' => substr($d->legacy_system.'_dup', 0, 20)]);
            $report[] = ['property_id' => $d->property_id === null ? null : (int) $d->property_id, 'legacy_id' => (string) $d->legacy_id, 'kept' => $kept, 'detached' => $ids];
        }
        if ($report) {
            DB::table('pms_settings')->whereNull('property_id')->where('key', 'legacy_duplicate_profiles')->delete();
            DB::table('pms_settings')->insert(['property_id' => null, 'key' => 'legacy_duplicate_profiles',
                'value' => json_encode(['duplicates' => $report, 'at' => now()->toDateTimeString()]), 'created_at' => now(), 'updated_at' => now()]);
            Log::warning('Tekrarlanan eski PMS profilleri ayrıldı (silinmedi, birleştirilmedi)', ['count' => count($report)]);
        }
        Schema::table('pms_profiles', function (Blueprint $table) {
            $table->unique(['property_id', 'legacy_system', 'legacy_id'], 'pms_profiles_legacy_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pms_profiles', function (Blueprint $table) {
            $table->dropUnique('pms_profiles_legacy_unique');
        });
    }
};
