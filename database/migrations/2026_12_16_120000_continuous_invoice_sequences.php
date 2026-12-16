<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SORU-10 (otel kararı): fatura numaraları kesintisiz, yıl başında sıfırlanmaz. Fatura / iade faturası serilerinde reset_yearly kapatılır;
 * sayaç kesilmiş en büyük numaradan devam eder (var olan numaralar değişmez).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_number_sequences')->whereIn('type', ['invoice', 'credit_note'])->get() as $seq) {
            $prefix = (string) ($seq->prefix ?? '');
            $max = 0;
            $numbers = DB::table('pms_invoices')->where('property_id', $seq->property_id)->where('type', $seq->type)->pluck('invoice_number');
            foreach ($numbers as $n) {
                $n = (string) $n;
                if ($prefix !== '' && ! str_starts_with($n, $prefix)) {
                    continue;
                }
                $digits = substr($n, strlen($prefix));
                if ($digits !== '' && ctype_digit($digits)) {
                    $max = max($max, (int) $digits);
                }
            }
            DB::table('pms_number_sequences')->where('id', $seq->id)->update([
                'reset_yearly' => false, 'next_number' => max((int) $seq->next_number, $max + 1),
            ]);
        }
    }

    public function down(): void
    {
        // Geri alınmaz: sıfırlama ayarı elle verilmişti; sayaç geri çekilirse numara tekrarlanır.
    }
};
