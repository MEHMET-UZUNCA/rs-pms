<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EKSIK-111: açık alacak (eksi elle borç, eksi şehir hesabı aktarımı) sonraki faturaya uygulanır (Suite8 credit allocation).
 * Dağıtım satırı tahsilattan (ar_payment_id) ya da alacak satırından (credit_ar_invoice_id) gelir; biri dolu olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_ar_allocations', function (Blueprint $table) {
            $table->unsignedBigInteger('ar_payment_id')->nullable()->change();
            $table->foreignId('credit_ar_invoice_id')->nullable()->after('ar_payment_id')->constrained('pms_ar_invoices');
        });
    }

    public function down(): void
    {
        Schema::table('pms_ar_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('credit_ar_invoice_id');
        });
    }
};
