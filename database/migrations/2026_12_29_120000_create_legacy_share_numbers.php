<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio paylaşım numarası (SHARENUMBER) → RS PMS paylaşım grubu. Fidelio numarayı konaklamaya değil GECEYE verir (oda-gecesi kimliği;
 * canlı veri 22.12.2026): aynı numarayı taşıyan bütün rezervasyonlar bir gruptur, gruplar partiler arasında da birleşir (docs/06).
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_share_numbers';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('legacy_system', 20);
                $t->unsignedBigInteger('share_number');
                $t->unsignedBigInteger('share_group_id');
            });
        }
        MigrationSteps::index(self::TABLE, 'pms_legacy_share_numbers_key_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'legacy_system', 'share_number'], 'pms_legacy_share_numbers_key_unique'));
        MigrationSteps::index(self::TABLE, 'pms_legacy_share_numbers_group_index',
            fn (Blueprint $t) => $t->index(['property_id', 'share_group_id'], 'pms_legacy_share_numbers_group_index'));
        MigrationSteps::foreign(self::TABLE, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties'));
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
