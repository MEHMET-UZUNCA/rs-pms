<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B5 — Inspected için kontrol listesi şablonları:
 *  - pms_checklist_templates (P6, key = inspection): şablon oda tipine özel ya da genel; kod ve sıra eklendi. pms_checklist_steps: sıralı
 *    adımlar (title; is_blocking = zorunlu).
 *  - pms_room_inspections: yapılan kontrol; adımlar metniyle birlikte saklanır (şablon sonradan değişse de geçmiş okunur).
 * Kontrol listesinin zorunlu olup olmadığı Rezervasyon seçeneklerinde (inspection_checklist; Varsayılan (Suite8): isteğe bağlı).
 */
return new class extends Migration
{
    public function up(): void
    {
        // P6 kontrol listesi tabloları (2026_11_25_130000) Inspected için kullanılır: key = inspection; adım title, zorunlu = is_blocking
        Schema::table('pms_checklist_templates', function (Blueprint $table) {
            $table->string('code', 10)->nullable()->after('key');
            $table->foreignId('room_type_id')->nullable()->after('department')->constrained('pms_room_types')->nullOnDelete();   // boş = bütün oda tipleri
            $table->unsignedSmallInteger('sort')->default(0)->after('is_active');
        });

        Schema::create('pms_room_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->foreignId('room_id')->constrained('pms_rooms');
            $table->foreignId('template_id')->nullable()->constrained('pms_checklist_templates')->nullOnDelete();
            $table->date('business_date');
            $table->json('results');                            // [{text, required, ok}]
            $table->boolean('passed');
            $table->string('note', 500)->nullable();
            $table->foreignId('inspected_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['room_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_room_inspections');
        Schema::table('pms_checklist_templates', function (Blueprint $table) {
            $table->dropForeign(['room_type_id']);
            $table->dropColumn(['code', 'room_type_id', 'sort']);
        });
    }
};
