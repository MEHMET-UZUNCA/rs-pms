<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Defter bakiyeleri (misafir, depozito, cari) geçmiş günler için bir kez yeniden hesaplanır: eski gece kapanışı yalnız misafir defterini
 * yazıyordu ve ilk gece açılışı 0 alıyordu (Fidelio devir bakiyesi varsa eksik). `pms:ledger-backfill --overwrite` çağrılır; boş veritabanında
 * (kayıt yoksa) hiçbir şey yapmaz. İlerleme log'a yazılır. Geri alınmaz (bakiyeler yeniden hesaplanabilir bilgidir).
 */
return new class extends Migration
{
    public function up(): void
    {
        $hasData = DB::table('pms_postings')->exists() || DB::table('pms_ar_invoices')->exists() || DB::table('pms_ar_payments')->exists();
        if (! $hasData) {
            return;
        }
        Log::info('Migration: defter bakiyeleri yeniden hesaplanıyor (pms:ledger-backfill --overwrite)');
        Artisan::call('pms:ledger-backfill', ['--overwrite' => true]);
        Log::info('Migration: defter bakiyeleri bitti. '.trim(Artisan::output()));
    }

    public function down(): void
    {
        // no-op
    }
};
