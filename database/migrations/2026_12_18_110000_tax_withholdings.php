<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 5: stopaj (vergi kesintisi). Müşteri (kamu / firma) cari faturayı öderken bir kısmını stopaj olarak keser ve belgesini sonra
 * gönderir. Cari hesaba varsayılan oran ve esas; stopaj kaydına nakit tahsilat bağı, esas, belge alındı bilgisi eklenir.
 * İlk şemadaki pms_tax_withholdings kullanılmıyordu. Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_ar_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_ar_accounts', 'withholding_rate')) {
                $table->decimal('withholding_rate', 5, 2)->nullable();
                $table->string('withholding_basis', 10)->default('net');   // net / tax / gross
            }
        });
        Schema::table('pms_tax_withholdings', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_tax_withholdings', 'cash_payment_id')) {
                $table->foreignId('cash_payment_id')->nullable()->constrained('pms_ar_payments');   // stopajla birlikte alınan tahsilat
                $table->string('basis', 10)->nullable();
                $table->decimal('base_amount', 14, 2)->nullable();
                $table->date('certificate_date')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('received_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_tax_withholdings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_payment_id');
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['basis', 'base_amount', 'certificate_date', 'received_at']);
        });
        Schema::table('pms_ar_accounts', function (Blueprint $table) {
            $table->dropColumn(['withholding_rate', 'withholding_basis']);
        });
    }
};
