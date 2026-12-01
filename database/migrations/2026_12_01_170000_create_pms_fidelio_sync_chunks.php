<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ayarlar → Fidelio aktarımı: Fidelio veritabanından (ODBC) dilim dilim aktarım planı. Her ay ikiye bölünür (1–15, 16–ay sonu),
 * eskiden yeniye sırayla aktarılır; tarihi boş kayıtlar için ayrı dilim (period_from null). docs/06-fidelio-gecis.md §6.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pms_fidelio_sync_chunks')) {
            return;
        }
        Schema::create('pms_fidelio_sync_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('entity', 20);                          // profiles
            $table->unsignedSmallInteger('sort');
            $table->date('period_from')->nullable();               // dahil; null = tarihi boş kayıtlar
            $table->date('period_to')->nullable();                 // hariç
            $table->string('status', 10)->default('pending');      // pending / running / done / failed
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('read')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedBigInteger('batch_id')->nullable();    // pms_legacy_import_batches (satır hataları orada)
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'entity', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_fidelio_sync_chunks');
    }
};
