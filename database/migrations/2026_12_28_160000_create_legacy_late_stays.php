<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio istatistik kesiminden (stats_cutoff) sonra ayrılmış, RS PMS'e rezervasyon olarak gelmemiş konaklamalar (docs/06, inceleme Y8):
 * profil özeti kesimden önce ayrılanları sayar, rezervasyon geçişi kesimden sonrakileri getirir; arada Fidelio'da çıkış yapmış misafir
 * ne kaybolur ne çift sayılır. Kaynak profil başına, rezervasyon başına bir satır (yeniden aktarım aynı satırı günceller).
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = 'pms_legacy_late_stays';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->unsignedBigInteger('profile_id');   // Fidelio profiline karşılık gelen (birleşmiş olabilir)
                $t->string('reservation_legacy_id', 50);
                $t->unsignedInteger('nights')->default(0);
                $t->date('arrival_date')->nullable();
                $t->date('departure_date')->nullable();
                $t->decimal('room_revenue', 14, 2)->default(0);
                $t->decimal('other_revenue', 14, 2)->default(0);
                $t->timestamp('updated_at')->nullable();
            });
        }
        MigrationSteps::index($table, 'pms_legacy_late_stays_property_id_reservation_legacy_id_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'reservation_legacy_id'], 'pms_legacy_late_stays_property_id_reservation_legacy_id_unique'));
        MigrationSteps::index($table, 'pms_legacy_late_stays_profile_id_index', fn (Blueprint $t) => $t->index('profile_id', 'pms_legacy_late_stays_profile_id_index'));
        MigrationSteps::foreign($table, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties')->cascadeOnDelete());
        MigrationSteps::foreign($table, ['profile_id'], fn (Blueprint $t) => $t->foreign('profile_id')->references('id')->on('pms_profiles')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_late_stays');
    }
};
