<?php

namespace App\Domain\Receivables;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cari hesaplar (Fidelio Accounts Receivable, City Ledger).
 *  - Folyoda "City Ledger" ödeme kodu (payment_kind city_ledger) alınınca seçilen cari hesaba fatura düşer (vade: hesabın ödeme süresi).
 *  - Tahsilat en eski açık faturadan başlayarak dağıtılır; dağıtılamayan kısım hesapta "dağıtılmamış" kalır.
 *  - Tahsilat silinmez, ters kayıtla iptal edilir (dağıtımlar geri alınır). Elle borç: açılış bakiyesi ya da düzeltme.
 *  - Genel ayarlar → A/R: hesap no zorunlu / otomatik, varsayılan hesap tipi, check-out'ta kredi limiti, kapanmış hareketleri gösterme süresi.
 *  - Stopaj (vergi kesintisi): müşteri faturanın bir kısmını keser, belgesini sonra gönderir. Tahsilatla birlikte stopaj tutarı ayrı bir
 *    tahsilat satırı (kod 906, kasasız) olarak aynı faturalara dağıtılır; belge takibi pms_tax_withholdings'te (bekliyor / alındı / iptal).
 *  - Suite8 Write-off: açık tutar neden koduyla silinir (eksi satır kind write_off, ayrı yetki). Hesaplar arası aktarım: açık tutar
 *    kaynakta eksi satırla (transfer_out) kapanır, hedefte aynı vadeyle açılır (transfer_in). Dağıtım geri alınabilir (un-allocation);
 *    dağıtım / geri alma iş günü tutulur, geçmiş tarihli yaşlandırma bununla tam hesaplanır.
 */
class ArService
{
    public const AGING = ['current' => [null, 0], 'd30' => [1, 30], 'd60' => [31, 60], 'd90' => [61, 90], 'over90' => [91, null]];

    /** Profil türü → Fidelio hesap tipi (Accounts Types: CMP, AGT, IND) */
    public const TYPE_BY_PROFILE = ['company' => 'CMP', 'travel_agent' => 'AGT', 'source' => 'AGT', 'individual' => 'IND'];

    /** Stopaj tahsilat kodu: kasaya girmez, A/R tahsilat kodu listesinde görünmez. */
    public const WITHHOLDING_CODE = '906';

    /** Faturayı kapatan eksi satırlar: kendi vadesi ve açığı yok, bağlı faturaya sayılır. */
    public const ADJUSTING = ['write_off', 'transfer_out', 'reversal'];

    public const WITHHOLDING_BASES = ['net', 'tax', 'gross'];

    public function __construct(private readonly NumberSequenceService $numbers) {}

    /** @param array<string, mixed> $data */
    public function saveAccount(int $propertyId, array $data, ?object $account, ?int $userId): int
    {
        // FD-5: cari hesap yalnız otel para biriminde (folyo tutarı çevrilmeden cariye geçiyordu); eski dövizli hesap kendi dövizinde kalır
        $base = self::baseCurrency($propertyId);
        if (isset($data['currency_code']) && $data['currency_code'] !== $base && $data['currency_code'] !== ($account->currency_code ?? null)) {
            throw new RuntimeException(__('pms.ar.err_currency', ['currency' => $data['currency_code'], 'base' => $base]));
        }
        $ar = GlobalSettings::get($propertyId, 'ar');
        $number = trim((string) ($data['account_number'] ?? ''));
        if ($number === '' && ! $account) {
            if ($ar['account_number_mandatory'] && ! $ar['account_auto_creation']) {
                throw new RuntimeException(__('pms.ar.err_number'));
            }
            $number = $this->numbers->next($propertyId, 'ar_account');
        }
        $values = array_merge($data, ['account_number' => $number ?: $account?->account_number, 'updated_at' => now()]);
        if ($account) {
            DB::table('pms_ar_accounts')->where('id', $account->id)->update($values);
            Audit::record('ar_account', $account->id, 'updated', (array) $account, $values, null, $propertyId);

            return (int) $account->id;
        }
        $id = DB::table('pms_ar_accounts')->insertGetId($values + ['property_id' => $propertyId, 'created_at' => now()]);
        Audit::record('ar_account', $id, 'created', null, $values, null, $propertyId);

        return $id;
    }

    /** Profilin etkin cari hesabı; yoksa ve ayar açıksa (Account automatic creation) açılır. */
    public function accountForProfile(int $propertyId, int $profileId, ?int $userId): ?object
    {
        $account = DB::table('pms_ar_accounts')->where('property_id', $propertyId)->where('profile_id', $profileId)->whereNull('deleted_at')
            ->where('status', '!=', 'closed')->orderBy('id')->first();
        if ($account || ! GlobalSettings::value($propertyId, 'ar', 'account_auto_creation')) {
            return $account;
        }
        $profile = DB::table('pms_profiles')->where('property_id', $propertyId)->where('id', $profileId)->first();
        if (! $profile) {
            return null;
        }
        $typeCode = self::TYPE_BY_PROFILE[$profile->type] ?? GlobalSettings::value($propertyId, 'ar', 'default_account_type');
        $type = DB::table('pms_ar_account_types')->where('property_id', $propertyId)->where('code', $typeCode)->first();
        $id = $this->saveAccount($propertyId, ['profile_id' => $profileId, 'name' => mb_substr((string) $profile->display_name, 0, 200),
            'ar_account_type_id' => $type?->id, 'payment_terms_days' => (int) ($type->payment_terms_days ?? 30), 'credit_limit' => $type?->credit_limit_default,
            'currency_code' => Property::query()->whereKey($propertyId)->value('base_currency'), 'status' => 'active'], null, $userId);

        return DB::table('pms_ar_accounts')->find($id);
    }

    private static function baseCurrency(int $propertyId): string
    {
        return (string) Property::query()->whereKey($propertyId)->value('base_currency');
    }

