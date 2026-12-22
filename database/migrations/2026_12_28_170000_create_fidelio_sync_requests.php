<?php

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
        Schema::create('pms_fidelio_sync_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties')->cascadeOnDelete();
            $table->string('kind', 20);                          // batch / trial / test / estimate / balances / live
            $table->string('entity', 20)->nullable();            // batch / estimate: profiles / reservations
            $table->foreignId('user_id')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->string('status', 10)->default('queued');     // queued / running / done / failed
            $table->text('result')->nullable();                  // JSON özet
            $table->string('error', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->index(['property_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_fidelio_sync_requests');
    }
};
