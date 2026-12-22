<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio aktarımı: son partiler listesi (ekran). Parti başına bir satır: saat, kimlik aralığı, okunan / yeni / güncellenen / hatalı,
 * Fidelio okuma süresi, toplam süre, sonuç. Yarıda kalırsa yeniden çalıştırma kaldığı yerden sürer.
 */
return new class extends Migration
{
    private const TABLE = 'pms_fidelio_sync_batches';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('entity', 20);
                $t->string('phase', 10)->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->string('id_from', 30)->nullable();
                $t->string('id_to', 30)->nullable();
                $t->unsignedInteger('batch_size')->default(0);
                $t->unsignedInteger('rows_read')->default(0);
                $t->unsignedInteger('created')->default(0);
                $t->unsignedInteger('updated')->default(0);
                $t->unsignedInteger('failed')->default(0);
                $t->unsignedInteger('read_ms')->default(0);     // Fidelio (Oracle) okuma süresi
                $t->unsignedInteger('total_ms')->default(0);    // okuma + yazma
                $t->string('result', 10);                       // ok / failed / discarded
                $t->string('note', 500)->nullable();
            });
        }
        MigrationSteps::index(self::TABLE, 'pms_fidelio_sync_batches_list_index', fn (Blueprint $t) => $t->index(['property_id', 'entity', 'id'], 'pms_fidelio_sync_batches_list_index'));
        MigrationSteps::foreign(self::TABLE, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
