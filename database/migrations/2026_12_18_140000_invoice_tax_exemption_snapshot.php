<?php

use App\Domain\Cashiering\Services\InvoiceService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-81: vergi muafiyeti notu faturaya kesildiği anda yazılır (kesilmiş mali belge sonradan değişmez). Mevcut faturalar satırların
 * kayıtlarından (pms_invoice_lines.posting_id → pms_postings.tax_exemption_id) doldurulur; iade faturası da aynı satırları taşır.
 * Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_invoices', 'tax_exemptions')) {
            Schema::table('pms_invoices', function (Blueprint $table) {
                $table->text('tax_exemptions')->nullable();             // JSON: [{code, name, invoice_note}]
                $table->string('tax_exemption_number', 60)->nullable();  // fatura alıcısının muafiyet belge no
            });
        }
        $ids = DB::table('pms_invoice_lines as l')->join('pms_postings as p', 'p.id', '=', 'l.posting_id')->whereNotNull('p.tax_exemption_id')
            ->distinct()->pluck('l.invoice_id');
        foreach (DB::table('pms_invoices')->whereIn('id', $ids)->whereNull('tax_exemptions')->get(['id', 'bill_to_profile_id']) as $inv) {
            $postings = DB::table('pms_invoice_lines')->where('invoice_id', $inv->id)->pluck('posting_id')->filter()->all();
            DB::table('pms_invoices')->where('id', $inv->id)->update(InvoiceService::exemptionSnapshot($postings, $inv->bill_to_profile_id));
        }
    }

    public function down(): void
    {
        Schema::table('pms_invoices', function (Blueprint $table) {
            $table->dropColumn(['tax_exemptions', 'tax_exemption_number']);
        });
    }
};