    /** Folyodan şehir hesabına (City Ledger) aktarılan tutar → cari fatura. FD-4: folyo kaydına bağlanır; kayıt çevrilince fatura da kapanır. */
    public function cityLedger(object $account, Posting $posting, ?string $reference, ?int $userId): int
    {
        $amount = round(-(float) $posting->amount, 2);
        $folioId = (int) $posting->folio_id;
        if ($account->status !== 'active') {
            throw new RuntimeException(__('pms.ar.err_status', ['number' => $account->account_number]));
        }
        $base = self::baseCurrency((int) $account->property_id);
        if ($account->currency_code !== $base) {   // FD-5
            throw new RuntimeException(__('pms.ar.err_city_ledger_currency', ['number' => $account->account_number, 'currency' => $account->currency_code, 'base' => $base]));
        }
        if ($account->credit_limit !== null && GlobalSettings::value((int) $account->property_id, 'ar', 'check_credit_limit_on_checkout')
            && $this->balance((int) $account->id) + $amount > (float) $account->credit_limit + 0.005) {
            throw new RuntimeException(__('pms.ar.err_credit_limit', ['number' => $account->account_number, 'limit' => number_format((float) $account->credit_limit, 2, ',', '.')]));
        }
        $bd = CarbonImmutable::parse(Property::query()->whereKey($account->property_id)->value('current_business_date'));
        $invoiceId = DB::table('pms_invoices')->where('folio_id', $folioId)->whereNotIn('status', ['cancelled', 'void'])->orderByDesc('id')->value('id');

        return DB::table('pms_ar_invoices')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id, 'invoice_id' => $invoiceId,
            'folio_id' => $folioId, 'posting_id' => $posting->id, 'business_date' => $bd->toDateString(), 'document_date' => $bd->toDateString(),
            'due_date' => $bd->addDays((int) $account->payment_terms_days)->toDateString(), 'amount' => round($amount, 2), 'open_amount' => round($amount, 2),
            'currency_code' => $account->currency_code, 'status' => 'open', 'reference' => $reference ? mb_substr($reference, 0, 100) : null,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * FD-4: folyoda çevrilen şehir hesabı ödemesinin cari faturası da çevrilir (aynı işlemde; PostingService::reverse çağırır): eksi satır
     * (kind reversal) faturaya bağlanır, faturanın açığı kapanır. Faturaya tahsilat / alacak uygulanmış, bir kısmı silinmiş ya da fatura
     * başka hesaba aktarılmışsa folyo kaydı da çevrilmez; önce cari hesapta o işlem geri alınır. Aktarılmış folyo kaydında asıl kayda bakılır.
     */
    public function reverseCityLedger(Posting $posting, ?int $userId): void
    {
        $ids = [(int) $posting->id];
        for ($p = $posting, $n = 0; $p?->transfer_from_id && $n < 50; $n++) {
            $ids[] = (int) $p->transfer_from_id;
            $p = Posting::query()->find($p->transfer_from_id);
        }
        $inv = DB::table('pms_ar_invoices')->whereIn('posting_id', $ids)->lockForUpdate()->first();
        if (! $inv) {
            return;   // cari faturası olmayan kayıt (eski PMS'ten aktarılmış)
        }
        if (abs((float) $inv->amount - (float) $inv->open_amount) >= 0.005) {
            throw new PostingException(__('pms.ar.err_posting_settled', ['status' => __('pms.ar.inv_statuses.'.$inv->status),
                'number' => DB::table('pms_ar_accounts')->where('id', $inv->ar_account_id)->value('account_number')]));
        }
        $bd = self::businessDate((int) $inv->property_id);
        DB::table('pms_ar_invoices')->insert(['property_id' => $inv->property_id, 'ar_account_id' => $inv->ar_account_id, 'folio_id' => $inv->folio_id,
            'business_date' => $bd, 'document_date' => $bd, 'due_date' => $bd, 'amount' => -(float) $inv->amount, 'open_amount' => 0, 'currency_code' => $inv->currency_code,
            'status' => 'paid', 'kind' => 'reversal', 'adjusts_invoice_id' => $inv->id, 'reference' => $inv->reference,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => 0, 'status' => 'reversed', 'updated_at' => now()]);
        Audit::record('ar_invoice', (int) $inv->id, 'reversed_with_posting', ['open_amount' => (float) $inv->open_amount, 'status' => $inv->status],
            ['posting_id' => (int) $posting->id], null, (int) $inv->property_id);
    }

    /** Elle borç (açılış bakiyesi, düzeltme): folyosuz cari fatura. */
    public function manualCharge(object $account, float $amount, string $documentDate, ?string $reference, ?int $userId): int
    {
        $bd = Property::query()->whereKey($account->property_id)->value('current_business_date');
        $date = CarbonImmutable::parse($documentDate);

        return DB::table('pms_ar_invoices')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id, 'business_date' => CarbonImmutable::parse($bd)->toDateString(),
            'document_date' => $date->toDateString(), 'due_date' => $date->addDays((int) $account->payment_terms_days)->toDateString(), 'amount' => round($amount, 2),
            // eksi tutar (alacak düzeltmesi) açık kalır: bakiye ve yaşlandırma ekstreyle aynı sonucu verir (şehir hesabı eksi aktarımı gibi)
            'open_amount' => round($amount, 2), 'currency_code' => $account->currency_code, 'status' => 'open', 'reference' => $reference,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Tahsilat: kayıt + dağıtım (verilen faturalara, yoksa en eski açık faturadan başlayarak).
     *
     * @param  list<int>  $invoiceIds
     */
    /**
     * @param  list<int>  $invoiceIds
     * @param  array{amount?: float, certificate_number?: ?string, certificate_date?: ?string}  $withholding  tahsilatla birlikte kesilen stopaj
     */
    public function payment(object $account, int $codeId, float $amount, string $paymentDate, ?string $reference, ?int $userId, array $invoiceIds = [], ?int $shiftId = null,
        array $withholding = []): int
    {
        if ($amount <= 0) {
            throw new RuntimeException(__('pms.ar.err_amount'));
        }
        $withheld = round((float) ($withholding['amount'] ?? 0), 2);
        if ($withheld < 0) {
            throw new RuntimeException(__('pms.ar.err_amount'));
        }

        return DB::transaction(function () use ($account, $codeId, $amount, $paymentDate, $reference, $userId, $invoiceIds, $shiftId, $withheld, $withholding) {
            if ($shiftId) {
                CashierService::lockOpen($shiftId);   // HATA-65
            }
            $bd = Property::query()->whereKey($account->property_id)->value('current_business_date');
            $id = DB::table('pms_ar_payments')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id,
                'business_date' => CarbonImmutable::parse($bd)->toDateString(), 'payment_date' => $paymentDate, 'transaction_code_id' => $codeId,
                'amount' => round($amount, 2), 'unallocated_amount' => round($amount, 2), 'currency_code' => $account->currency_code, 'reference' => $reference,
                'cashier_shift_id' => $shiftId, 'posted_by' => $userId, 'created_at' => now()]);
            // Stopaj tabanı, tahsilat faturaları kapatmadan önceki açık tutarlardan
            $base = $withheld > 0 ? $this->withholdingBase((int) $account->id, (string) ($account->withholding_basis ?? 'net'), $invoiceIds) : 0.0;
            $this->allocate($id, $invoiceIds, $userId);
            Audit::record('ar_payment', $id, 'created', null, ['account' => $account->account_number, 'amount' => $amount, 'reference' => $reference], null, (int) $account->property_id);
            if ($withheld > 0) {
                $this->withhold($account, $id, $withheld, $base, CarbonImmutable::parse($bd)->toDateString(), $paymentDate, $userId, $invoiceIds, $withholding);
            }

            return $id;
        });
    }

