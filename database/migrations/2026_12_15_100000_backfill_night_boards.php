<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Multiboard: pansiyonu boş (NULL) geceler — Fidelio aktarımı package_id yazmıyordu (HATA-7) — gecenin fiyat kodunun pansiyonuyla doldurulur.
 * Yalnız boş olanlar; tekrar çalışması bir şey değiştirmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pms_reservation_nights')->whereNull('package_id')->whereNotNull('rate_code_id')
            ->update(['package_id' => DB::raw('(SELECT rc.package_id FROM pms_rate_codes rc WHERE rc.id = pms_reservation_nights.rate_code_id)')]);
    }

    public function down(): void {}
};
