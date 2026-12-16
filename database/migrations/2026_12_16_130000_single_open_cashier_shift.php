<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-66: kasiyer başına tek açık vardiya. Açık vardiyada kasiyer numarasını taşıyan üretilmiş sütun (kapalıda NULL) tekil indekslidir.
 * Var olan çift açık vardiyalarda en yenisi açık kalır (CashierService::openShift zaten onu kullanıyordu); eskilerin kayıtları en yeniye
 * taşınır ve eskiler not düşülerek kapatılır — kayıtlar hiçbir kasada kaybolmaz.
 */
return new class extends Migration
{
    /** Vardiyaya bağlı sütunlar (tablo => sütunlar) */
    private const REFS = [
        'pms_postings' => ['cashier_shift_id'],
        'pms_ar_payments' => ['cashier_shift_id'],
        'pms_currency_exchanges' => ['cashier_shift_id'],
        'pms_security_deposit_movements' => ['cashier_shift_id'],
        'pms_cash_transfers' => ['from_shift_id', 'to_shift_id', 'return_shift_id'],
    ];

    public function up(): void
    {
        $dupes = DB::table('pms_cashier_shifts')->where('status', 'open')->groupBy('cashier_id')->havingRaw('COUNT(*) > 1')->pluck('cashier_id');
        foreach ($dupes as $cashierId) {
            $ids = DB::table('pms_cashier_shifts')->where('cashier_id', $cashierId)->where('status', 'open')->orderByDesc('id')->pluck('id')->all();
            $keep = array_shift($ids);
            foreach (self::REFS as $table => $columns) {
                foreach ($columns as $column) {
                    if (Schema::hasColumn($table, $column)) {
                        DB::table($table)->whereIn($column, $ids)->update([$column => $keep]);
                    }
                }
            }
            DB::table('pms_cashier_shifts')->whereIn('id', $ids)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now(),
                'notes' => 'HATA-66: çift açık vardiya, kayıtlar #'.$keep.' vardiyasına taşındı']);
        }

        DB::statement("ALTER TABLE pms_cashier_shifts ADD COLUMN open_cashier_id BIGINT GENERATED ALWAYS AS (CASE WHEN status = 'open' THEN cashier_id END) VIRTUAL");
        DB::statement('CREATE UNIQUE INDEX pms_cashier_shifts_open_cashier_unique ON pms_cashier_shifts (open_cashier_id)');
    }

    public function down(): void
    {
        DB::statement(DB::getDriverName() === 'sqlite' ? 'DROP INDEX pms_cashier_shifts_open_cashier_unique'
            : 'DROP INDEX pms_cashier_shifts_open_cashier_unique ON pms_cashier_shifts');
        DB::statement('ALTER TABLE pms_cashier_shifts DROP COLUMN open_cashier_id');
    }
};
