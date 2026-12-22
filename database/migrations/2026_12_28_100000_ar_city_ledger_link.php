<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FD-4: şehir hesabı (City Ledger) ödeme kaydı ile açtığı cari fatura birbirine bağlanır (pms_ar_invoices.posting_id, kayıt başına en çok bir).
 * Yabancı anahtar yok: mali kayıt silinemez. Eski faturalar aynı folyo, iş günü ve tutardaki şehir hesabı kaydına sırayla bağlanır; karşılığı
 * bulunamayan (içe aktarılmış) fatura bağsız kalır.
 *
 * FD-13: bir tahsilat yalnız bir kez ters çevrilir (reversal_of_id tekil). Eskiden iki kez çevrilmiş tahsilat varsa ilk ters kayıt kalır;
 * fazlası silinmez (mali kayıt), bağı kaldırılır ve açıklamasına yazılır: bakiye değişmez, satır ekrandan ters çevrilerek düzeltilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MariaDB DDL'i geri almaz: yarıda kalan göç yeniden çalıştırılınca yapılmış adım atlanır
        if (! Schema::hasColumn('pms_ar_invoices', 'posting_id')) {
            Schema::table('pms_ar_invoices', fn (Blueprint $table) => $table->unsignedBigInteger('posting_id')->nullable());
        }
        if (! Schema::hasIndex('pms_ar_invoices', 'pms_ar_invoices_posting_unique')) {
            Schema::table('pms_ar_invoices', fn (Blueprint $table) => $table->unique('posting_id', 'pms_ar_invoices_posting_unique'));
        }
        $this->linkExisting();
        $this->detachDuplicateReversals();
        if (! Schema::hasIndex('pms_ar_payments', 'pms_ar_payments_reversal_unique')) {
            Schema::table('pms_ar_payments', fn (Blueprint $table) => $table->unique('reversal_of_id', 'pms_ar_payments_reversal_unique'));
        }
    }

    public function down(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);   // dizin yabancı anahtarın dizini olmuş olabilir (hata 1553)
        if ($mysql) {
            Schema::table('pms_ar_payments', fn (Blueprint $table) => $table->dropForeign(['reversal_of_id']));
        }
        Schema::table('pms_ar_payments', fn (Blueprint $table) => $table->dropUnique('pms_ar_payments_reversal_unique'));
        if ($mysql) {
            Schema::table('pms_ar_payments', fn (Blueprint $table) => $table->foreign('reversal_of_id')->references('id')->on('pms_ar_payments'));
        }
        Schema::table('pms_ar_invoices', function (Blueprint $table) {
            $table->dropUnique('pms_ar_invoices_posting_unique');
            $table->dropColumn('posting_id');
        });
    }

    private function linkExisting(): void
    {
        $key = fn ($r, float $amount) => $r->folio_id.'|'.substr((string) $r->business_date, 0, 10).'|'.number_format($amount, 2, '.', '');
        $postings = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('t.payment_kind', 'city_ledger')
            ->whereNull('p.reversal_of_id')->whereNull('p.transfer_from_id')
            ->whereNotExists(fn ($q) => $q->from('pms_ar_invoices as i')->whereColumn('i.posting_id', 'p.id'))   // önceki denemede bağlanmış
            ->orderBy('p.id')->get(['p.id', 'p.folio_id', 'p.business_date', 'p.amount'])
            ->groupBy(fn ($p) => $key($p, -(float) $p->amount));
        if ($postings->isEmpty()) {
            return;
        }
        foreach (DB::table('pms_ar_invoices')->where('kind', 'invoice')->whereNotNull('folio_id')->whereNull('posting_id')->orderBy('id')->get(['id', 'folio_id', 'business_date', 'amount']) as $inv) {
            if ($posting = $postings->get($key($inv, (float) $inv->amount))?->shift()) {
                DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['posting_id' => $posting->id]);
            }
        }
    }

    private function detachDuplicateReversals(): void
    {
        $doubles = DB::table('pms_ar_payments')->whereNotNull('reversal_of_id')->groupBy('reversal_of_id')->havingRaw('COUNT(*) > 1')
            ->selectRaw('reversal_of_id, MIN(id) as keep_id')->get();
        foreach ($doubles as $d) {
            foreach (DB::table('pms_ar_payments')->where('reversal_of_id', $d->reversal_of_id)->where('id', '<>', $d->keep_id)->get(['id', 'amount']) as $extra) {
                // dağıtılmamış tutar = tutar: yaşlandırma ve bakiye aynı sonucu verir
                DB::table('pms_ar_payments')->where('id', $extra->id)->update(['reversal_of_id' => null, 'unallocated_amount' => $extra->amount,
                    'reference' => 'Çift iptal / Duplicate reversal #'.$d->reversal_of_id]);
            }
        }
    }
};
