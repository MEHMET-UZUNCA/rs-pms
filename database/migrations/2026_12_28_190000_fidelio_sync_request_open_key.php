<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Tür (ve varlık) başına tek açık istek (inceleme A6): açık (sırada / çalışıyor) istekte open_key dolu ve tekil, biten istekte NULL.
 * Eşzamanlı tıklamalar denetim ile ekleme arasında yarışsa da ikinci satır açılamaz. Önceden açılmış fazlalar "süresi doldu" olur.
 */
return new class extends Migration
{
    private const TABLE = 'pms_fidelio_sync_requests';

    private const UNIQUE = 'pms_fidelio_sync_requests_open_key_unique';

    public function up(): void
    {
        // Adımlar: sütun → doldurma (yalnız anahtarı boş açık satırlar; fazlası "süresi doldu") → benzersiz dizin
        MigrationSteps::addColumns(self::TABLE, ['open_key' => fn (Blueprint $t) => $t->string('open_key', 80)->nullable()]);
        $seen = array_fill_keys(DB::table(self::TABLE)->whereNotNull('open_key')->pluck('open_key')->all(), true);
        foreach (DB::table(self::TABLE)->whereIn('status', ['queued', 'running'])->whereNull('open_key')->orderBy('id')->get() as $r) {
            $key = $r->property_id.':'.$r->kind.':'.($r->entity ?? '-');
            if (isset($seen[$key])) {
                DB::table(self::TABLE)->where('id', $r->id)->update(['status' => 'expired', 'finished_at' => now()]);

                continue;
            }
            $seen[$key] = true;
            DB::table(self::TABLE)->where('id', $r->id)->update(['open_key' => $key]);
        }
        MigrationSteps::index(self::TABLE, self::UNIQUE, fn (Blueprint $t) => $t->unique('open_key', self::UNIQUE));
    }

    public function down(): void
    {
        MigrationSteps::dropColumns(self::TABLE, ['open_key'], [self::UNIQUE]);
    }
};
