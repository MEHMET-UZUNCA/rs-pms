<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 5: hediye çeki / voucher (Suite8 Voucher Management). İlk şemadaki pms_voucher_types / pms_vouchers kullanılmıyordu; tür için etkinlik,
 * varsayılan tutar ve geçerlilik günü, çek için alıcı, not, kullanım (tutar, zaman, kullanıcı) ve iptal alanları eklenir. Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_voucher_types', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_voucher_types', 'is_active')) {
                $table->boolean('is_active')->default(true);
                $table->decimal('default_amount', 14, 2)->nullable();
                $table->unsignedSmallInteger('valid_days')->nullable();   // satıştan itibaren geçerlilik
            }
        });
        Schema::table('pms_vouchers', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_vouchers', 'issued_to_name')) {
                $table->string('issued_to_name', 150)->nullable();
                $table->string('note', 500)->nullable();
                $table->foreignId('issued_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->decimal('used_amount', 14, 2)->nullable();
                $table->timestamp('used_at')->nullable();
                $table->foreignId('used_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->string('cancel_reason', 200)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('issued_by');
            $table->dropConstrainedForeignId('used_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['issued_to_name', 'note', 'used_amount', 'used_at', 'cancelled_at', 'cancel_reason']);
        });
        Schema::table('pms_voucher_types', function (Blueprint $table) {
            $table->dropColumn(['is_active', 'default_amount', 'valid_days']);
        });
    }
};
