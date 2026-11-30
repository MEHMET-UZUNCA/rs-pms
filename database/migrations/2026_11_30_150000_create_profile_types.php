<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fidelio CRM → Profile Types: kod, ad (düzenlenir) ve profil ekranındaki türü (kind); sekmeler bu sırayla çıkar. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pms_profile_types')) {
            Schema::create('pms_profile_types', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->string('code', 10);
                $table->string('name', 100);
                $table->string('kind', 20);   // ProfileService::TYPES
                $table->unsignedSmallInteger('sort')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['property_id', 'code']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_profile_types');
    }
};
