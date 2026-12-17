<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-19/1: depozito politikasından kendiliğinden açılan depozito talepleri hangi kuraldan geldiğini taşır. Fiyat kodu ya da tarih
 * değişince yalnız bu taleplerden bekleyenler yeniden hesaplanır; elle açılan (kuralı boş) ve ödenmiş talebe dokunulmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_deposit_requests', 'deposit_rule_id')) {
            Schema::table('pms_deposit_requests', function (Blueprint $table) {
                $table->foreignId('deposit_rule_id')->nullable()->after('reservation_id')->constrained('pms_deposit_policy_rules')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_deposit_requests', 'deposit_rule_id')) {
            Schema::table('pms_deposit_requests', function (Blueprint $table) {
                $table->dropConstrainedForeignId('deposit_rule_id');
            });
        }
    }
};
