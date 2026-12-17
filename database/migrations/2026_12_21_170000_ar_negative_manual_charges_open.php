<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Elle girilen eksi cari borç (alacak düzeltmesi) "paid" durumuyla yazılıyordu: bakiye ve yaşlandırma onu saymıyor, ekstre sayıyordu.
 * Bu satırlar açık duruma alınır (ArService::manualCharge artık açık yazar).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pms_ar_invoices')->whereNull('invoice_id')->whereNull('folio_id')->where('status', 'paid')->where('amount', '<', 0)
            ->whereColumn('open_amount', 'amount')->update(['status' => 'open']);
    }

    public function down(): void
    {
        // veri düzeltmesi: geri alınmaz
    }
};
