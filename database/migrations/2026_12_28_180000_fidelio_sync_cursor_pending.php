<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Yarım kalan partinin izi (inceleme A8): dilimli yazımda parti yarıda kalırsa önceki dilimler kalır. Yazmadan önce partinin kimlikleri
 * ve bunlardan RS PMS'te zaten olanlar burada tutulur; yeniden çalıştırmada yarım partinin açtığı kayıtlar "yeni" sayılır, "güncellenen"
 * sayacı şişmez. mediumText: en büyük partide (5000) iki kimlik listesi 64 KB'ı aşar.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fidelio_sync_cursors', ['pending' => fn (Blueprint $t) => $t->mediumText('pending')->nullable()]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fidelio_sync_cursors', ['pending']);
    }
};
