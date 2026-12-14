<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simphony iade / iptal çeklerinde kişi sayısı eksi gelir (IFC8 logu: Covers -2). Sütun işaretsiz olduğu için MariaDB kaydı reddediyor,
 * IFC8 içe aktarımı o çekte takılıp kalıyor ve doğrudan bağlantı "PMS hatasi" dönüyordu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_pos_postings', function (Blueprint $table) {
            $table->smallInteger('covers')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('pms_pos_postings', function (Blueprint $table) {
            $table->unsignedSmallInteger('covers')->nullable()->change();
        });
    }
};
