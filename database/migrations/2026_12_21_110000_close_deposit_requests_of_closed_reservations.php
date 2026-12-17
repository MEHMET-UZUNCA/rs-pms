<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HATA-96: 2026_12_20_130000 (HATA-87) yeniden hesaplaması kapanmış rezervasyonun talebini yeniden "pending" yapabiliyordu (ör. iptal
 * edilmiş rezervasyonda deposit_required 9.500, vade 18.01.2027). İptal / no-show / çıkış yapmış rezervasyonların bekleyen talepleri
 * DepositPolicyService::cancelPending ile aynı sonuca getirilir: ödenen kısmı olan talep o tutarla "paid", olmayan "cancelled". Ödenmiş
 * (paid) talepler değişmez. Rezervasyonun depozito kalanı 0, vadesi boş olur. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        $closed = DB::table('pms_reservations')->whereIn('status', ['cancelled', 'no_show', 'checked_out'])->select('id');
        $pending = fn () => DB::table('pms_deposit_requests')->where('status', 'pending')->whereIn('reservation_id', $closed);
        $pending()->where('paid_amount', '>', 0)->update(['status' => 'paid', 'amount' => DB::raw('paid_amount'), 'updated_at' => now()]);
        $pending()->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('pms_reservations')->whereIn('status', ['cancelled', 'no_show', 'checked_out'])
            ->where(fn ($q) => $q->where('deposit_required', '<>', 0)->orWhereNotNull('deposit_due_date'))
            ->update(['deposit_required' => 0, 'deposit_due_date' => null]);
    }

    public function down(): void {}
};
