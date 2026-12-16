<?php

use App\Domain\Reservations\Services\ReservationOptionsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-55: güvence depozitosu kesintisinde gelir kaydının yanında aynı tutarda "depozitodan mahsup" alacağı (varsayılan 905, ödeme tipi)
 * yazılır; hareket iki kaydı da tutar ve ters kayıtla birlikte geri alınır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_security_deposit_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('applied_posting_id')->nullable()->after('posting_id')->index();   // kesintinin mahsup (alacak) kaydı
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('pms_users')->nullOnDelete();
        });
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            ReservationOptionsService::ensureDepositAppliedCode((int) $propertyId);
        }
    }

    public function down(): void
    {
        Schema::table('pms_security_deposit_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropIndex(['applied_posting_id']);
            $table->dropColumn(['applied_posting_id', 'reversed_at']);
        });
    }
};
