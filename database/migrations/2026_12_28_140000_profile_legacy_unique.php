<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Profilde (tesis, eski sistem, eski kimlik) tekil (docs/06): aynı Fidelio profili iki kez açılamaz (parti ile canlı eşitleme yarışı).
 * Var olan tekrarlar silinmez ve birleştirilmez: en eski satır kalır, diğerleri "fidelio_dup" sistemine "<eski kimlik>#<profil id>" ile
 * ayrılır (her biri tekil; profil olarak durur, personel Profiller ekranından birleştirir) ve pms_settings "legacy_duplicate_profiles"a
 * eklenir (önceki rapor ezilmez); Fidelio aktarımı ekranı uyarır. Geri alma ayrılanları eski hâline döndürür.
 */
return new class extends Migration
{
    private const KEY = 'legacy_duplicate_profiles';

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
            foreach ($ids as $id) {   // her ayrılan kendi değerini alır (3+ kopyada da tekil): "<eski kimlik>#<profil id>"
                DB::table('pms_profiles')->where('id', $id)->update(['legacy_system' => self::dupSystem((string) $d->legacy_system),
                    'legacy_id' => self::dupId((string) $d->legacy_id, $id)]);
            }
            $report[] = ['property_id' => $d->property_id === null ? null : (int) $d->property_id, 'legacy_system' => (string) $d->legacy_system,
                'legacy_id' => (string) $d->legacy_id, 'kept' => $kept, 'detached' => $ids];
        }
        if ($report) {   // önceki koşunun raporu ezilmez: eklenir (aynı satır iki kez yazılmaz)
            $old = (array) (json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', self::KEY)->value('value'), true)['duplicates'] ?? []);
            $seen = [];
            foreach ($old as $o) {
                $seen[($o['property_id'] ?? '').'|'.($o['legacy_id'] ?? '').'|'.($o['kept'] ?? '')] = true;
            }
            $all = array_merge($old, array_values(array_filter($report, fn ($r) => ! isset($seen[$r['property_id'].'|'.$r['legacy_id'].'|'.$r['kept']]))));
            $this->saveReport($all);
            Log::warning('Tekrarlanan eski PMS profilleri ayrıldı (silinmedi, birleştirilmedi)', ['count' => count($report)]);
        }
        MigrationSteps::index('pms_profiles', 'pms_profiles_legacy_unique',   // yarıda kaldıysa: ayırma yeniden koşar (tekrarsız), dizin sonra
            fn (Blueprint $t) => $t->unique(['property_id', 'legacy_system', 'legacy_id'], 'pms_profiles_legacy_unique'));
    }

    /** Ayrılanlar eski hâline döner (raporda bu göçün ayırdığı satırlar); dönenler rapordan çıkar. */
    public function down(): void
    {
        MigrationSteps::dropIndex('pms_profiles', 'pms_profiles_legacy_unique');
        $old = (array) (json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', self::KEY)->value('value'), true)['duplicates'] ?? []);
        $left = [];
        foreach ($old as $o) {
            $system = (string) ($o['legacy_system'] ?? 'fidelio');
            $restored = 0;
            foreach ((array) ($o['detached'] ?? []) as $id) {
                $restored += DB::table('pms_profiles')->where('id', (int) $id)->where('legacy_system', self::dupSystem($system))
                    ->whereIn('legacy_id', [self::dupId((string) $o['legacy_id'], (int) $id), (string) $o['legacy_id']])->update(['legacy_system' => $system, 'legacy_id' => (string) $o['legacy_id']]);
            }
            if (! $restored) {
                $left[] = $o;
            }
        }
        $left ? $this->saveReport($left) : DB::table('pms_settings')->whereNull('property_id')->where('key', self::KEY)->delete();
    }

    private static function dupSystem(string $system): string
    {
        return substr($system.'_dup', 0, 20);
    }

    private static function dupId(string $legacy, int $id): string
    {
        $suffix = '#'.$id;

        return substr($legacy, 0, 50 - strlen($suffix)).$suffix;
    }

    /** @param list<array<string, mixed>> $duplicates */
    private function saveReport(array $duplicates): void
    {
        DB::table('pms_settings')->whereNull('property_id')->where('key', self::KEY)->delete();
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => self::KEY,
            'value' => json_encode(['duplicates' => array_values($duplicates), 'at' => now()->toDateTimeString()]), 'created_at' => now(), 'updated_at' => now()]);
    }
};
