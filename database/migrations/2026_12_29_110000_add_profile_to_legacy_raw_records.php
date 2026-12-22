<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Ham rezervasyon kaydının misafir profili (Fidelio PROFILE_ID). Geçmiş / çıkmış / no-show / alınmayan iptal rezervasyonların yalnız ham
 * kaydı yazılır (RS PMS'te rezervasyonu yoktur); profil anonimleştirilince bu kayıtlar bu sütundan bulunup silinir (KVKK).
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_raw_records';

    public function up(): void
    {
        MigrationSteps::addColumns(self::TABLE, ['profile_legacy_id' => fn (Blueprint $t) => $t->string('profile_legacy_id', 50)->nullable()]);
        MigrationSteps::index(self::TABLE, 'pms_legacy_raw_records_profile_index',
            fn (Blueprint $t) => $t->index(['property_id', 'legacy_system', 'entity', 'profile_legacy_id'], 'pms_legacy_raw_records_profile_index'));
        // Var olan rezervasyon ham kayıtları
        DB::table(self::TABLE)->where('entity', 'reservations')->whereNull('profile_legacy_id')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    $raw = (array) json_decode((string) $r->data, true);
                    $profile = $raw['common']['PROFILE_ID'] ?? ($raw['rows'][0]['PROFILE_ID'] ?? null);
                    if ($profile !== null && trim((string) $profile) !== '') {
                        DB::table(self::TABLE)->where('id', $r->id)->update(['profile_legacy_id' => trim((string) $profile)]);
                    }
                }
            });
    }

    public function down(): void
    {
        MigrationSteps::dropColumns(self::TABLE, ['profile_legacy_id'], ['pms_legacy_raw_records_profile_index']);
    }
};
