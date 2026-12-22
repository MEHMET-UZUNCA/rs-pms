<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eski PMS ham kaydı (App\Domain\Migration\LegacyRawRecords): kayıt başına Fidelio'dan okunan bütün satır, düz JSON. Profil ve
 * rezervasyon aynı tabloyu kullanır (entity). Yarıda kalırsa yeniden çalıştırma kaldığı yerden sürer.
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_raw_records';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('legacy_system', 20);
                $t->string('entity', 20);
                $t->string('legacy_id', 50);
                $t->longText('data');
                $t->timestamp('read_at')->nullable();
            });
        }
        MigrationSteps::index(self::TABLE, 'pms_legacy_raw_records_key_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'legacy_system', 'entity', 'legacy_id'], 'pms_legacy_raw_records_key_unique'));
        MigrationSteps::foreign(self::TABLE, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties'));
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
