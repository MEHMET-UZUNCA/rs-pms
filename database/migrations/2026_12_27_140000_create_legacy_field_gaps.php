<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veri farkı raporu (docs/06 §6.8): Fidelio'da dolu olup RS PMS'te bir alana yazılmayan kolonlar ve değer düzeyindeki kayıplar
 * (kesilen, tanınmayan kod, çözülemeyen, çok değerli). Ham değerler kayıt başına pms_legacy_extras'ta durur; sonradan alan açılırsa
 * pms:legacy-promote ile taşınır.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Her adım ayrı denetlenir: tablo, benzersiz dizin, yabancı anahtar (dizin önce: anahtar onu kullanır)
        if (! Schema::hasTable('pms_legacy_field_gaps')) {
            Schema::create('pms_legacy_field_gaps', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('property_id');
                $table->string('entity', 20);
                $table->string('view_name', 60);
                $table->string('column_name', 60);
                $table->string('kind', 20);
                $table->unsignedBigInteger('non_empty')->default(0);
                $table->unsignedInteger('max_length')->default(0);
                $table->json('examples')->nullable();
                $table->string('decision', 10)->nullable();   // open (alan açılsın) · ignore (gerek yok)
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
            });
        }
        MigrationSteps::index('pms_legacy_field_gaps', 'pms_legacy_field_gaps_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'entity', 'view_name', 'column_name', 'kind'], 'pms_legacy_field_gaps_unique'));
        MigrationSteps::foreign('pms_legacy_field_gaps', ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties')->cascadeOnDelete());

        if (! Schema::hasTable('pms_legacy_extras')) {
            Schema::create('pms_legacy_extras', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('property_id');
                $table->string('entity', 20);
                $table->string('legacy_id', 50);
                $table->json('data');     // kolon → ham değer (yazılmayan ya da kayıplı)
                $table->json('issues');   // ["KOLON|tür", ...]: yeniden aktarımda sayaç farkı buradan bulunur (çift sayım yok)
                $table->timestamp('updated_at')->nullable();
            });
        }
        MigrationSteps::index('pms_legacy_extras', 'pms_legacy_extras_property_id_entity_legacy_id_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'entity', 'legacy_id'], 'pms_legacy_extras_property_id_entity_legacy_id_unique'));
        MigrationSteps::foreign('pms_legacy_extras', ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_extras');
        Schema::dropIfExists('pms_legacy_field_gaps');
    }
};
