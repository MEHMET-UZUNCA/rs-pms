<?php

namespace App\Domain\Receivables;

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
 */
class ArService
{
    public const AGING = ['current' => [null, 0], 'd30' => [1, 30], 'd60' => [31, 60], 'd90' => [61, 90], 'over90' => [91, null]];

    /** Profil türü → Fidelio hesap tipi (Accounts Types: CMP, AGT, IND) */
    public const TYPE_BY_PROFILE = ['company' => 'CMP', 'travel_agent' => 'AGT', 'source' => 'AGT', 'individual' => 'IND'];

    public function __construct(private readonly NumberSequenceService $numbers) {}

    /** @param array<string, mixed> $data */
    public function saveAccount(int $propertyId, array $data, ?object $account, ?int $userId): int
    {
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

    /** Folyodan şehir hesabına (City Ledger) aktarılan tutar → cari fatura. */
    public function cityLedger(object $account, int $folioId, float $amount, ?string $reference, ?int $userId): int
    {
        if ($account->status !== 'active') {
            throw new RuntimeException(__('pms.ar.err_status', ['number' => $account->account_number]));
        }
        if ($account->credit_limit !== null && GlobalSettings::value((int) $account->property_id, 'ar', 'check_credit_limit_on_checkout')
            && $this->balance((int) $account->id) + $amount > (float) $account->credit_limit + 0.005) {
            throw new RuntimeException(__('pms.ar.err_credit_limit', ['number' => $account->account_number, 'limit' => number_format((float) $account->credit_limit, 2, ',', '.')]));
        }
        $bd = CarbonImmutable::parse(Property::query()->whereKey($account->property_id)->value('current_business_date'));
        $invoiceId = DB::table('pms_invoices')->where('folio_id', $folioId)->whereNotIn('status', ['cancelled', 'void'])->orderByDesc('id')->value('id');

        return DB::table('pms_ar_invoices')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id, 'invoice_id' => $invoiceId,
            'folio_id' => $folioId, 'business_date' => $bd->toDateString(), 'document_date' => $bd->toDateString(),
            'due_date' => $bd->addDays((int) $account->payment_terms_days)->toDateString(), 'amount' => round($amount, 2), 'open_amount' => round($amount, 2),
            'currency_code' => $account->currency_code, 'status' => 'open', 'reference' => $reference ? mb_substr($reference, 0, 100) : null,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Elle borç (açılış bakiyesi, düzeltme): folyosuz cari fatura. */
    public function manualCharge(object $account, float $amount, string $documentDate, ?string $reference, ?int $userId): int
    {
        $bd = Property::query()->whereKey($account->property_id)->value('current_business_date');
        $date = CarbonImmutable::parse($documentDate);

        return DB::table('pms_ar_invoices')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id, 'business_date' => CarbonImmutable::parse($bd)->toDateString(),
            'document_date' => $date->toDateString(), 'due_date' => $date->addDays((int) $account->payment_terms_days)->toDateString(), 'amount' => round($amount, 2),
            'open_amount' => round($amount, 2), 'currency_code' => $account->currency_code, 'status' => $amount < 0 ? 'paid' : 'open', 'reference' => $reference,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Tahsilat: kayıt + dağıtım (verilen faturalara, yoksa en eski açık faturadan başlayarak).
     *
     * @param  list<int>  $invoiceIds
     */
    public function payment(object $account, int $codeId, float $amount, string $paymentDate, ?string $reference, ?int $userId, array $invoiceIds = [], ?int $shiftId = null): int
    {
        if ($amount <= 0) {
            throw new RuntimeException(__('pms.ar.err_amount'));
        }

        return DB::transaction(function () use ($account, $codeId, $amount, $paymentDate, $reference, $userId, $invoiceIds, $shiftId) {
            if ($shiftId) {
                CashierService::lockOpen($shiftId);   // HATA-65
            }
            $bd = Property::query()->whereKey($account->property_id)->value('current_business_date');
            $id = DB::table('pms_ar_payments')->insertGetId(['property_id' => $account->property_id, 'ar_account_id' => $account->id,
                'business_date' => CarbonImmutable::parse($bd)->toDateString(), 'payment_date' => $paymentDate, 'transaction_code_id' => $codeId,
                'amount' => round($amount, 2), 'unallocated_amount' => round($amount, 2), 'currency_code' => $account->currency_code, 'reference' => $reference,
                'cashier_shift_id' => $shiftId, 'posted_by' => $userId, 'created_at' => now()]);
            $this->allocate($id, $invoiceIds, $userId);
            Audit::record('ar_payment', $id, 'created', null, ['account' => $account->account_number, 'amount' => $amount, 'reference' => $reference], null, (int) $account->property_id);

            return $id;
        });
    }

    /** @param list<int> $invoiceIds */
    public function allocate(int $paymentId, array $invoiceIds, ?int $userId): void
    {
        $payment = DB::table('pms_ar_payments')->lockForUpdate()->find($paymentId);
        $left = (float) $payment->unallocated_amount;
        $invoices = DB::table('pms_ar_invoices')->where('ar_account_id', $payment->ar_account_id)->whereIn('status', ['open', 'partially_paid'])->where('open_amount', '>', 0)
            ->when($invoiceIds, fn ($q) => $q->whereIn('id', $invoiceIds))->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
        foreach ($invoices as $inv) {
            if ($left < 0.005) {
                break;
            }
            $part = round(min($left, (float) $inv->open_amount), 2);
            DB::table('pms_ar_allocations')->insert(['ar_payment_id' => $paymentId, 'ar_invoice_id' => $inv->id, 'amount' => $part, 'allocated_by' => $userId, 'created_at' => now()]);
            $open = round((float) $inv->open_amount - $part, 2);
            DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open, 'status' => $open < 0.005 ? 'paid' : 'partially_paid', 'updated_at' => now()]);
            $left = round($left - $part, 2);
        }
        DB::table('pms_ar_payments')->where('id', $paymentId)->update(['unallocated_amount' => $left]);
    }

    /** Tahsilat iptali: ters kayıt (eksi tutar), dağıtımlar geri alınır, faturalar yeniden açılır. */
    public function reversePayment(object $payment, ?int $userId, ?int $shiftId = null): int
    {
        if ($payment->reversal_of_id || DB::table('pms_ar_payments')->where('reversal_of_id', $payment->id)->exists()) {
            throw new RuntimeException(__('pms.ar.err_reversed'));
        }

        return DB::transaction(function () use ($payment, $userId, $shiftId) {
            if ($shiftId) {
                CashierService::lockOpen($shiftId);   // HATA-65
            }
            foreach (DB::table('pms_ar_allocations')->where('ar_payment_id', $payment->id)->whereNull('reversed_at')->get() as $a) {
                $inv = DB::table('pms_ar_invoices')->lockForUpdate()->find($a->ar_invoice_id);
                $open = round((float) $inv->open_amount + (float) $a->amount, 2);
                DB::table('pms_ar_invoices')->where('id', $inv->id)->update(['open_amount' => $open,
                    'status' => $open + 0.005 >= (float) $inv->amount ? 'open' : 'partially_paid', 'updated_at' => now()]);
                DB::table('pms_ar_allocations')->where('id', $a->id)->update(['reversed_at' => now(), 'reversed_by' => $userId]);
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

    /** Hesap bakiyesi: açık faturalar − dağıtılmamış tahsilat. */
    public function balance(int $accountId): float
    {
        $open = (float) DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->whereIn('status', ['open', 'partially_paid', 'disputed'])->sum('open_amount');
        $credit = (float) DB::table('pms_ar_payments')->where('ar_account_id', $accountId)->whereNull('reversal_of_id')->sum('unallocated_amount');

        return round($open - $credit, 2);
    }

    /**
     * Yaşlandırma: açık faturalar vade gününe göre (vadesi gelmemiş, 1–30, 31–60, 61–90, 90+ gün geçmiş), dağıtılmamış tahsilat ayrı.
     *
     * @return array<string, float>
     */
    public function aging(int $accountId, CarbonImmutable $asOf): array
    {
        $buckets = array_fill_keys(array_keys(self::AGING), 0.0);
        foreach (DB::table('pms_ar_invoices')->where('ar_account_id', $accountId)->whereIn('status', ['open', 'partially_paid', 'disputed'])->get(['due_date', 'open_amount']) as $inv) {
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
            ->get(['i.id', 'i.document_date as date', 'i.due_date', 'i.amount', 'i.reference', 'inv.invoice_number', 'f.folio_number'])
            ->map(fn ($r) => (object) ['date' => $r->date, 'kind' => 'invoice', 'document' => $r->invoice_number ?: $r->folio_number, 'reference' => $r->reference,
                'due_date' => $r->due_date, 'debit' => (float) $r->amount, 'credit' => 0.0]);
        $payments = DB::table('pms_ar_payments as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->where('p.ar_account_id', $accountId)->whereBetween('p.payment_date', [$from->toDateString(), $to->toDateString()])
            ->get(['p.id', 'p.payment_date as date', 'p.amount', 'p.reference', 'tc.name'])
            ->map(fn ($r) => (object) ['date' => $r->date, 'kind' => 'payment', 'document' => $r->name, 'reference' => $r->reference, 'due_date' => null,
                'debit' => 0.0, 'credit' => (float) $r->amount]);
        $running = $opening;
        $lines = $invoices->concat($payments)->sortBy(fn ($l) => $l->date.($l->kind === 'invoice' ? '0' : '1'))->values()
            ->map(function ($l) use (&$running) {
                $running = round($running + $l->debit - $l->credit, 2);
                $l->balance = $running;

                return $l;
            });

        return ['opening' => $opening, 'closing' => $running, 'lines' => $lines];
    }
}
