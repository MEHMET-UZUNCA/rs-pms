<?php

use App\Support\Database\MigrationSteps;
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
        if (! Schema::hasTable('pms_legacy_profile_stats')) {
            Schema::create('pms_legacy_profile_stats', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('profile_id');   // Fidelio profiline karşılık gelen (birleşmiş olabilir)
                $table->unsignedInteger('stays')->default(0);
                $table->unsignedInteger('nights')->default(0);
                $table->date('first_stay_date')->nullable();
                $table->date('last_stay_date')->nullable();
                $table->decimal('room_revenue', 14, 2)->default(0);
                $table->decimal('other_revenue', 14, 2)->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }
        MigrationSteps::index('pms_legacy_profile_stats', 'pms_legacy_profile_stats_profile_id_unique',
            fn (Blueprint $t) => $t->unique('profile_id', 'pms_legacy_profile_stats_profile_id_unique'));
        MigrationSteps::foreign('pms_legacy_profile_stats', ['profile_id'], fn (Blueprint $t) => $t->foreign('profile_id')->references('id')->on('pms_profiles')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_profile_stats');
    }
};
