<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yarım kalan partinin izi (inceleme A8): dilimli yazımda parti yarıda kalırsa önceki dilimler kalır. Yazmadan önce partinin kimlikleri
 * ve bunlardan RS PMS'te zaten olanlar burada tutulur; yeniden çalıştırmada yarım partinin açtığı kayıtlar "yeni" sayılır, "güncellenen"
 * sayacı şişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->text('pending')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn('pending');
        });
    }
};
