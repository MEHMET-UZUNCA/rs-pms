<?php

namespace App\Domain\Logo;

use App\Domain\Core\Models\Property;
use App\Domain\Logo\Transport\LogoTransport;
use App\Domain\Logo\Transport\RestTransport;
use App\Domain\Logo\Transport\XmlFileTransport;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Logo günlük partileri (docs/05). Her iş günü ve parti tipi için tek etkin parti; satırlar değişmez (FinancialRecordGuard).
 *
 *  - daily_revenue: günün gelir kodlu kayıtları — defter (misafir / depozito) borç, gelir hesabı alacak (net), KDV hesabı alacak.
 *  - collections:   günün ödeme / depozito / paid-out kayıtları (City Ledger hariç) — kasa / banka borç, defter alacak; depozito aktarımı
 *                   (depozito → misafir) kendi içinde dengelenir.
 *  - ar_invoices:   günün cari satırları — cari borç; karşılığı folyodan aktarımda misafir defteri, elle borçta "elle cari", silmede
 *                   "cari silme" defteri; cariler arası aktarım kendi içinde dengelenir.
 *  - ar_payments:   günün cari tahsilatları — kasa / banka borç, cari alacak.
 *
 * Satırlar hesap + masraf merkezi + kaynak bazında toplanır (kaynak: işlem kodu, vergi, cari hesap, defter). Eksik eşleme ya da dengesiz
 * fiş partiyi "failed" yapar (satırsız, hata metniyle); eşleme tamamlanınca yetkili yeniden üretir. Durumlar: draft (üretildi) /
 * exported (dosyası alındı ya da gönderildi) / failed / cancelled (yeniden üretilen partinin eskisi).
 */
class LogoExportService
{
    public const TYPES = ['daily_revenue', 'collections', 'ar_invoices', 'ar_payments'];

    /**
     * Gece kapanışından sonra (Genel ayarlar → Logo "kapanıştan sonra üret", Varsayılan açık): kapanan günün partileri; var olana
     * dokunulmaz. @return array<string, string> tip => durum
     */
    public function afterAudit(int $propertyId, string $bd, ?int $userId = null): array
    {
        if (! GlobalSettings::value($propertyId, 'logo', 'auto_generate_after_audit')) {
            return [];
        }
        $out = [];
        foreach (self::TYPES as $type) {
            $out[$type] = $this->generate($propertyId, $bd, $type, $userId)->status;
        }
        $this->storeReconciliation($propertyId, $bd);

        return $out;
    }

    /** Günün mutabakat sonucunu etkin partilere yazar (ekran canlı hesaplar; kayıt, üretim anındaki durumu saklar). */
    public function storeReconciliation(int $propertyId, string $bd): array
    {
        $result = $this->reconcile($propertyId, $bd);
        DB::table('pms_logo_export_batches')->where('property_id', $propertyId)->where('business_date', $bd)->where('status', '<>', 'cancelled')
            ->update(['reconciliation' => json_encode($result), 'updated_at' => now()]);

        return $result;
    }

