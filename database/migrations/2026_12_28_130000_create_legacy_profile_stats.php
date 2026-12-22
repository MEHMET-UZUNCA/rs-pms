<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio konaklama özeti kaynak profil başına (docs/06): pms_profile_stats, kalan profil için kendisine birleşen bütün kaynakların
 * toplamıdır. RS PMS'te birleştirilmiş profili yeniden aktarmak toplamı değiştirmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_legacy_profile_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->unique()->constrained('pms_profiles')->cascadeOnDelete();   // Fidelio profiline karşılık gelen (birleşmiş olabilir)
            $table->unsignedInteger('stays')->default(0);
            $table->unsignedInteger('nights')->default(0);
            $table->date('first_stay_date')->nullable();
            $table->date('last_stay_date')->nullable();
            $table->decimal('room_revenue', 14, 2)->default(0);
            $table->decimal('other_revenue', 14, 2)->default(0);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_profile_stats');
    }
};
