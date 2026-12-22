<?php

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
        Schema::create('pms_legacy_late_stays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties')->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained('pms_profiles')->cascadeOnDelete();   // Fidelio profiline karşılık gelen (birleşmiş olabilir)
            $table->string('reservation_legacy_id', 50);
            $table->unsignedInteger('nights')->default(0);
            $table->date('arrival_date')->nullable();
            $table->date('departure_date')->nullable();
            $table->decimal('room_revenue', 14, 2)->default(0);
            $table->decimal('other_revenue', 14, 2)->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['property_id', 'reservation_legacy_id']);
            $table->index('profile_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_late_stays');
    }
};
