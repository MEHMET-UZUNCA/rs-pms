<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio Lost & Found → Action Categories (CLA, SEA, FAT … ; kayıp / bulunan / eşleşmiş eşyada) ve Groups (saklama günü).
 * Gruplar Fidelio listesine döner (Underwear … Other, 180 gün); önceki başlangıç grupları kullanılmamışsa silinir, kullanılmışsa pasif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_lost_found_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('code', 10);
            $table->string('name', 100);
            $table->boolean('for_lost')->default(false);
            $table->boolean('for_found')->default(false);
            $table->boolean('for_both')->default(false);     // Fidelio "Lost & Found": eşleşmiş eşya (misafire bildirme, gönderme)
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['property_id', 'code']);
        });
        Schema::table('pms_reason_codes', function (Blueprint $table) {
            $table->unsignedSmallInteger('keep_days')->nullable()->after('requires_note');   // kayıp eşya grubu: saklama günü
        });
        Schema::table('pms_lost_found_actions', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('action')->constrained('pms_lost_found_categories')->nullOnDelete();
        });

        $old = DB::table('pms_reason_codes')->where('category', 'lost_found_group')
            ->whereIn('code', ['ELEC', 'JEWEL', 'CLOTH', 'DOC', 'MONEY', 'KEY', 'BAG', 'GLASS', 'OTHER'])->get(['id']);
        foreach ($old as $row) {
            DB::table('pms_lost_found')->where('group_id', $row->id)->exists()
                ? DB::table('pms_reason_codes')->where('id', $row->id)->update(['is_active' => false])
                : DB::table('pms_reason_codes')->where('id', $row->id)->delete();
        }
    }

    public function down(): void
    {
        Schema::table('pms_lost_found_actions', fn (Blueprint $table) => $table->dropConstrainedForeignId('category_id'));
        Schema::table('pms_reason_codes', fn (Blueprint $table) => $table->dropColumn('keep_days'));
        Schema::dropIfExists('pms_lost_found_categories');
    }
};
