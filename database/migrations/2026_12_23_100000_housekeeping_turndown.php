<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turndown (Suite8 Housekeeping → Turndown): misafir profilinde ve rezervasyonda "akşam yatak hazırlığı istiyor" işareti,
 * iş gününe göre yapıldı / reddetti kaydı (oda başına gece bir kez).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_profiles', function (Blueprint $t) {
            $t->boolean('wants_turndown')->default(false);
        });
        Schema::table('pms_reservations', function (Blueprint $t) {
            $t->boolean('wants_turndown')->default(false);
        });
        Schema::create('pms_turndowns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id')->constrained('pms_properties');
            $t->date('business_date');
            $t->foreignId('reservation_id')->constrained('pms_reservations')->cascadeOnDelete();
            $t->foreignId('room_id')->constrained('pms_rooms');
            $t->string('status', 10);   // done / refused
            $t->foreignId('user_id')->nullable()->constrained('pms_users')->nullOnDelete();
            $t->timestamp('marked_at');
            $t->timestamps();
            $t->unique(['reservation_id', 'business_date']);
            $t->index(['property_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_turndowns');
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropColumn('wants_turndown'));
        Schema::table('pms_profiles', fn (Blueprint $t) => $t->dropColumn('wants_turndown'));
    }
};
