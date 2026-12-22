<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio işlem istekleri (docs/06 §6.6, inceleme Y2): ekrandaki "Şimdi bir parti aktar", "Deneme partisi", bağlantı denemesi, toplamı say,
 * bakiyeler ve canlı eşitleme web isteğinde çalışmaz, burada sıraya girer; dakikalık zamanlayıcı (CLI) her isteği ayrı süreçte kesin
 * süre sınırıyla çalıştırır. Ekran sırada / çalışıyor / sonuç gösterir.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = 'pms_fidelio_sync_requests';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('kind', 20);                          // batch / trial / test / estimate / balances / live
                $t->string('entity', 20)->nullable();            // batch / estimate: profiles / reservations
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('status', 10)->default('queued');     // queued / running / done / failed / expired
                $t->text('result')->nullable();                  // JSON özet
                $t->string('error', 500)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
            });
        }
        MigrationSteps::index($table, 'pms_fidelio_sync_requests_property_id_status_index',
            fn (Blueprint $t) => $t->index(['property_id', 'status'], 'pms_fidelio_sync_requests_property_id_status_index'));
        MigrationSteps::foreign($table, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties')->cascadeOnDelete());
        MigrationSteps::foreign($table, ['user_id'], fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('pms_users')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_fidelio_sync_requests');
    }
};
