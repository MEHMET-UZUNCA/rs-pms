<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio'dan gelen ama RS PMS'te olmayan kodlar (fiyat, kaynak, pazar, VIP, oda tipi, kanal, para birimi …): aktarım görür, Geçiş Merkezi
 * listeler; fiyat / kaynak / pazar / VIP "Tanımı aç" ile Fidelio açıklamasıyla açılır (oda tipi elle). Açılan tanım satırında
 * legacy_opened_at ("Fidelio'dan açıldı" işareti); açan, açılış zamanı ve açılan kayıt burada.
 * Yeniden çalıştırılabilir (her tablo / sütun ayrı adım).
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_missing_codes';

    /** "Fidelio'dan açıldı" işareti taşıyan tanım tabloları */
    private const OPENED = ['pms_rate_codes', 'pms_source_codes', 'pms_market_segments', 'pms_vip_levels'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->id();
                $t->foreignId('property_id')->constrained('pms_properties');
                $t->string('legacy_system', 20);
                $t->string('kind', 30);                     // rate_codes / source_codes / market_segments / vip_levels / room_types / currencies …
                $t->string('code', 50);                     // Fidelio'daki kod (olduğu gibi)
                $t->string('description', 120)->nullable(); // Fidelio açıklaması (varsa)
                $t->char('currency_code', 3)->nullable();   // fiyat kodu: görüldüğü rezervasyonun para birimi (açılınca kodun para birimi)
                $t->unsignedInteger('occurrences')->default(0);
                $t->timestamp('first_seen_at')->nullable();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamp('opened_at')->nullable();
                $t->foreignId('opened_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $t->unsignedBigInteger('opened_record_id')->nullable();
                $t->timestamps();
                $t->unique(['property_id', 'legacy_system', 'kind', 'code'], 'pms_legacy_missing_codes_unique');
            });
        }
        foreach (self::OPENED as $table) {
            MigrationSteps::addColumns($table, ['legacy_opened_at' => fn (Blueprint $t) => $t->timestamp('legacy_opened_at')->nullable()]);
        }
    }

    public function down(): void
    {
        foreach (self::OPENED as $table) {
            MigrationSteps::dropColumns($table, ['legacy_opened_at']);
        }
        Schema::dropIfExists(self::TABLE);
    }
};