    /** Stopaj: kasasız tahsilat satırı (aynı faturalara) + belge takibi. */
    private function withhold(object $account, int $cashId, float $amount, float $base, string $businessDate, string $paymentDate, ?int $userId, array $invoiceIds, array $data): void
    {
        $pid = (int) $account->property_id;
        $number = trim((string) ($data['certificate_number'] ?? '')) ?: null;
        $whPayment = DB::table('pms_ar_payments')->insertGetId(['property_id' => $pid, 'ar_account_id' => $account->id, 'business_date' => $businessDate,
            'payment_date' => $paymentDate, 'transaction_code_id' => self::ensureWithholdingCode($pid), 'amount' => $amount, 'unallocated_amount' => $amount,
            'currency_code' => $account->currency_code, 'reference' => mb_substr('Stopaj / Withholding #'.$cashId.($number ? ' '.$number : ''), 0, 100),
            'cashier_shift_id' => null, 'posted_by' => $userId, 'created_at' => now()]);
        $this->allocate($whPayment, $invoiceIds, $userId);
        $rate = $account->withholding_rate !== null ? (float) $account->withholding_rate : ($base > 0 ? round($amount / $base * 100, 4) : 0);
        $id = DB::table('pms_tax_withholdings')->insertGetId(['property_id' => $pid, 'ar_account_id' => $account->id, 'ar_payment_id' => $whPayment,
            'cash_payment_id' => $cashId, 'label' => 'Stopaj', 'rate' => $rate, 'amount' => $amount, 'basis' => $account->withholding_basis ?? 'net',
            'base_amount' => $base, 'withheld_on' => $paymentDate, 'certificate_number' => $number, 'certificate_date' => $number ? ($data['certificate_date'] ?? null) : null,
            'status' => $number ? 'received' : 'pending', 'received_at' => $number ? now() : null, 'received_by' => $number ? $userId : null,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('tax_withholding', $id, 'created', null, ['account' => $account->account_number, 'amount' => $amount, 'certificate' => $number], null, $pid);
    }

    /**
     * Stopaj tabanı: açık faturaların (seçilen, yoksa hepsi) açık tutarı, faturanın net / KDV / brüt oranıyla. PMS faturası olmayan şehir
     * cari aktarımında (903, fatura Logo'da; invoice_id boş) oran folyonun hizmet kayıtlarından alınır (HATA-83). Folyosuz elle borç
     * net = brüt, KDV 0 sayılır.
     *
     * @param  list<int>  $invoiceIds
     */
    public function withholdingBase(int $accountId, string $basis, array $invoiceIds = []): float
    {
        $rows = DB::table('pms_ar_invoices as i')->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->where('i.ar_account_id', $accountId)
            ->whereIn('i.status', ['open', 'partially_paid'])->where('i.open_amount', '>', 0)->when($invoiceIds, fn ($q) => $q->whereIn('i.id', $invoiceIds))
            ->get(['i.open_amount', 'i.invoice_id', 'i.folio_id', 'inv.total_net', 'inv.total_tax', 'inv.total_gross']);
        $sum = 0.0;
        foreach ($rows as $r) {
            if ($r->invoice_id === null && $r->folio_id !== null) {   // HATA-83: faturası PMS'te olmayan (Logo) şehir cari aktarımı → folyo kayıtları
                [$r->total_net, $r->total_tax, $r->total_gross] = $this->folioTotals((int) $r->folio_id);
            }
            $gross = (float) $r->total_gross;
            $share = match ($basis) {
                'gross' => 1.0,
                'tax' => $gross > 0 ? (float) $r->total_tax / $gross : 0.0,
                default => $gross > 0 ? (float) $r->total_net / $gross : 1.0,
            };
            $sum += (float) $r->open_amount * $share;
        }

        return round($sum, 2);
    }

    /**
     * Folyonun hizmet kayıtlarının net / KDV / brüt toplamı (ödeme, depozito ve defter aktarımı hariç; ters kayıtlar kendiliğinden düşer).
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function folioTotals(int $folioId): array
    {
        $t = DB::table('pms_postings')->where('folio_id', $folioId)->whereNotIn('kind', ['payment', 'deposit', 'deposit_transfer'])
            ->selectRaw('COALESCE(SUM(net_amount), 0) AS net, COALESCE(SUM(tax_amount), 0) AS tax, COALESCE(SUM(amount), 0) AS gross')->first();

        return [round((float) $t->net, 2), round((float) $t->tax, 2), round((float) $t->gross, 2)];
    }

    /** Hesabın oranıyla önerilen stopaj (oran yoksa null). */
    public function withholdingSuggestion(object $account, array $invoiceIds = []): ?float
    {
        if ($account->withholding_rate === null || (float) $account->withholding_rate <= 0) {
            return null;
        }

        return round($this->withholdingBase((int) $account->id, (string) $account->withholding_basis, $invoiceIds) * (float) $account->withholding_rate / 100, 2);
    }

    /** Stopaj belgesi alındı: numara ve tarih. */
    public function receiveCertificate(object $withholding, string $number, ?string $date, ?int $userId): void
    {
        if ($withholding->status === 'cancelled') {
            throw new RuntimeException(__('pms.arwh.err_cancelled'));
        }
        $values = ['certificate_number' => mb_substr($number, 0, 60), 'certificate_date' => $date, 'status' => 'received', 'received_at' => now(),
            'received_by' => $userId, 'updated_at' => now()];
        DB::table('pms_tax_withholdings')->where('id', $withholding->id)->update($values);
        Audit::record('tax_withholding', (int) $withholding->id, 'status_changed', ['status' => $withholding->status, 'certificate_number' => $withholding->certificate_number],
            $values, null, (int) $withholding->property_id);
    }

    /** Stopaj kodu yoksa açılır (ödeme tipi, elle kayıt yok, kasaya girmez). */
    public static function ensureWithholdingCode(int $propertyId): int
    {
        $id = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', self::WITHHOLDING_CODE)->value('id');
        if ($id) {
            return (int) $id;
        }
        $group = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereIn('code', ['905', '904', '900'])->orderByDesc('code')->value('group_id')
            ?? DB::table('pms_transaction_code_groups')->where('property_id', $propertyId)->orderByDesc('code')->value('id');

        return (int) DB::table('pms_transaction_codes')->insertGetId(['property_id' => $propertyId, 'group_id' => $group, 'code' => self::WITHHOLDING_CODE,
            'name' => 'Tax withholding', 'type' => 'payment', 'payment_kind' => 'withholding', 'manual_post_allowed' => false,
            'is_tax_inclusive' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param list<int> $invoiceIds */
    public function allocate(int $paymentId, array $invoiceIds, ?int $userId): void
    {
        $payment = DB::table('pms_ar_payments')->lockForUpdate()->find($paymentId);
        $left = (float) $payment->unallocated_amount;
        $invoices = DB::table('pms_ar_invoices')->where('ar_account_id', $payment->ar_account_id)->whereIn('status', ['open', 'partially_paid'])->where('open_amount', '>', 0)
            ->whereIn('kind', ['invoice', 'transfer_in'])
            ->when($invoiceIds, fn ($q) => $q->whereIn('id', $invoiceIds))->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
        foreach ($invoices as $inv) {
            if ($left < 0.005) {
                break;
            }
            $part = round(min($left, (float) $inv->open_amount), 2);
            DB::table('pms_ar_allocations')->insert(['ar_payment_id' => $paymentId, 'ar_invoice_id' => $inv->id, 'amount' => $part, 'allocated_by' => $userId, 'created_at' => now(),
                'allocated_on' => self::businessDate((int) $payment->property_id)]);
            $open = round((float) $inv->open_amount - $part, 2);
            DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open, 'status' => $open < 0.005 ? 'paid' : 'partially_paid', 'updated_at' => now()]);
            $left = round($left - $part, 2);
        }
        DB::table('pms_ar_payments')->where('id', $paymentId)->update(['unallocated_amount' => $left]);
    }

    /**
     * EKSIK-111 (Suite8 credit allocation): açık alacak satırı (eksi tutarlı elle borç ya da şehir hesabı aktarımı) işaretli artı
     * faturalara (yoksa en eski açık faturadan) uygulanır. Dağıtım satırı alacağa bağlanır (credit_ar_invoice_id); fatura ve alacağın
     * açık tutarı birlikte düşer. Bakiye değişmez (ikisi de zaten sayılıyor), yaşlandırmada alacak ve fatura kapanır.
     *
     * @param  list<int>  $invoiceIds
     * @return float uygulanan tutar
     */
    public function applyCredit(int $creditId, array $invoiceIds, ?int $userId): float
    {
        return DB::transaction(function () use ($creditId, $invoiceIds, $userId) {
            $credit = DB::table('pms_ar_invoices')->lockForUpdate()->find($creditId);
            if (! $credit || ! in_array($credit->kind, ['invoice', 'transfer_in'], true) || (float) $credit->open_amount > -0.005 || $credit->status === 'disputed') {
                throw new RuntimeException(__('pms.ar.err_no_credit'));
            }
            $left = -(float) $credit->open_amount;
            $invoices = DB::table('pms_ar_invoices')->where('ar_account_id', $credit->ar_account_id)->whereIn('status', ['open', 'partially_paid'])->where('open_amount', '>', 0)
                ->whereIn('kind', ['invoice', 'transfer_in'])->when($invoiceIds, fn ($q) => $q->whereIn('id', $invoiceIds))
                ->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
            if ($invoices->isEmpty()) {
                throw new RuntimeException(__('pms.ar.err_nothing_to_allocate'));
            }
            $applied = 0.0;
            $day = self::businessDate((int) $credit->property_id);
            foreach ($invoices as $inv) {
                if ($left < 0.005) {
                    break;
                }
                $part = round(min($left, (float) $inv->open_amount), 2);
                DB::table('pms_ar_allocations')->insert(['ar_payment_id' => null, 'credit_ar_invoice_id' => $credit->id, 'ar_invoice_id' => $inv->id, 'amount' => $part,
                    'allocated_by' => $userId, 'created_at' => now(), 'allocated_on' => $day]);
                $open = round((float) $inv->open_amount - $part, 2);
                DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open, 'status' => $open < 0.005 ? 'paid' : 'partially_paid', 'updated_at' => now()]);
                $left = round($left - $part, 2);
                $applied = round($applied + $part, 2);
            }
            DB::table('pms_ar_invoices')->where('id', $credit->id)->update(['open_amount' => -$left, 'status' => $left < 0.005 ? 'paid' : 'partially_paid', 'updated_at' => now()]);
            Audit::record('ar_invoice', (int) $credit->id, 'credit_applied', ['open_amount' => (float) $credit->open_amount], ['applied' => $applied], null, (int) $credit->property_id);

            return $applied;
        });
    }

    /** Tahsilat iptali: ters kayıt (eksi tutar), dağıtımlar geri alınır, faturalar yeniden açılır. */
    public function reversePayment(object $payment, ?int $userId, ?int $shiftId = null): int
    {
        // HATA-84: ters kayıt aslı gibi: vardiyasız (stopaj 906, kasasız kod) satırın tersi kasa vardiyasına yazılmaz
        $shiftId = $payment->cashier_shift_id ? $shiftId : null;

        return DB::transaction(function () use ($payment, $userId, $shiftId) {
            // FD-13: tahsilat kilitlenir, "zaten iptal" kilit altında denetlenir; veritabanında da reversal_of_id tekildir
            $payment = DB::table('pms_ar_payments')->lockForUpdate()->find($payment->id);
            if ($payment->reversal_of_id || DB::table('pms_ar_payments')->where('reversal_of_id', $payment->id)->lockForUpdate()->exists()) {
                throw new RuntimeException(__('pms.ar.err_reversed'));
            }
            if ($shiftId) {
                CashierService::lockOpen($shiftId);   // HATA-65
            }
            // Stopaj tahsilatla birlikte iptal olur; stopaj satırı tek başına çevrilirse kaydı iptal edilir
            foreach (DB::table('pms_tax_withholdings')->where(fn ($q) => $q->where('cash_payment_id', $payment->id)->orWhere('ar_payment_id', $payment->id))
                ->where('status', '!=', 'cancelled')->lockForUpdate()->get() as $wh) {
                DB::table('pms_tax_withholdings')->where('id', $wh->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                Audit::record('tax_withholding', (int) $wh->id, 'status_changed', ['status' => $wh->status], ['status' => 'cancelled'], null, (int) $wh->property_id);
                if ((int) $wh->ar_payment_id !== (int) $payment->id && ! DB::table('pms_ar_payments')->where('reversal_of_id', $wh->ar_payment_id)->exists()) {
                    $this->reversePayment(DB::table('pms_ar_payments')->find($wh->ar_payment_id), $userId);
                }
            }
            foreach (DB::table('pms_ar_allocations')->where('ar_payment_id', $payment->id)->whereNull('reversed_at')->get() as $a) {
                $inv = DB::table('pms_ar_invoices')->lockForUpdate()->find($a->ar_invoice_id);
                $open = round((float) $inv->open_amount + (float) $a->amount, 2);
                DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open,
                    'status' => $open + 0.005 >= (float) $inv->amount ? 'open' : 'partially_paid', 'updated_at' => now()]);
                DB::table('pms_ar_allocations')->where('id', $a->id)->update(['reversed_at' => now(), 'reversed_by' => $userId,
                    'reversed_on' => self::businessDate((int) $payment->property_id)]);
            }
            DB::table('pms_ar_payments')->where('id', $payment->id)->update(['unallocated_amount' => 0]);
            $bd = Property::query()->whereKey($payment->property_id)->value('current_business_date');

            return DB::table('pms_ar_payments')->insertGetId(['property_id' => $payment->property_id, 'ar_account_id' => $payment->ar_account_id,
                'business_date' => CarbonImmutable::parse($bd)->toDateString(), 'payment_date' => CarbonImmutable::parse($bd)->toDateString(),
                'transaction_code_id' => $payment->transaction_code_id, 'amount' => -(float) $payment->amount, 'unallocated_amount' => 0,
                'currency_code' => $payment->currency_code, 'reference' => 'İptal / Reversal #'.$payment->id, 'posted_by' => $userId, 'cashier_shift_id' => $shiftId,
                'reversal_of_id' => $payment->id, 'created_at' => now()]);
        });
    }

