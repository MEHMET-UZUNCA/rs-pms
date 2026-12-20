<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio veri aktarımı (docs/06-fidelio-gecis.md §6.6): yarım aylık dilim planı (pms_fidelio_sync_chunks, eskiden yeniye, sınırsız
 * SELECT) yerine varlık başına imleç. Her parti en çok N kayıt, yeniden eskiye (anahtar + kimlik, Oracle ROWNUM ile). Canlı aktarım
 * henüz yapılmadı; dilim durumu imlece çevrilemez (yön ters), aktarım yeniden okunursa güncellenir (çift kayıt olmaz). Eski tablo kaldırılır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('entity', 20);                              // profiles / reservations / postings
            $table->string('status', 10)->default('stopped');          // stopped / active / running / paused (3 hata) / done
            $table->string('direction', 10)->default('desc');          // yeniden eskiye (Varsayılan)
            $table->string('phase', 12)->nullable();                   // profiles: dated → undated · reservations: in_house → keyed
            $table->string('last_key', 19)->nullable();                // son okunan sıralama anahtarı (Y-m-d H:i:s)
            $table->string('last_id', 30)->nullable();                 // eşit anahtarda kimlik
            // Ayarlar (ekrandan)
            $table->unsignedSmallInteger('batch_size')->default(100);
            $table->unsignedSmallInteger('every_minutes')->default(10);
            $table->date('stop_at')->nullable();                       // bu tarihten eskiye inilmez (boş = hepsi)
            $table->string('quiet_from', 5)->nullable();               // yalnız bu saatler arasında (ör. 22:00–07:00)
            $table->string('quiet_to', 5)->nullable();
            $table->unsignedSmallInteger('slow_seconds')->default(60); // daha uzun süren partide parti küçülür
            // Sayaçlar ve son parti
            $table->unsignedInteger('batches')->default(0);
            $table->unsignedInteger('processed')->default(0);          // okunan kayıt (rezervasyon başına bir)
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedBigInteger('duration_ms_total')->default(0);
            $table->unsignedInteger('last_rows')->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('running_since')->nullable();
            $table->unsignedTinyInteger('failures_in_row')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->string('last_note', 300)->nullable();              // ör. "parti 100 → 50 (yavaş)"
            $table->unsignedBigInteger('last_batch_id')->nullable();   // pms_legacy_import_batches (satır hataları orada)
            $table->text('details')->nullable();                       // son partinin ayrıntısı (JSON)
            $table->unsignedBigInteger('estimated_total')->nullable(); // istekle sayılır, saklanır (her partide COUNT yok)
            $table->timestamp('estimated_at')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'entity']);
        });
        Schema::dropIfExists('pms_fidelio_sync_chunks');
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_fidelio_sync_cursors');
        // Eski dilim tablosu boş olarak geri gelir (önceki göçlerin geri alınabilmesi için; durum taşınmamıştı)
        if (! Schema::hasTable('pms_fidelio_sync_chunks')) {
            Schema::create('pms_fidelio_sync_chunks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->string('entity', 20);
                $table->unsignedSmallInteger('sort');
                $table->date('period_from')->nullable();
                $table->date('period_to')->nullable();
                $table->string('status', 10)->default('pending');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->unsignedInteger('read')->default(0);
                $table->unsignedInteger('created')->default(0);
                $table->unsignedInteger('updated')->default(0);
                $table->unsignedInteger('failed')->default(0);
                $table->unsignedBigInteger('batch_id')->nullable();
                $table->json('details')->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->unique(['property_id', 'entity', 'sort']);
            });
        }
    }
};
