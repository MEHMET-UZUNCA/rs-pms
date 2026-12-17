<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suite8 "folio currency": fatura dövizde basılabilir. Tutarlar otel para biriminde kalır (muhasebe, A/R, KDV); fatura basım dövizini ve
 * kesildiği günün kurunu saklar, basımda döviz karşılıkları ve kur yazılır. Kur sonradan değişse de fatura kendi kuruyla basılır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_invoices', 'print_currency_code')) {
                $table->char('print_currency_code', 3)->nullable();
                $table->decimal('print_exchange_rate', 18, 8)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_invoices', function (Blueprint $table) {
            $table->dropColumn(['print_currency_code', 'print_exchange_rate']);
        });
    }
};
