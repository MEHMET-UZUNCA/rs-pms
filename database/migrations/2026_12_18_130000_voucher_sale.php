<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 5: hediye çeki satışı. Türe satış (yükümlülük) kodu; çeke ücretsiz işareti ve satışın passer-by folyosu / kaydı. Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_voucher_types', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_voucher_types', 'sale_transaction_code_id')) {
                $table->foreignId('sale_transaction_code_id')->nullable()->constrained('pms_transaction_codes');   // boşsa 907 Voucher sold
            }
        });
        Schema::table('pms_vouchers', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_vouchers', 'is_complimentary')) {
                $table->boolean('is_complimentary')->default(false);
                $table->foreignId('sale_folio_id')->nullable()->constrained('pms_folios');
                $table->foreignId('sale_posting_id')->nullable()->constrained('pms_postings');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_folio_id');
            $table->dropConstrainedForeignId('sale_posting_id');
            $table->dropColumn('is_complimentary');
        });
        Schema::table('pms_voucher_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_transaction_code_id');
        });
    }
};
