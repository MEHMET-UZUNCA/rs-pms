<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 5: acenta komisyonu (Suite8 Travel Agent Commission). İlk şemadaki pms_commission_codes / _rules / pms_commissions
 * kullanılmıyordu; hesap ve onay için eksik alanlar eklenir:
 *  - kod: etkin;
 *  - komisyon satırı: kural (yüzde / gece başı tutar), esas, gece sayısı, elle değiştirildi mi, onay ve ödeme bilgisi.
 * Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_commission_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_commission_codes', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });
        Schema::table('pms_commissions', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_commissions', 'basis')) {
                $table->string('basis', 20)->nullable()->after('commission_code_id');   // room_net / room_gross / total_net / per_night
                $table->decimal('percent', 5, 2)->nullable()->after('basis');
                $table->decimal('amount_per_night', 14, 2)->nullable()->after('percent');
                $table->unsignedSmallInteger('nights')->default(0)->after('amount_per_night');
                $table->decimal('calculated_amount', 14, 2)->default(0)->after('commission_amount');   // elle değişiklikten önceki hesap
                $table->boolean('is_manual')->default(false)->after('calculated_amount');
                $table->foreignId('approved_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->string('paid_reference', 60)->nullable();
                $table->foreignId('paid_by')->nullable()->constrained('pms_users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_commissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn(['basis', 'percent', 'amount_per_night', 'nights', 'calculated_amount', 'is_manual', 'approved_at', 'paid_reference']);
        });
        Schema::table('pms_commission_codes', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
