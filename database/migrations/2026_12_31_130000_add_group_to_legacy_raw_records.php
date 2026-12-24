<?php

use App\Domain\Migration\LegacyRawRecords;
use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Ham rezervasyon kaydının Fidelio grup adı (RESERVATIONINFO GROUPNAME). Fidelio aktarımı blok açmaz, üyeyi bağlamaz (docs/28 §28.2 4b);
 * blok kartındaki "Fidelio grubundan bağla" grubu bu sütundan süzer (JSON içinde arama yok). Var olan kayıtlar ham veriden doldurulur.
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_raw_records';

    public function up(): void
    {
        MigrationSteps::addColumns(self::TABLE, ['group_name' => fn (Blueprint $t) => $t->string('group_name', 200)->nullable()]);
        MigrationSteps::index(self::TABLE, 'pms_legacy_raw_records_group_index',
            fn (Blueprint $t) => $t->index(['property_id', 'legacy_system', 'entity', 'group_name'], 'pms_legacy_raw_records_group_index'));
        DB::table(self::TABLE)->where('entity', 'reservations')->whereNull('group_name')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    $group = LegacyRawRecords::groupOf((array) json_decode((string) $r->data, true));
                    if ($group !== null) {
                        DB::table(self::TABLE)->where('id', $r->id)->update(['group_name' => $group]);
                    }
                }
            });
    }

    public function down(): void
    {
        MigrationSteps::dropColumns(self::TABLE, ['group_name'], ['pms_legacy_raw_records_group_index']);
    }
};