    /**
     * Parti üretir. Etkin (iptal edilmemiş) parti varsa ve $regenerate değilse onu döndürür (iş günü + tip başına tek parti). Yeniden
     * üretimde eskisi "cancelled" olur, yenisi replaces_batch_id ile ona bağlanır (yetki: logo.regenerate — denetim kaydı).
     */
    public function generate(int $propertyId, string $bd, string $type, ?int $userId = null, bool $regenerate = false, ?string $reason = null): object
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new LogoException(__('pms.logo.err_type'));
        }
        $reason = trim((string) $reason) ?: null;

        return DB::transaction(function () use ($propertyId, $bd, $type, $userId, $regenerate, $reason) {
            DB::table('pms_properties')->where('id', $propertyId)->lockForUpdate()->first();   // aynı gün için eşzamanlı üretim sırayla
            $active = DB::table('pms_logo_export_batches')->where('property_id', $propertyId)->where('business_date', $bd)->where('type', $type)
                ->where('status', '<>', 'cancelled')->orderByDesc('id')->first();
            if ($active && ! $regenerate) {
                return $active;
            }
            // Logo düşük (c): Logo'ya aktarılmış parti ancak gerekçeyle yeniden üretilir (fiş önce Logo'da ters kayıtla kapatılır)
            if ($active && $active->status === 'exported' && $reason === null) {
                throw new LogoException(__('pms.logo.err_regenerate_reason'));
            }
            $base = (string) Property::query()->whereKey($propertyId)->value('base_currency');
            $maps = new LogoMappings($propertyId);
            $missing = [];
            $raw = $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($propertyId, $bd, $maps, $missing, $base);
            $lines = self::aggregate($raw);
            $debit = round($lines->sum('debit'), 2);
            $credit = round($lines->sum('credit'), 2);
            $error = $missing ? __('pms.logo.err_missing', ['list' => implode(', ', array_unique($missing))])
                : (abs($debit - $credit) >= 0.005 ? __('pms.logo.err_unbalanced', ['debit' => $debit, 'credit' => $credit]) : null);
            if ($active) {
                DB::table('pms_logo_export_batches')->where('id', $active->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            $id = DB::table('pms_logo_export_batches')->insertGetId([
                'property_id' => $propertyId, 'business_date' => $bd, 'type' => $type, 'status' => $error ? 'failed' : 'draft', 'error' => $error,
                'total_debit' => $error ? 0 : $debit, 'total_credit' => $error ? 0 : $credit, 'line_count' => $error ? 0 : $lines->count(),
                'replaces_batch_id' => $active->id ?? null, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $error) {
                foreach ($lines->values() as $i => $l) {
                    DB::table('pms_logo_export_lines')->insert(['batch_id' => $id, 'line_no' => $i + 1] + $l);
                }
            }
            if ($active) {
                Audit::record('logo_batch', $id, 'regenerated', ['batch' => $active->id, 'status' => $active->status],
                    array_filter(['batch' => $id, 'status' => $error ? 'failed' : 'draft', 'reason' => $reason]), $reason, $propertyId);
            }

            return DB::table('pms_logo_export_batches')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> Genel ayarlar → Logo + para birimi */
    public static function settings(int $propertyId): array
    {
        return GlobalSettings::get($propertyId, 'logo') + ['base_currency' => (string) Property::query()->whereKey($propertyId)->value('base_currency')];
    }

    public static function transport(string $key): LogoTransport
    {
        return $key === 'xml' ? new XmlFileTransport : new RestTransport($key);
    }

    /**
     * Partiyi seçilen yöntemle dışa aktarır (XML: dosya içeriği döner). Başarıda "exported"; REST / LObjects yapılandırılmadıysa hata
     * (parti draft kalır). Failed / cancelled parti aktarılmaz.
     *
     * @return array{file_name?: string, content?: string}
     */
    /** Düşük u: dosyayı yalnız üretir (XML indirme); partinin durumu ve deneme sayısı değişmez. */
    public function render(object $batch, string $transport = 'xml'): array
    {
        if (! in_array($batch->status, ['draft', 'exported'], true)) {
            throw new LogoException(__('pms.logo.err_not_exportable', ['status' => __('pms.logo.statuses.'.$batch->status)]));
        }

        return self::transport($transport)->export($batch, DB::table('pms_logo_export_lines')->where('batch_id', $batch->id)->orderBy('line_no')->get(),
            self::settings((int) $batch->property_id));
    }

    public function export(object $batch, string $transport, ?int $userId = null): array
    {
        if (! in_array($batch->status, ['draft', 'exported'], true)) {
            throw new LogoException(__('pms.logo.err_not_exportable', ['status' => __('pms.logo.statuses.'.$batch->status)]));
        }
        $lines = DB::table('pms_logo_export_lines')->where('batch_id', $batch->id)->orderBy('line_no')->get();
        $result = self::transport($transport)->export($batch, $lines, self::settings((int) $batch->property_id));
        DB::table('pms_logo_export_batches')->where('id', $batch->id)->update(['status' => 'exported', 'transport' => $transport,
            'file_name' => $result['file_name'] ?? null, 'logo_document_number' => $result['document_number'] ?? null,
            'exported_at' => now(), 'exported_by' => $userId, 'attempts' => (int) $batch->attempts + 1, 'sent_at' => now(), 'updated_at' => now()]);

        return $result;
    }

    /**
     * Mutabakat (docs/05 §5.5): partiler gece kapanışının günlük gelirine (pms_daily_revenue) ve defter hareketlerine
     * (pms_ledger_balances) ve günün ödeme kayıtlarına eşit mi. Satır: [anahtar, beklenen, parti, uyuyor mu]; kapanış verisi yoksa null.
     *
     * @return list<array{key: string, expected: ?float, actual: ?float, ok: ?bool}>
     */
    public function reconcile(int $propertyId, string $bd): array
    {
        $batch = fn (string $type) => DB::table('pms_logo_export_batches')->where('property_id', $propertyId)->where('business_date', $bd)
            ->where('type', $type)->whereIn('status', ['draft', 'exported'])->orderByDesc('id')->value('id');
        $sum = fn (?int $batchId, ?string $sourceType = null, ?string $sourceKey = null) => $batchId === null ? null : round((float) DB::table('pms_logo_export_lines')
            ->where('batch_id', $batchId)->when($sourceType, fn ($q) => $q->where('source_type', $sourceType))
            // Defter anahtarı ayrı sütunda (Logo düşük a); eski partilerde açıklamanın "[anahtar]" önekinde
            ->when($sourceKey !== null, fn ($q) => $q->where(fn ($w) => $w->where('source_key', $sourceKey)
                ->orWhere(fn ($o) => $o->whereNull('source_key')->where('description', 'like', '['.$sourceKey.']%'))))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) AS n')->value('n'), 2);
        $revenue = DB::table('pms_daily_revenue')->where('property_id', $propertyId)->where('business_date', $bd)
            ->selectRaw('COUNT(*) AS c, COALESCE(SUM(net_amount), 0) AS net, COALESCE(SUM(tax_amount), 0) AS tax, COALESCE(SUM(gross_amount), 0) AS gross')->first();
        $audited = DB::table('pms_ledger_balances')->where('property_id', $propertyId)->where('business_date', $bd)->get()->keyBy('ledger');
        $closed = DB::table('pms_business_dates')->where('property_id', $propertyId)->where('business_date', $bd)->where('status', 'closed')->exists();
        $postings = fn (callable $where) => round((float) $where(DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd))->sum('p.amount'), 2);
        $rev = $batch('daily_revenue');
        $col = $batch('collections');
        $arInv = $batch('ar_invoices');
        $arPay = $batch('ar_payments');
        $ledgerNet = function (string $ledger) use ($sum, $rev, $col, $arInv) {
            $parts = array_filter([$sum($rev, 'ledger', $ledger), $sum($col, 'ledger', $ledger), $ledger === 'guest' ? $sum($arInv, 'ledger', $ledger) : null], fn ($v) => $v !== null);

            return $parts ? round(array_sum($parts), 2) : null;
        };
        $checks = [
            // Gelir: gece kapanışının günlük gelir tablosu (brüt = defter borcu, net = gelir alacağı, KDV = vergi alacağı)
            ['revenue_gross', $closed ? round((float) $revenue->gross, 2) : null, $sum($rev, 'ledger')],
            ['revenue_net', $closed ? round((float) $revenue->net, 2) : null, $rev === null ? null : -$sum($rev, 'transaction_code')],
            ['revenue_tax', $closed ? round((float) $revenue->tax, 2) : null, $rev === null ? null : -$sum($rev, 'tax')],
            // Tahsilat: günün ödeme / depozito / paid-out kayıtları (City Ledger hariç) = kasa-banka satırları
            ['collections', -$postings(fn ($q) => $q->where('t.type', '<>', 'revenue')->where(fn ($w) => $w->whereNull('t.payment_kind')->orWhere('t.payment_kind', '<>', 'city_ledger'))),
                $col === null ? null : $sum($col, 'transaction_code')],
            // City Ledger aktarımı (folyodaki 903 kayıtları) = cari fişinin misafir defteri satırı
            ['city_ledger', -$postings(fn ($q) => $q->where('t.payment_kind', 'city_ledger')), $arInv === null ? null : -$sum($arInv, 'ledger', 'guest')],
            ['ar_payments', round((float) DB::table('pms_ar_payments')->where('property_id', $propertyId)->where('business_date', $bd)->sum('amount'), 2),
                $arPay === null ? null : -$sum($arPay, 'ar_account')],
        ];
        // Defter hareketi (Trial Balance): gece kapanışının misafir / depozito defteri net hareketi = partilerdeki defter satırları
        foreach (['guest', 'deposit'] as $ledger) {
            $row = $audited[$ledger] ?? null;
            $checks[] = ['ledger_'.$ledger, $row ? round((float) $row->debits - (float) $row->credits, 2) : null, $ledgerNet($ledger)];
        }
        $ar = $audited['ar'] ?? null;
        $arParts = array_filter([$sum($arInv, 'ar_account'), $sum($arPay, 'ar_account')], fn ($v) => $v !== null);
        $checks[] = ['ledger_ar', $ar ? round((float) $ar->debits - (float) $ar->credits, 2) : null, $arParts ? round(array_sum($arParts), 2) : null];

        return array_map(fn ($c) => ['key' => $c[0], 'expected' => $c[1] === null ? null : $c[1] + 0.0, 'actual' => $c[2] === null ? null : $c[2] + 0.0,   // −0 → 0
            'ok' => $c[1] === null || $c[2] === null ? null : abs($c[1] - $c[2]) < 0.005], $checks);
    }

    // ---- Parti içerikleri: ham satırlar [hesap, masraf merkezi, tutar (+ borç / − alacak), döviz, döviz tutarı, kur, açıklama, kaynak tipi, kaynak id]

    private function dailyRevenue(int $propertyId, string $bd, LogoMappings $maps, array &$missing, string $base): array
    {
        $rows = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy('p.transaction_code_id', 'p.ledger', 't.code', 't.name')->selectRaw('p.transaction_code_id, p.ledger, t.code, t.name, SUM(p.amount) AS gross')->get();
        $taxes = DB::table('pms_posting_taxes as pt')->join('pms_postings as p', 'p.id', '=', 'pt.posting_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->join('pms_taxes as x', 'x.id', '=', 'pt.tax_id')->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy('p.transaction_code_id', 'p.ledger', 'pt.tax_id', 'x.code', 'x.name')
            ->selectRaw('p.transaction_code_id, p.ledger, pt.tax_id, x.code, x.name, SUM(pt.tax_amount) AS tax')->get();
        $out = [];
        foreach ($rows as $r) {
            $tax = round((float) $taxes->where('transaction_code_id', $r->transaction_code_id)->where('ledger', $r->ledger)->sum('tax'), 2);
            $out[] = $this->line($maps, $missing, 'ledger', $r->ledger, (float) $r->gross, $base, null, null);
            $out[] = $this->line($maps, $missing, 'transaction_code', (int) $r->transaction_code_id, -round((float) $r->gross - $tax, 2), $base, null, null, $r->code.' '.$r->name);
        }
        foreach ($taxes as $t) {
            $out[] = $this->line($maps, $missing, 'tax', (int) $t->tax_id, -(float) $t->tax, $base, null, null, $t->code.' '.$t->name);
        }

        return $out;
    }

    private function collections(int $propertyId, string $bd, LogoMappings $maps, array &$missing, string $base): array
    {
        $rows = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->where('t.type', '<>', 'revenue')
            ->where(fn ($w) => $w->whereNull('t.payment_kind')->orWhere('t.payment_kind', '<>', 'city_ledger'))
            ->groupBy('p.transaction_code_id', 'p.ledger', 'p.foreign_currency', 't.code', 't.name')
            ->selectRaw('p.transaction_code_id, p.ledger, p.foreign_currency, t.code, t.name, SUM(p.amount) AS amount, SUM(p.foreign_amount) AS foreign_amount')->get();
        $out = [];
        foreach ($rows as $r) {
            $foreign = $r->foreign_currency && $r->foreign_currency !== $base && abs((float) $r->foreign_amount) >= 0.005;
            $out[] = $this->line($maps, $missing, 'ledger', $r->ledger, (float) $r->amount, $base, null, null);
            // Kasa / banka: ödeme (eksi kayıt) borç; döviz ödemede döviz tutarı ve ortalama kur satırda
            $out[] = $this->line($maps, $missing, 'transaction_code', (int) $r->transaction_code_id, -(float) $r->amount, $foreign ? $r->foreign_currency : $base,
                $foreign ? abs((float) $r->foreign_amount) : null, $foreign ? round(abs((float) $r->amount) / abs((float) $r->foreign_amount), 6) : null, $r->code.' '.$r->name);
        }

        return $out;
    }

    private function arInvoices(int $propertyId, string $bd, LogoMappings $maps, array &$missing, string $base): array
    {
        $rows = DB::table('pms_ar_invoices as i')->join('pms_ar_accounts as a', 'a.id', '=', 'i.ar_account_id')
            ->where('i.property_id', $propertyId)->where('i.business_date', $bd)->orderBy('i.id')
            ->get(['i.id', 'i.ar_account_id', 'i.kind', 'i.folio_id', 'i.amount', 'a.account_number', 'a.name']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->line($maps, $missing, 'ar_account', (int) $r->ar_account_id, (float) $r->amount, $base, null, null, $r->account_number.' '.$r->name);
            $counter = match ($r->kind) {
                'write_off' => 'ar_write_off',
                'transfer_in', 'transfer_out' => null,   // cariler arası: iki satır birbirini dengeler
                default => $r->folio_id ? 'guest' : 'ar_manual',
            };
            if ($counter) {
                $out[] = $this->line($maps, $missing, 'ledger', $counter, -(float) $r->amount, $base, null, null);
            }
        }

        return $out;
    }

    private function arPayments(int $propertyId, string $bd, LogoMappings $maps, array &$missing, string $base): array
    {
        $rows = DB::table('pms_ar_payments as p')->join('pms_ar_accounts as a', 'a.id', '=', 'p.ar_account_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $propertyId)->where('p.business_date', $bd)->orderBy('p.id')
            ->get(['p.ar_account_id', 'p.transaction_code_id', 'p.amount', 'a.account_number', 'a.name', 't.code', 't.name as code_name']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->line($maps, $missing, 'transaction_code', (int) $r->transaction_code_id, (float) $r->amount, $base, null, null, $r->code.' '.$r->code_name);
            $out[] = $this->line($maps, $missing, 'ar_account', (int) $r->ar_account_id, -(float) $r->amount, $base, null, null, $r->account_number.' '.$r->name);
        }

        return $out;
    }

    /** Ham satır; eşleme yoksa $missing'e eklenir. Defter satırında mutabakat anahtarı `source_key`'de; açıklama yalnız defter adı. */
    private function line(LogoMappings $maps, array &$missing, string $type, int|string $key, float $amount, string $currency, ?float $foreign, ?float $rate, ?string $label = null): array
    {
        $map = $maps->resolve($type, $key);
        if (! $map) {
            $missing[] = __('pms.logo.types.'.$type).' '.($label ?? $key);
        }
        $description = $type === 'ledger' ? __('pms.logo.ledgers.'.$key) : (string) $label;

        return ['account' => $map->account ?? '', 'cost_center' => $map->cost_center ?? null, 'amount' => round($amount, 2), 'currency' => $currency,
            'foreign' => $foreign, 'rate' => $rate, 'description' => mb_substr($description, 0, 255), 'source_type' => $type, 'source_id' => is_int($key) ? $key : null,
            'source_key' => is_string($key) ? mb_substr($key, 0, 30) : null];
    }

    /**
     * Aynı hesap + masraf merkezi + kaynak + döviz satırları toplanır; net borç ya da alacak tek satır, sıfırlar atılır. Borçlar önce.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function aggregate(array $raw): Collection
    {
        return collect($raw)->groupBy(fn ($l) => implode('|', [$l['account'], $l['cost_center'], $l['source_type'], $l['source_id'], $l['source_key'], $l['currency'], $l['description']]))
            ->map(function (Collection $g) {
                $first = $g->first();
                $net = round($g->sum('amount'), 2);
                $foreign = $g->whereNotNull('foreign')->isNotEmpty() ? round($g->sum('foreign'), 2) : null;

                return ['account_code' => $first['account'], 'cost_center' => $first['cost_center'], 'debit' => max(0.0, $net), 'credit' => max(0.0, -$net),
                    'currency_code' => $first['currency'], 'foreign_amount' => $foreign, 'exchange_rate' => $foreign ? round(abs($net) / max(0.01, $foreign), 8) : null,
                    'description' => $first['description'], 'source_type' => $first['source_type'], 'source_id' => $first['source_id'], 'source_key' => $first['source_key']];
            })
            ->filter(fn ($l) => $l['debit'] >= 0.005 || $l['credit'] >= 0.005)
            ->sortBy(fn ($l) => ($l['debit'] > 0 ? '0' : '1').$l['account_code'])->values();
    }
}