    private static function businessDate(int $propertyId): string
    {
        return CarbonImmutable::parse(Property::query()->whereKey($propertyId)->value('current_business_date'))->toDateString();
    }

    /** Dağıtımı geri alma (Suite8 un-allocation): fatura yeniden açılır, tutar tahsilatta dağıtılmamış kalır; başka faturaya dağıtılabilir. */
    public function unallocate(int $allocationId, ?int $userId): void
    {
        DB::transaction(function () use ($allocationId, $userId) {
            $a = DB::table('pms_ar_allocations')->lockForUpdate()->find($allocationId);
            if (! $a || $a->reversed_at) {
                throw new RuntimeException(__('pms.ar.err_unallocated'));
            }
            $payment = $a->ar_payment_id ? DB::table('pms_ar_payments')->lockForUpdate()->find($a->ar_payment_id) : null;
            if ($payment && ($payment->reversal_of_id || DB::table('pms_ar_payments')->where('reversal_of_id', $payment->id)->exists())) {
                throw new RuntimeException(__('pms.ar.err_reversed'));
            }
            $inv = DB::table('pms_ar_invoices')->lockForUpdate()->find($a->ar_invoice_id);
            $open = round((float) $inv->open_amount + (float) $a->amount, 2);
            DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open,
                'status' => $inv->status === 'disputed' ? 'disputed' : ($open + 0.005 >= (float) $inv->amount ? 'open' : 'partially_paid'), 'updated_at' => now()]);
            DB::table('pms_ar_allocations')->where('id', $a->id)->update(['reversed_at' => now(), 'reversed_by' => $userId, 'reversed_on' => self::businessDate((int) $inv->property_id)]);
            if ($payment) {
                DB::table('pms_ar_payments')->where('id', $payment->id)->update(['unallocated_amount' => round((float) $payment->unallocated_amount + (float) $a->amount, 2)]);
                Audit::record('ar_payment', (int) $payment->id, 'unallocated', ['invoice_id' => (int) $inv->id, 'amount' => (float) $a->amount], null, null, (int) $payment->property_id);
            } else {   // EKSIK-111: alacak uygulaması geri alınır, alacak yeniden açılır
                $credit = DB::table('pms_ar_invoices')->lockForUpdate()->find($a->credit_ar_invoice_id);
                $copen = round((float) $credit->open_amount - (float) $a->amount, 2);
                DB::table('pms_ar_invoices')->where('id', $credit->id)->update(['open_amount' => $copen,
                    'status' => $copen - 0.005 <= (float) $credit->amount ? 'open' : 'partially_paid', 'updated_at' => now()]);
                Audit::record('ar_invoice', (int) $credit->id, 'credit_unapplied', ['invoice_id' => (int) $inv->id, 'amount' => (float) $a->amount], null, null, (int) $credit->property_id);
            }
        });
    }

    /**
     * Suite8 Write-off: faturanın açık tutarı (ya da bir kısmı) neden koduyla silinir. Eksi satır (kind write_off) faturaya bağlanır,
     * fatura açık tutarı düşer; tamamı silinince durumu "silindi". Neden kodu kategorisi ar_write_off; kodda not zorunluysa not da.
     */
    public function writeOff(object $invoice, ?float $amount, int $reasonCodeId, ?string $note, ?int $userId): int
    {
        return DB::transaction(function () use ($invoice, $amount, $reasonCodeId, $note, $userId) {
            $inv = DB::table('pms_ar_invoices')->lockForUpdate()->find($invoice->id);
            if (! in_array($inv->kind, ['invoice', 'transfer_in'], true) || ! in_array($inv->status, ['open', 'partially_paid', 'disputed'], true) || (float) $inv->open_amount < 0.005) {
                throw new RuntimeException(__('pms.ar.err_not_open'));
            }
            $reason = DB::table('pms_reason_codes')->where('id', $reasonCodeId)->where('property_id', $inv->property_id)->where('category', 'ar_write_off')
                ->where('is_active', true)->first(['id', 'requires_note']);
            if (! $reason) {
                throw new RuntimeException(__('pms.ar.err_write_off_reason'));
            }
            if ($reason->requires_note && trim((string) $note) === '') {
                throw new RuntimeException(__('pms.ar.err_write_off_note'));
            }
            $amount = round($amount ?? (float) $inv->open_amount, 2);
            if ($amount < 0.01 || $amount > (float) $inv->open_amount + 0.001) {
                throw new RuntimeException(__('pms.ar.err_write_off_amount', ['max' => number_format((float) $inv->open_amount, 2, ',', '.')]));
            }
            $bd = self::businessDate((int) $inv->property_id);
            $id = DB::table('pms_ar_invoices')->insertGetId(['property_id' => $inv->property_id, 'ar_account_id' => $inv->ar_account_id, 'business_date' => $bd,
                'document_date' => $bd, 'due_date' => $bd, 'amount' => -$amount, 'open_amount' => 0, 'currency_code' => $inv->currency_code, 'status' => 'paid',
                'kind' => 'write_off', 'adjusts_invoice_id' => $inv->id, 'reason_code_id' => $reasonCodeId, 'note' => $note ? mb_substr($note, 0, 200) : null,
                'reference' => __('pms.ar.write_off'), 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            $open = round((float) $inv->open_amount - $amount, 2);
            DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open, 'status' => $open < 0.005 ? 'written_off' : 'partially_paid', 'updated_at' => now()]);
            Audit::record('ar_invoice', (int) $inv->id, 'written_off', ['open_amount' => (float) $inv->open_amount],
                ['amount' => $amount, 'reason_code_id' => $reasonCodeId, 'note' => $note], null, (int) $inv->property_id);

            return $id;
        });
    }

    /**
     * Hesaplar arası aktarım (Suite8 A/R Transfer): faturanın açık tutarı hedef hesaba geçer — kaynakta eksi satır (transfer_out) faturayı
     * kapatır, hedefte aynı vade ve belgeyle yeni satır (transfer_in) açılır. Hedef etkin, aynı tesis ve para biriminde olmalı.
     */
    public function transferInvoice(object $invoice, object $target, ?int $userId): int
    {
        return DB::transaction(function () use ($invoice, $target, $userId) {
            $inv = DB::table('pms_ar_invoices')->lockForUpdate()->find($invoice->id);
            if (! in_array($inv->kind, ['invoice', 'transfer_in'], true) || ! in_array($inv->status, ['open', 'partially_paid', 'disputed'], true) || (float) $inv->open_amount < 0.005) {
                throw new RuntimeException(__('pms.ar.err_not_open'));
            }
            if ((int) $target->id === (int) $inv->ar_account_id || (int) $target->property_id !== (int) $inv->property_id) {
                throw new RuntimeException(__('pms.ar.err_transfer_same'));
            }
            if ($target->status !== 'active') {
                throw new RuntimeException(__('pms.ar.err_status', ['number' => $target->account_number]));
            }
            if ($target->currency_code !== $inv->currency_code) {
                throw new RuntimeException(__('pms.ar.err_transfer_currency', ['number' => $target->account_number]));
            }
            $source = DB::table('pms_ar_accounts')->find($inv->ar_account_id);
            $bd = self::businessDate((int) $inv->property_id);
            $open = (float) $inv->open_amount;
            $base = ['property_id' => $inv->property_id, 'business_date' => $bd, 'document_date' => $bd, 'currency_code' => $inv->currency_code, 'invoice_id' => $inv->invoice_id,
                'folio_id' => $inv->folio_id, 'adjusts_invoice_id' => $inv->id, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()];
            DB::table('pms_ar_invoices')->insert($base + ['ar_account_id' => $inv->ar_account_id, 'due_date' => $bd, 'amount' => -$open, 'open_amount' => 0, 'status' => 'paid',
                'kind' => 'transfer_out', 'reference' => mb_substr(__('pms.ar.transfer_to', ['number' => $target->account_number]), 0, 100)]);
            $id = DB::table('pms_ar_invoices')->insertGetId($base + ['ar_account_id' => $target->id, 'due_date' => $inv->due_date, 'amount' => $open, 'open_amount' => $open,
                'status' => 'open', 'kind' => 'transfer_in', 'reference' => mb_substr(__('pms.ar.transfer_from', ['number' => $source->account_number]).($inv->reference ? ' · '.$inv->reference : ''), 0, 100)]);
            DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => 0, 'status' => 'transferred', 'updated_at' => now()]);
            Audit::record('ar_invoice', (int) $inv->id, 'transferred', ['account' => $source->account_number, 'open_amount' => $open],
                ['account' => $target->account_number, 'ar_invoice_id' => $id], null, (int) $inv->property_id);

            return $id;
        });
    }

    /**
     * Hesap bakiyesi (HATA-110: tek kaynak): bütün cari satırların tutarı − bütün tahsilatlar (ters kayıtlar eksi). Ekstrenin kapanış
     * bakiyesiyle aynı formül; durum alanına bakmaz — eksi elle borç (alacak düzeltmesi), silme ve aktarım her ekranda aynı sayılır.
     * Liste, yaşlandırma toplamı, kredi limiti denetimi ve hatırlatma mektubu bunu ya da aynı sonucu veren açık tutarları kullanır.
     */
    public function balance(int $accountId): float
    {
        return round((float) DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->sum('amount')
            - (float) DB::table('pms_ar_payments')->where('ar_account_id', $accountId)->sum('amount'), 2);
    }

    /**
     * Yaşlandırma: açık faturalar vade gününe göre (vadesi gelmemiş, 1–30, 31–60, 61–90, 90+ gün geçmiş), dağıtılmamış tahsilat ayrı.
     *
     * @return array<string, float>
     */
    public function aging(int $accountId, CarbonImmutable $asOf): array
    {
        $bd = DB::table('pms_ar_accounts as a')->join('pms_properties as p', 'p.id', '=', 'a.property_id')->where('a.id', $accountId)->value('p.current_business_date');
        if ($bd && $asOf->toDateString() < CarbonImmutable::parse($bd)->toDateString()) {
            return $this->agingAsOf($accountId, $asOf);
        }
        $buckets = array_fill_keys(array_keys(self::AGING), 0.0);
        // HATA-110: açık tutarı olan her satır (durumdan bağımsız: eski "paid" durumlu eksi elle borç da sayılır); kapalı satırın açığı 0
        foreach (DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->where('open_amount', '<>', 0)->get(['due_date', 'open_amount']) as $inv) {
            $late = (int) CarbonImmutable::parse($inv->due_date)->diffInDays($asOf, false);
            foreach (self::AGING as $key => [$from, $to]) {
                if (($from === null || $late >= $from) && ($to === null || $late <= $to)) {
                    $buckets[$key] += (float) $inv->open_amount;
                    break;
                }
            }
        }
        $buckets['unallocated'] = -(float) DB::table('pms_ar_payments')->where('ar_account_id', $accountId)->whereNull('reversal_of_id')->sum('unallocated_amount');
        $buckets['total'] = round(array_sum($buckets), 2);

        return array_map(fn ($v) => round($v, 2), $buckets);
    }

    /**
     * Geçmiş tarihli yaşlandırma (Suite8 A/R Aging "as of" tarih): o güne kadar yazılmış faturalar ve tahsilatlar; o güne kadar çevrilmiş
     * tahsilat sayılmaz. Tarihler ekstredeki gibi belge / tahsilat tarihidir. Dağıtım ve geri alma iş günüyle sayılır (allocated_on /
     * reversed_on); silme ve hesaplar arası aktarım ait olduğu faturanın açığını o günden itibaren düşürür.
     *
     * @return array<string, float>
     */
    private function agingAsOf(int $accountId, CarbonImmutable $asOf): array
    {
        $day = $asOf->toDateString();
        $payments = DB::table('pms_ar_payments as p')->where('p.ar_account_id', $accountId)->whereNull('p.reversal_of_id')->where('p.payment_date', '<=', $day)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pms_ar_payments as r')->whereColumn('r.reversal_of_id', 'p.id')->where('r.payment_date', '<=', $day))
            ->get(['p.id', 'p.amount']);
        // Dağıtım o gün geçerliyse: dağıtım günü ≤ tarih ve geri alınmamış ya da tarihten sonra geri alınmış (gün bilinmeyen eski kayıt sayılır)
        $live = fn ($q) => $q->where(fn ($q) => $q->whereNull('allocated_on')->orWhere('allocated_on', '<=', $day))
            ->where(fn ($q) => $q->whereNull('reversed_at')->orWhere('reversed_on', '>', $day)->orWhere(fn ($w) => $w->whereNull('reversed_on')));
        $allocations = DB::table('pms_ar_allocations')->whereIn('ar_payment_id', $payments->pluck('id'))->tap($live)
            ->get(['ar_payment_id', 'ar_invoice_id', 'amount']);
        $paid = $allocations->groupBy('ar_invoice_id')->map(fn ($g) => (float) $g->sum('amount'));
        // EKSIK-111: alacak uygulaması faturanın açığını düşürür, alacağın (eksi) açığını sıfıra yaklaştırır
        foreach (DB::table('pms_ar_allocations as x')->join('pms_ar_invoices as c', 'c.id', '=', 'x.credit_ar_invoice_id')->where('c.ar_account_id', $accountId)
            ->where('c.document_date', '<=', $day)->tap($live)->get(['x.credit_ar_invoice_id', 'x.ar_invoice_id', 'x.amount']) as $c) {
            $paid[$c->ar_invoice_id] = ($paid[$c->ar_invoice_id] ?? 0.0) + (float) $c->amount;
            $paid[$c->credit_ar_invoice_id] = ($paid[$c->credit_ar_invoice_id] ?? 0.0) - (float) $c->amount;
        }
        // Silme, dışarı aktarım ve folyodan çevrilme (FD-4): kendi kovası yok, ait olduğu faturanın açığını düşürür
        foreach (DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->whereIn('kind', self::ADJUSTING)->where('document_date', '<=', $day)
            ->get(['adjusts_invoice_id', 'amount']) as $adj) {
            $paid[$adj->adjusts_invoice_id] = ($paid[$adj->adjusts_invoice_id] ?? 0.0) - (float) $adj->amount;
        }
        $used = $allocations->groupBy('ar_payment_id')->map(fn ($g) => (float) $g->sum('amount'));

        $buckets = array_fill_keys(array_keys(self::AGING), 0.0);
        foreach (DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->where('document_date', '<=', $day)->whereIn('kind', ['invoice', 'transfer_in'])
            ->get(['id', 'due_date', 'amount']) as $inv) {
            $open = round((float) $inv->amount - ($paid[$inv->id] ?? 0.0), 2);
            if (abs($open) < 0.005) {
                continue;
            }
            $late = (int) CarbonImmutable::parse($inv->due_date)->diffInDays($asOf, false);
            foreach (self::AGING as $key => [$from, $to]) {
                if (($from === null || $late >= $from) && ($to === null || $late <= $to)) {
                    $buckets[$key] += $open;
                    break;
                }
            }
        }
        $buckets['unallocated'] = -round($payments->sum(fn ($p) => (float) $p->amount - ($used[$p->id] ?? 0.0)), 2);
        $buckets['total'] = round(array_sum($buckets), 2);

        return array_map(fn ($v) => round($v, 2), $buckets);
    }

    /**
     * Ekstre: açılış bakiyesi, dönemdeki faturalar ve tahsilatlar (tarih sırasıyla, yürüyen bakiye), kapanış bakiyesi.
     *
     * @return array{opening: float, closing: float, lines: Collection<int, object>}
     */
    public function statement(int $accountId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $before = fn () => (float) DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->where('document_date', '<', $from->toDateString())->sum('amount')
            - (float) DB::table('pms_ar_payments')->where('ar_account_id', $accountId)->where('payment_date', '<', $from->toDateString())->sum('amount');
        $opening = round($before(), 2);
        $invoices = DB::table('pms_ar_invoices as i')->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->leftJoin('pms_folios as f', 'f.id', '=', 'i.folio_id')
            ->where('i.ar_account_id', $accountId)->whereBetween('i.document_date', [$from->toDateString(), $to->toDateString()])
            ->get(['i.id', 'i.kind', 'i.document_date as date', 'i.due_date', 'i.amount', 'i.reference', 'inv.invoice_number', 'f.folio_number'])
            ->map(fn ($r) => in_array($r->kind, self::ADJUSTING, true)
                ? (object) ['date' => $r->date, 'kind' => 'invoice', 'document' => __('pms.ar.kinds.'.$r->kind), 'reference' => $r->reference, 'due_date' => null,
                    'debit' => 0.0, 'credit' => -(float) $r->amount]
                : (object) ['date' => $r->date, 'kind' => 'invoice', 'document' => $r->invoice_number ?: $r->folio_number, 'reference' => $r->reference,
                    'due_date' => $r->due_date, 'debit' => (float) $r->amount, 'credit' => 0.0]);
        $payments = DB::table('pms_ar_payments as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->where('p.ar_account_id', $accountId)->whereBetween('p.payment_date', [$from->toDateString(), $to->toDateString()])
            ->get(['p.id', 'p.payment_date as date', 'p.amount', 'p.reference', 'tc.name'])
            ->map(fn ($r) => (object) ['date' => $r->date, 'kind' => 'payment', 'document' => $r->name, 'reference' => $r->reference, 'due_date' => null,
                'debit' => 0.0, 'credit' => (float) $r->amount]);
        $running = $opening;
        $lines = $invoices->concat($payments)->sortBy(fn ($l) => $l->date.($l->kind === 'invoice' ? '0' : '1'))->values()
            ->map(function ($l) use (&$running) {
                // Suite8: alacak (ör. -200 fatura / kredi notu) Alacak sütununda pozitif; negatif tahsilat (iade) Borç sütununda. Bakiye aynı.
                if ($l->debit < 0) {
                    [$l->debit, $l->credit] = [0.0, $l->credit - $l->debit];
                }
                if ($l->credit < 0) {
                    [$l->debit, $l->credit] = [$l->debit - $l->credit, 0.0];
                }
                $running = round($running + $l->debit - $l->credit, 2);
                $l->balance = $running;

                return $l;
            });

        return ['opening' => $opening, 'closing' => $running, 'lines' => $lines];
    }
}
