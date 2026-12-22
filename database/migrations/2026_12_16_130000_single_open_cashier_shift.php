<?php

use App\Domain\Cashiering\Services\CashierService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-66: kasiyer başına tek açık vardiya. Açık vardiyada kasiyer numarasını taşıyan üretilmiş sütun (kapalıda NULL) tekil indekslidir.
 * Var olan çift açık vardiyalarda en yenisi açık kalır (CashierService::openShift zaten onu kullanıyordu). Eskiler yerinde, normal
 * kapanış gibi kendi sistem toplamlarıyla kapatılır (sayılan = sistem, fark 0, kapatan boş, not "HATA-66 otomatik kapanış").
 * HATA-78: kayıtlar taşınmaz — pms_postings tetikleyicisi cashier_shift_id değişikliğini yasaklar; mali kayıt yerinde kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('pms_cashier_shifts')->where('status', 'open')->groupBy('cashier_id')->havingRaw('COUNT(*) > 1')->pluck('cashier_id');
        foreach ($dupes as $cashierId) {
            $older = DB::table('pms_cashier_shifts')->where('cashier_id', $cashierId)->where('status', 'open')->orderByDesc('id')->get()->slice(1);
            foreach ($older as $shift) {
                DB::transaction(function () use ($shift) {
                    foreach (app(CashierService::class)->totals($shift) as $t) {
                        DB::table('pms_cashier_shift_totals')->updateOrInsert(
                            ['shift_id' => $shift->id, 'transaction_code_id' => $t->transaction_code_id, 'currency_code' => $t->currency_code],
                            ['system_amount' => $t->system_amount, 'counted_amount' => $t->system_amount, 'difference' => 0]);
                    }
                    DB::table('pms_cashier_shifts')->where('id', $shift->id)->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => null,
                        'notes' => trim(($shift->notes ? $shift->notes.' · ' : '').'HATA-66 otomatik kapanış (çift açık vardiya)'), 'updated_at' => now()]);
                });
            }
        }

        // Denetim 10: MariaDB DDL'i geri almaz; yarıda kalan göç yeniden çalıştırılınca var olan adım atlanır
        if (! Schema::hasColumn('pms_cashier_shifts', 'open_cashier_id')) {
            DB::statement("ALTER TABLE pms_cashier_shifts ADD COLUMN open_cashier_id BIGINT GENERATED ALWAYS AS (CASE WHEN status = 'open' THEN cashier_id END) VIRTUAL");
        }
        if (! Schema::hasIndex('pms_cashier_shifts', 'pms_cashier_shifts_open_cashier_unique')) {
            DB::statement('CREATE UNIQUE INDEX pms_cashier_shifts_open_cashier_unique ON pms_cashier_shifts (open_cashier_id)');
        }
    }
    public function down(): void
    {
        DB::statement(DB::getDriverName() === 'sqlite' ? 'DROP INDEX pms_cashier_shifts_open_cashier_unique'
            : 'DROP INDEX pms_cashier_shifts_open_cashier_unique ON pms_cashier_shifts');
        DB::statement('ALTER TABLE pms_cashier_shifts DROP COLUMN open_cashier_id');
    }
};
