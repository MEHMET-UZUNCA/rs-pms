<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Yarım parti izi (pms_fidelio_sync_cursors.pending) text (64 KB) açılmış kurulumlarda mediumText olur: en büyük partide (5000 kayıt)
 * kimlik listeleri sığmıyor, parti yazılmadan 1406 ile duruyordu. Yeniden çalıştırılabilir; SQLite'ta text sınırsızdır, dokunulmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && Schema::getColumnType('pms_fidelio_sync_cursors', 'pending') !== 'mediumtext') {
            Schema::table('pms_fidelio_sync_cursors', fn (Blueprint $t) => $t->mediumText('pending')->nullable()->change());
        }
    }

    /** Daraltılmaz: dolu iz sığmayabilir. Sütunu 2026_12_28_180000 düşürür. */
    public function down(): void {}
};
