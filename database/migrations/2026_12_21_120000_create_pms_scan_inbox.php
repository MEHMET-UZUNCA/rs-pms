<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarama kutusu (docs/23): tarayıcının ağ klasörüne bıraktığı kimlik / pasaport taramaları. Dosya storage/app/private/scans altında;
 * eşleşince aynı dosya kimlik kategorisinde ek olur (pms_attachments). Hiçbir tarama silinmez (yoksayılan da kalır).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_scan_inbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('original_name', 190);
            $table->string('file_path', 255);
            $table->char('sha256', 64);
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->timestamp('received_at');
            $table->string('ocr_status', 15)->default('pending');   // pending / ok / invalid / no_mrz / failed / unavailable
            $table->string('ocr_error', 255)->nullable();
            $table->json('mrz')->nullable();
            $table->json('suggestions')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('status', 10)->default('pending');        // pending / linked / ignored
            $table->foreignId('profile_id')->nullable()->constrained('pms_profiles')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('pms_reservations')->nullOnDelete();
            $table->foreignId('attachment_id')->nullable()->constrained('pms_attachments')->nullOnDelete();
            $table->boolean('auto_linked')->default(false);
            $table->foreignId('linked_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'sha256']);
            $table->index(['property_id', 'status', 'received_at']);
            $table->index(['profile_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_scan_inbox');
    }
};
