<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Exceptions\CreditLimitException;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Exceptions\RefundCapException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\NegativePostingPolicy;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\RefundCapService;
use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Cashiering\Services\VoucherService;
use App\Domain\Cashiering\Support\PostingSource;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositService;
use App\Domain\Reservations\Services\EarlyLateFeeService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\EarlyLateDecision;
use App\Domain\Reservations\Support\ReservationLock;
use App\Http\Controllers\Controller;
use App\Rules\NonZeroAmount;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Folyo (Fidelio "Billing"): rezervasyonun 8 penceresi ya da rezervasyonsuz hesap (FA). Kayıt at, ödeme, düzeltme (ters kayıt),
 * pencereler arası transfer, check-out. Bütün kayıtlar PostingService üzerinden (vergi kırılımı, kapalı gün/folyo kontrolü).
 */
class BillingController extends Controller
{
    public function __construct(private readonly PostingService $postings, private readonly FolioService $folios, private readonly CashierService $cashiers) {}

    public function reservation(Request $request, Reservation $reservation): View
    {
        $this->own($reservation->property_id);
        $reservation->load(['profile', 'room', 'roomType', 'rateCode']);
        $windows = Folio::where('reservation_id', $reservation->id)->get()->keyBy('window');
        $current = max(1, min(8, (int) $request->query('window', 1)));

        return $this->page($request, $reservation, $windows, $current, $windows->get($current));
    }

    public function account(Request $request, Folio $folio): View
    {
        $this->own($folio->property_id);
        if ($folio->reservation_id) {
            abort(404);
        }

        return $this->page($request, null, collect([1 => $folio]), 1, $folio);
    }

    public function post(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'], 'amount' => ['required', 'numeric', new NonZeroAmount, 'min:-99999999', 'max:99999999'],
            'quantity' => ['nullable', 'numeric', 'min:0.01', 'max:9999'], 'description' => ['nullable', 'string', 'max:100'],
            'credit_reason' => ['nullable', 'string', 'max:200'], 'currency_code' => ['nullable', 'string', 'size:3', 'exists:pms_currencies,code'],
        ], [], ['code' => __('pms.billing.department_code'), 'amount' => __('pms.billing.unit_price'), 'quantity' => __('pms.billing.qty'), 'credit_reason' => __('pms.credit.reason')]);
        $override = CreditLimitService::overrideReason($request);
        $property = app(Property::class);

        $code = TransactionCode::where('property_id', $property->id)->where('code', trim($data['code']))->where('is_active', true)->first();
        if (! $code || in_array($code->type, ['payment', 'deposit'], true)) {
            return back()->withInput()->withErrors(['code' => __('pms.billing.unknown_code', ['code' => $data['code']])]);
        }
        if (! $code->manual_post_allowed || $code->disabled_in_billing) {
            return back()->withInput()->withErrors(['code' => __('pms.billing.not_manual', ['code' => $code->code])]);
        }
        // Suite8 paid-out dövizde: misafire döviz nakit verilir; tutar o dövizde, günün Cash Rate'iyle (yoksa Posting Rate) TL'ye çevrilir,
        // döviz tutarı ve kur saklanır (kasa kapanışında o dövizin nakit satırından düşer). Döviz yalnız paid-out kodunda.
        $currency = strtoupper($data['currency_code'] ?? '');
        $amount = (float) $data['amount'];
        $quantity = (float) ($data['quantity'] ?? 1);
        if ($amount * $quantity < 0 && ! NegativePostingPolicy::allowed($property->id)) {   // SORU-33, Varsayılan (Suite8)
            return back()->withInput()->withErrors(['amount' => __('pms.billing.err_negative_right')]);
        }
        $attributes = [];
        if ($currency !== '' && $currency !== $property->base_currency) {
            if ($code->type !== 'paid_out') {
                return back()->withInput()->withErrors(['currency_code' => __('pms.paid_out.err_currency_only')]);
            }
            $rate = app(ExchangeRateService::class)->current($property->id, $currency);
            $value = (float) ($rate?->cash_rate ?: $rate?->posting_rate ?: 0);
            if ($value <= 0) {
                return back()->withInput()->withErrors(['currency_code' => __('pms.billing.no_rate', ['currency' => $currency])]);
            }
            $foreign = round($amount * $quantity, 2);
            $attributes = ['foreign_currency' => $currency, 'foreign_amount' => $foreign, 'foreign_unit_price' => round($amount, 2), 'exchange_rate' => $value];
            $data['description'] = ($data['description'] ?? null) ?: $code->name.' '.$currency.' '.self::money($foreign).' × '.number_format($value, 4, ',', '.');
            [$amount, $quantity] = [round($foreign * $value, 2), 1.0];
        }

        if (NonZeroAmount::isZero($amount * $quantity)) {   // birim fiyat × adet (ya da dövizden çevrilen tutar) kuruşa yuvarlanınca 0
            return back()->withInput()->withErrors(['amount' => __('pms.billing.err_zero_amount', ['attribute' => __('pms.billing.unit_price')])]);
        }

        return $this->run($request, function (Folio $folio) use ($code, $data, $request, $override, $amount, $quantity, $attributes, $property) {
            // Kredi limiti (SORU-19 / 2): yönlendirme varsa kaydın gideceği folyo denetlenir; aşımda amir onayı (yetki + neden) gerekir
            self::assertPreArrival($folio, $code);
            $target = $this->postings->routedFolio($folio, $code, open: false) ?? $folio;
            app(CreditLimitService::class)->assertWithinLimit($target, $this->postings->chargeTotal($target, $code, $amount * $quantity), $override, $request->user()->id);
            $posting = $this->postings->charge($folio, $code, $amount, $quantity, ($data['description'] ?? null) ?: null,
                $attributes + ['posted_by' => $request->user()->id, 'source' => 'manual', 'cashier_shift_id' => $this->cashiers->shiftFor($folio->property_id, $request->user())->id]);
            // Paid-out makbuzu (Suite8 "Print petty cash receipt by default"): ayar açıksa makbuz bağlantısı gösterilir
            if ($code->type === 'paid_out' && GlobalSettings::value($property->id, 'billing', 'petty_cash_receipt')) {
                session()->flash('paid_out_receipt', $posting->id);
            }

            return __('pms.billing.posted', ['code' => $code->code, 'name' => $code->name, 'amount' => self::money($posting->amount)]);
        });
    }

    /**
     * Ödeme. Döviz seçilirse tutar o dövizdedir: nakitte geçerli günün Cash Rate'i (yoksa Posting Rate), diğerlerinde Posting Rate ile
     * TL'ye çevrilir; döviz tutarı ve kur kayıtta saklanır (kasa kapanışında döviz olarak sayılır).
     */
    public function payment(Request $request, ExchangeRateService $rates): RedirectResponse
    {
        $property = app(Property::class);
        $data = $request->validate([
            'payment_code_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', new NonZeroAmount, 'min:-99999999', 'max:99999999'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:pms_currencies,code'], 'description' => ['nullable', 'string', 'max:100'],
            'ar_account_id' => ['nullable', 'integer'], 'voucher_number' => ['nullable', 'string', 'max:40'],
        ], [], ['payment_code_id' => __('pms.billing.payment_code'), 'amount' => __('pms.billing.amount'), 'voucher_number' => __('pms.vch.number')]);
        $code = TransactionCode::where('property_id', $property->id)->whereKey($data['payment_code_id'])->whereIn('type', ['payment', 'deposit'])->where('is_active', true)->firstOrFail();
        if ($code->disabled_in_payments) {   // FD-16: listede yok; elle gönderilen istek de reddedilir
            return back()->withInput()->withErrors(['payment_code_id' => __('pms.billing.err_code_disabled', ['code' => $code->code, 'where' => __('pms.dc.in_payments')])]);
        }
        $currency = strtoupper($data['currency_code'] ?? '') ?: ($code->currency_code ?: $property->base_currency);
        if ($code->payment_kind === 'voucher' && blank($data['voucher_number'] ?? null)) {   // hediye çeki: numara zorunlu
            return back()->withInput()->withErrors(['voucher_number' => __('pms.vch.err_number_required')]);
        }
        // Suite8 "Enable Foreign Currency Credit Cards": kapalıysa kartla dövizli tahsilat yok (iade yapılabilir)
        if ($code->payment_kind === 'card' && $currency !== $property->base_currency && (float) $data['amount'] > 0
            && ! GlobalSettings::value($property->id, 'billing', 'foreign_currency_cards')) {
            return back()->withInput()->withErrors(['currency_code' => __('pms.payment_receipt.err_foreign_card', ['currency' => $currency])]);
        }
        $voucherAmount = (float) $data['amount'];
        $attributes = ['posted_by' => $request->user()->id];
        $amount = (float) $data['amount'];
        $label = self::money($amount);
        if ($currency !== $property->base_currency) {
            $rate = $rates->current($property->id, $currency);
            $value = $rate ? (float) (in_array($code->payment_kind, ['cash', 'foreign_cash'], true) ? ($rate->cash_rate ?: $rate->posting_rate) : $rate->posting_rate) : 0.0;
            if ($value <= 0) {
                return back()->withInput()->withErrors(['currency_code' => __('pms.billing.no_rate', ['currency' => $currency])]);
            }
            $attributes += ['foreign_currency' => $currency, 'foreign_amount' => -round($amount, 2), 'foreign_unit_price' => round($amount, 2), 'exchange_rate' => $value];
            $label = $currency.' '.self::money($amount).' × '.number_format($value, 4, ',', '.');
            $data['description'] = ($data['description'] ?? null) ?: $code->name.' '.$label;
            $amount = round($amount * $value, 2);
        }

        if (NonZeroAmount::isZero($amount)) {   // dövizden çevrilen tutar kuruşa yuvarlanınca 0
            return back()->withInput()->withErrors(['amount' => __('pms.billing.err_zero_amount', ['attribute' => __('pms.billing.amount')])]);
        }

        return $this->run($request, function (Folio $folio) use ($code, $data, $request, $amount, $attributes, $label, $currency, $voucherAmount, $property) {
            self::assertPreArrival($folio, $code);
            if ($code->type === 'payment' && $amount < 0) {   // SORU-35: iade alacak bakiyesiyle sınırlı (depozito iadesi ayrı, HATA-120)
                app(RefundCapService::class)->assert($request, $folio, $currency, $property->base_currency, round(abs($voucherAmount), 2), (float) ($attributes['exchange_rate'] ?? 1.0));
            }
            $voucher = $code->payment_kind === 'voucher'
                ? app(VoucherService::class)->forPayment($folio->property_id, (int) $code->id, (string) $data['voucher_number'], $voucherAmount, $currency) : null;
            if ($voucher) {
                $data['description'] = ($data['description'] ?? null) ?: $code->name.' '.$voucher->number;
            }
            // Şehir hesabı (City Ledger): tutar cari hesaba fatura olarak düşer (Cashiering → Cari hesaplar)
            $account = $code->payment_kind === 'city_ledger' ? $this->arAccount($folio, $data['ar_account_id'] ?? null, $request->user()->id) : null;
            $posting = $this->postings->payment($folio, $code, $amount, ($data['description'] ?? null) ?: ($account ? $code->name.' '.$account->account_number.' '.$account->name : null),
                $attributes + ['cashier_shift_id' => $this->cashiers->shiftFor($folio->property_id, $request->user())->id]);
            if ($account) {
                try {
                    app(ArService::class)->cityLedger($account, $posting, $folio->folio_number.' '.($folio->name ?: $folio->reservation?->profile?->display_name), $request->user()->id);
                } catch (\RuntimeException $e) {
                    throw new PostingException($e->getMessage());
                }
            }
            if ($voucher) {
                app(VoucherService::class)->markUsed($voucher, (int) $posting->id, $voucherAmount, $request->user()->id);
            }
            if (self::hasPaymentReceipt($code)) {   // Suite8 "Enable Payment Receipts"
                session()->flash('payment_receipt', $posting->id);
            }
            if ($code->type === 'deposit' && $folio->reservation_id) {   // depozito isteği ödendi
                app(DepositService::class)->matchPayment(Reservation::findOrFail($folio->reservation_id), $posting->id);
            }
            // Suite8 kur farkı: döviz bakiyesi kapandı, otel para birimi farkı kaldıysa kur farkı kodu otomatik yazılır
            $diff = isset($attributes['foreign_currency']) && $code->type === 'payment'
                ? $this->postings->exchangeDifference($posting->folio()->firstOrFail(), $currency, $request->user()->id) : null;
            if ($diff) {
                return __('pms.billing.paid', ['amount' => $label.' ('.$code->name.')']).' '.__('pms.fx_diff.posted', ['amount' => self::money((float) $diff->amount)]);
            }

            return __('pms.billing.paid', ['amount' => $label.' ('.$code->name.')']);
        });
    }

    /** Ödeme makbuzu basılır mı: ayar açık, para alınan / iade edilen ödeme ya da depozito (cari hesaba aktarım ve depozito mahsubu değil). */
    private static function hasPaymentReceipt(object $code): bool
    {
        return in_array($code->type, ['payment', 'deposit'], true) && ! in_array($code->payment_kind, ['city_ledger', 'deposit_applied', 'withholding'], true)
            && GlobalSettings::value(app(Property::class)->id, 'billing', 'payment_receipts');
    }

    /** Paid-out ve ödeme makbuzu (Suite8 petty cash receipt: misafire verilen tutar, döviz ve kur, imza alanları. Yeniden basılabilir. */
    public function paidOutReceipt(Posting $posting): View
    {
        $this->own($posting->property_id);
        $code = TransactionCode::query()->findOrFail($posting->transaction_code_id);
        $payment = self::hasPaymentReceipt($code);
        abort_unless(($code->type === 'paid_out' || $payment) && ! $posting->reversal_of_id, 404);
        $folio = Folio::query()->findOrFail($posting->folio_id);
        $reservation = $folio->reservation_id ? Reservation::with(['room', 'profile'])->find($folio->reservation_id) : null;

        return view($payment ? 'cashiering.print.payment' : 'cashiering.print.paid-out', ['p' => $posting, 'code' => $code, 'folio' => $folio, 'reservation' => $reservation,
            'property' => app(Property::class), 'user' => DB::table('pms_users')->where('id', $posting->posted_by)->value('username'),
            'back' => $reservation ? route('billing.reservation', [$reservation->id, 'window' => $folio->window]) : route('billing.account', $folio)]);
    }

    public function correct(Request $request, Posting $posting): RedirectResponse
    {
        $this->own($posting->property_id);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200'], 'reason_code_id' => ['nullable', 'integer',   // Suite8: düzeltme nedeni (isteğe bağlı)
            Rule::exists('pms_reason_codes', 'id')->where('property_id', $posting->property_id)->where('category', 'correction')]]);
        try {
            $this->postings->reverse($posting, isset($data['reason_code_id']) ? (int) $data['reason_code_id'] : null, $data['note'] ?? null, $request->user()->id);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.billing.reversed_ok'));
    }

    /**
     * Aktarım (Suite8 Transfer): seçili kayıt ve işaretlenen kayıtlar (posting_ids) aynı folyodan hedefe gider. Hedef: aynı rezervasyonun
     * penceresi ya da başka oda (içerideki tek rezervasyon), onay no (içerideki rezervasyon) veya açık finansal hesap (FA no); FA'dan da
     * aktarılır. Bağlı indirim harcamayla taşınır (PostingService::transfer); kredi limiti engellemez, artarsa uyarır. Denetim kaydı yazılır.
     */
    public function transfer(Request $request, Posting $posting): RedirectResponse
    {
        $this->own($posting->property_id);
        $data = $request->validate([
            'window' => ['nullable', 'integer', 'min:1', 'max:8'],
            'target_type' => ['nullable', Rule::in(['room', 'confirmation', 'account'])], 'target' => ['nullable', 'string', 'max:30'],
            'posting_ids' => ['nullable', 'array', 'max:500'], 'posting_ids.*' => ['integer'],
        ]);
        $source = $posting->folio;
        $limits = app(CreditLimitService::class);
        try {
            $target = trim((string) ($data['target'] ?? '')) !== ''
                ? $this->transferTarget((int) $posting->property_id, (string) ($data['target_type'] ?? 'room'), trim((string) $data['target']))
                : ($source->reservation && ! empty($data['window']) ? $this->folios->window($source->reservation, (int) $data['window'])
                    : throw new PostingException(__('pms.billing.err_transfer_target')));
            if ((int) $target->id === (int) $source->id) {
                throw new PostingException(__('pms.err.same_folio'));
            }
            if ($target->no_post) {
                throw new PostingException(__('pms.fa.err_no_post', ['number' => $target->folio_number]));
            }
            $ids = collect($data['posting_ids'] ?? [])->map(fn ($id) => (int) $id)->push((int) $posting->id)->unique()->sort()->values();
            $before = $limits->exceeds($target);
            [$count, $amount] = DB::transaction(function () use ($ids, $source, $target, $request) {
                ReservationLock::rows([$source->reservation_id, $target->reservation_id]);   // iki yönlü eşzamanlı aktarım kilitlenmez
                $rows = Posting::query()->whereIn('id', $ids)->where('folio_id', $source->id)->whereNull('reversal_of_id')->orderBy('id')->get();
                if ($rows->count() !== $ids->count()) {
                    throw new PostingException(__('pms.billing.err_transfer_rows'));
                }
                $count = 0;
                $balance = fn () => (float) DB::table('pms_folios')->where('id', $target->id)->value('balance');
                $amount = -$balance();   // birlikte taşınan indirim ve düzeltmeler dahil net
                foreach ($rows as $row) {
                    if ($row->fresh()->reversed_by_id && ($row->kind === 'discount' || $row->adjustment_of_id)) {
                        continue;   // harcamasıyla birlikte zaten taşındı
                    }
                    $this->postings->transfer($row, $target, $request->user()->id);
                    $count++;
                }
                $amount += $balance();
                Audit::record('folio', (int) $source->id, 'postings_transferred', null, ['to_folio_id' => (int) $target->id, 'to_folio' => $target->folio_number,
                    'posting_ids' => $ids->all(), 'count' => $count, 'amount' => round($amount, 2)], null, (int) $source->property_id);

                return [$count, $amount];
            });
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }
        $sameReservation = $target->reservation_id && (int) $target->reservation_id === (int) $source->reservation_id;
        $label = $sameReservation ? __('pms.billing.window', ['n' => $target->window])
            : trim(__($target->reservation_id ? 'pms.billing.folio_ref' : 'pms.billing.account_ref', ['no' => $target->folio_number]).' '.($target->name ?: $target->reservation?->profile?->display_name));
        $back = back()->with('status', $sameReservation && $count === 1 ? __('pms.billing.transferred', ['n' => $target->window])
            : __('pms.billing.transferred_many', ['count' => $count, 'target' => $label, 'amount' => self::money($amount)]));
        // Aktarım engellenmez; hedef hesap kredi limitini (yeniden / daha çok) aşıyorsa uyarı gösterilir
        $after = $limits->exceeds($target->fresh());
        if ($after && (! $before || $after['over'] > $before['over'] + 0.005)) {
            $back->with('alerts', [__('pms.credit.transfer_warning', ['folio' => $target->folio_number, 'source' => __('pms.credit.sources.'.$after['source']),
                'limit' => number_format($after['limit'], 2, ',', '.'), 'balance' => number_format($after['balance'], 2, ',', '.'), 'over' => number_format($after['over'], 2, ',', '.')])]);
        }

        return $back;
    }

    /** Suite8 Split: kaydı tutar, yüzde ya da adetle ikiye böler (PostingService::split); denetim kaydı yazılır. */
    public function split(Request $request, Posting $posting): RedirectResponse
    {
        $this->own($posting->property_id);
        $request->merge(['split_value' => AmountInput::normalize(trim((string) $request->input('split_value')))]);
        $data = $request->validate(['split_mode' => ['required', Rule::in(['amount', 'percent', 'quantity'])], 'split_value' => ['required', 'numeric', new NonZeroAmount]],
            [], ['split_value' => __('pms.split.value')]);
        try {
            [$a, $b] = $this->postings->split($posting, $data['split_mode'], (float) $data['split_value'], $request->user()->id);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }
        Audit::record('folio', (int) $posting->folio_id, 'posting_split', ['posting_id' => (int) $posting->id, 'amount' => (float) $posting->amount],
            ['mode' => $data['split_mode'], 'value' => (float) $data['split_value'], 'parts' => [(int) $a->id, (int) $b->id], 'amounts' => [(float) $a->amount, (float) $b->amount]],
            null, (int) $posting->property_id);

        return back()->with('status', __('pms.split.done', ['a' => self::money($a->amount), 'b' => self::money($b->amount)]));
    }

    /** Suite8 Adjust: seçili kaydın bir kısmını neden koduyla düzeltir (yetki cashiering.adjust); denetim kaydı yazılır. */
    public function adjust(Request $request, Posting $posting): RedirectResponse
    {
        $this->own($posting->property_id);
        $request->merge(['adjust_amount' => AmountInput::normalize(trim((string) $request->input('adjust_amount')))]);
        $data = $request->validate(['adjust_amount' => ['required', 'numeric', 'gt:0'], 'reason_code_id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:200']], [], ['adjust_amount' => __('pms.adjust.amount'), 'reason_code_id' => __('pms.adjust.reason')]);
        try {
            $row = $this->postings->adjust($posting, (float) $data['adjust_amount'], (int) $data['reason_code_id'], $data['note'] ?? null, $request->user()->id);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }
        Audit::record('folio', (int) $posting->folio_id, 'posting_adjusted', ['posting_id' => (int) $posting->id, 'amount' => (float) $posting->amount],
            ['adjustment_id' => (int) $row->id, 'amount' => (float) $row->amount, 'reason_code_id' => (int) $data['reason_code_id'], 'note' => $data['note'] ?? null],
            null, (int) $posting->property_id);

        return back()->with('status', __('pms.adjust.done', ['amount' => self::money($row->amount)]));
    }

    /** Aktarım hedefi: oda no → odadaki içerideki tek rezervasyonun 1. penceresi; onay no → içerideki rezervasyon; FA no → açık finansal hesap. */
    private function transferTarget(int $propertyId, string $type, string $value): Folio
    {
        $inHouse = fn () => Reservation::query()->where('property_id', $propertyId)->where('status', 'in_house');
        if ($type === 'account') {
            return Folio::query()->where('property_id', $propertyId)->whereNull('reservation_id')->where('folio_number', $value)->where('status', 'open')->first()
                ?? throw new PostingException(__('pms.billing.err_target_not_found', ['target' => $value]));
        }
        $found = $type === 'confirmation'
            ? $inHouse()->where('confirmation_number', $value)->get()
            : $inHouse()->whereHas('room', fn ($q) => $q->where('number', $value))->get();
        if ($found->count() > 1) {
            throw new PostingException(__('pms.billing.err_room_shared', ['room' => $value]));
        }

        return $found->isEmpty() ? throw new PostingException(__('pms.billing.err_target_not_found', ['target' => $value]))
            : $this->folios->window($found->first(), 1);
    }

    public function checkOut(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->own($reservation->property_id);
        $options = app(ReservationOptionsService::class);
        // Suite8: çıkış uyarıları ve elde tutulan güvence depozitosu ilk denemede gösterilir; "yine de çıkış" ile geçilir
        $messages = $options->messagesFor($reservation, 'check_out');
        if ($held = $options->depositHeld($reservation)) {   // HATA-58: döviz bazında
            $messages[] = __('pms.opt.deposit_held', ['amount' => ReservationOptionsService::formatHeld($held)]);
        }
        if ($messages && ! $request->boolean('alerts_seen')) {
            // "Yine de çık" formu ilk isteğin alanlarını (ör. bakiyeyi cari hesaba aktar) aynen tekrar gönderir
            return back()->with('alerts', $messages)->with('alerts_confirm', route('billing.check-out', $reservation))
                ->with('alerts_fields', collect($request->except(['_token', 'alerts_seen']))->filter(fn ($v) => is_scalar($v))->all());
        }
        $opt = GlobalSettings::get($reservation->property_id, 'billing');
        $account = null;
        // HATA-124 (Suite8): günübirlik oda ücreti çıkış başlarken, çıkış işleminden önce ve ayrı yazılır; çıkış bakiye yüzünden reddedilse
        // de folyoda kalır, kasiyer tahsil edip yeniden çıkış yapar
        $fee = EarlyLateDecision::fromRequest($request);
        try {
            // Suite8 Late Departure (Ask): soru her kayıttan önce gelir; pencereden vazgeçilirse hiçbir şey yazılmamış olur
            if ($reservation->status === 'in_house') {
                app(EarlyLateFeeService::class)->decide($reservation, 'late_departure', $fee);
            }
            $dayUse = $service->postDayUse($reservation, $request->user()->id);
            // HATA-127: kullanılmayan "credit" hakkı da çıkıştan önce ve ayrı yazılır; reddedilen çıkışta iade edilecek tutar görünür
            $credit = $service->settleAllowances($reservation, $request->user()->id);
            // Suite8 Late Departure ücreti de öyle
            $late = $service->postLateDeparture($reservation, $request->user()->id, $fee);
        } catch (EarlyLateFeeException $e) {
            return $this->askLateDeparture($request, $reservation, $e);
        } catch (ReservationException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }
        try {
            DB::transaction(function () use ($request, $reservation, $service, $opt, $options, $fee, &$account) {
                $service->lockForWrite($reservation);
                // Fidelio "Check-out without closing folio" + "automatic FA creation upon check-out": bakiye yeni hesaba (FA) aktarılır
                $open = $reservation->folios()->where('status', 'open')->where('balance', '<>', 0)->get();
                if ($open->isNotEmpty() && $request->boolean('to_account') && $opt['checkout_without_closing_folio'] && $opt['auto_fa_on_checkout']) {
                    $account = $this->balanceToAccount($reservation, $open, $request->user()->id);
                }
                $service->checkOut($reservation, $request->user()->id, $fee);
                $options->releaseAuthorizations($reservation);   // kart ön provizyonları çıkışta bırakılır
            });
        } catch (EarlyLateFeeException $e) {   // tampon tam bu arada doldu
            return $this->askLateDeparture($request, $reservation, $e);
        } catch (ReservationException|PostingException $e) {
            $balance = (float) $reservation->folios()->where('status', 'open')->sum('balance');
            // Düşük o: bakiye eksiyse (misafirin alacağı) "iade edilecek tutar" (HATA-127 iletisi gibi)
            $due = $dayUse != 0 ? __($balance < 0 ? 'pms.billing.day_use_posted_refund' : 'pms.billing.day_use_posted', ['amount' => self::money($dayUse),
                'currency' => $reservation->currency_code, 'balance' => self::money(abs($balance))]).' ' : '';
            if ($credit != 0) {
                $due .= __($balance < 0 ? 'pms.billing.allowance_credited_refund' : 'pms.billing.allowance_credited', ['amount' => self::money(-$credit),
                    'currency' => $reservation->currency_code, 'balance' => self::money(abs($balance))]).' ';
            }
            if ($late != 0) {
                $due .= __('pms.elf.late_posted', ['amount' => self::money($late), 'currency' => app(Property::class)->base_currency, 'balance' => self::money($balance)]).' ';
            }

            return back()->with('error', $due.$e->getMessage());
        }
        if ($account) {
            return redirect()->route('billing.account', $account)->with('status', __('pms.billing.checked_out_to_account', ['name' => $reservation->profile?->display_name, 'number' => $account->folio_number]));
        }

        return redirect()->route('reservations.navigator', ['f' => 'departed'])
            ->with('status', __('pms.billing.checked_out', ['name' => $reservation->profile?->display_name]))->with('warning', $service->takeWarnings());
    }

    /** Late Departure sorusu: ilk isteğin alanları ve görülmüş çıkış uyarısı pencereyle birlikte yeniden gönderilir. */
    private function askLateDeparture(Request $request, Reservation $reservation, EarlyLateFeeException $e): RedirectResponse
    {
        return back()->with('early_late_fee', app(EarlyLateFeeService::class)->dialog($reservation, 'check_out', route('billing.check-out', $reservation), $e->quote,
            ['alerts_seen' => '1'] + $request->all(), $e->error));
    }

    /** Folyo → C/O Options → Early Arrival / Late Departure: elle kayıt (eylem Do nothing iken de). Pencere folyonun ?fee=<tür> adresinde açılır. */
    public function postEarlyLateFee(Request $request, Reservation $reservation, string $type, EarlyLateFeeService $fees): RedirectResponse
    {
        $this->own($reservation->property_id);
        $decision = EarlyLateDecision::fromRequest($request);
        if (! $decision?->post) {
            return redirect()->route('billing.reservation', [$reservation, 'fee' => $type]);
        }
        try {
            $posting = $fees->postManual($reservation, $type, $decision, $request->user()->id, $this->cashiers->shiftFor($reservation->property_id, $request->user())->id);
        } catch (EarlyLateFeeException $e) {
            return redirect()->route('billing.reservation', $reservation)->with('early_late_fee', $this->earlyLateDialog($reservation, $type, $e->quote, $e->error));
        } catch (ReservationException|PostingException $e) {
            return redirect()->route('billing.reservation', $reservation)->with('error', $e->getMessage());
        }

        return redirect()->route('billing.reservation', $reservation)->with('status', __('pms.elf.posted', ['type' => __('pms.elf.types.'.$type),
            'amount' => self::money($posting->amount).' '.app(Property::class)->base_currency]));
    }

    /** @return array<string, mixed> */
    private function earlyLateDialog(Reservation $reservation, string $type, array $quote, ?string $error = null): array
    {
        $fees = app(EarlyLateFeeService::class);
        $blocker = $fees->manualBlocker($reservation, $type) ?? (Gate::allows('permission', 'cashiering.post') ? null : __('pms.elf.err_post_right'));

        return $fees->dialog($reservation, 'manual', route('billing.early-late-fee.post', [$reservation, $type]), $quote, [], $error, $blocker);
    }

    /** Şehir hesabı için cari hesap: seçilen; yoksa rezervasyonun şirketi / acentası ya da folyonun ödeyicisi (ayar açıksa hesap açılır). */
    private function arAccount(Folio $folio, ?int $accountId, int $userId): object
    {
        $ar = app(ArService::class);
        if ($accountId) {
            return DB::table('pms_ar_accounts')->where('property_id', $folio->property_id)->where('id', $accountId)->whereNull('deleted_at')->first()
                ?? throw new PostingException(__('pms.ar.err_account'));
        }
        $r = $folio->reservation;
        foreach (array_filter([$r?->company_profile_id, $r?->agent_profile_id, $folio->payee_profile_id]) as $profileId) {
            if ($account = $ar->accountForProfile($folio->property_id, (int) $profileId, $userId)) {
                return $account;
            }
        }

        throw new PostingException(__('pms.ar.err_account'));
    }

    /** Bakiyeli check-out: misafir adına rezervasyonsuz hesap (PM grubu, FA varsayılan pazarı) açılır, açık kayıtlar oraya aktarılır. */
    private function balanceToAccount(Reservation $reservation, $folios, int $userId): Folio
    {
        $p = $reservation->property_id;
        $market = GlobalSettings::value($p, 'billing', 'fa_default_market');
        $account = $this->folios->saveAccount($p, [
            'name' => mb_substr('C/O '.$reservation->confirmation_number.' '.($reservation->profile?->display_name ?? ''), 0, 100),
            'folio_group_id' => DB::table('pms_folio_groups')->where('property_id', $p)->where('code', 'PM')->value('id'),
            'market_segment_id' => $market ? DB::table('pms_market_segments')->where('property_id', $p)->where('code', $market)->value('id') : $reservation->market_segment_id,
            'payee_profile_id' => $reservation->profile_id, 'currency_code' => $reservation->currency_code, 'valid_from' => null,
        ], null, $userId);
        foreach ($folios as $folio) {
            $postings = Posting::query()->where('folio_id', $folio->id)->whereNull('reversed_by_id')->whereNull('reversal_of_id')->orderBy('id')->get();
            foreach ($postings as $posting) {
                if (Posting::query()->whereKey($posting->id)->value('reversed_by_id')) {
                    continue;   // bağlı indirim ve düzeltme harcamasıyla birlikte zaten aktarıldı
                }
                $this->postings->transfer($posting, $account, $userId);
            }
        }

        return $account->fresh();
    }

    /**
     * SORU-13: kasada vergi muafiyeti uygula / kaldır (cashiering.tax_exemption_apply). Rezervasyon folyosunda rezervasyonun, hesapta (FA)
     * hesabın muafiyeti değişir; yalnız bundan sonraki kayıtları etkiler (atılmış kayıt düzeltilip yeniden atılır).
     */
    public function taxExemption(Request $request, Folio $folio): RedirectResponse
    {
        $this->own($folio->property_id);
        $p = (int) $folio->property_id;
        abort_unless(TaxExemptionService::enabled($p), 403);
        $current = app(TaxExemptionService::class)->forFolio($folio);
        $id = $request->validate(['tax_exemption_id' => ['nullable', 'integer', Rule::exists('pms_tax_exemptions', 'id')->where('property_id', $p)
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) $current))]], [], ['tax_exemption_id' => __('pms.tax_ex.field')])['tax_exemption_id'] ?? null;
        $id = $id ? (int) $id : null;
        if ($folio->reservation_id) {
            $reservation = Reservation::query()->findOrFail($folio->reservation_id);
            $reservation->update(['tax_exemption_id' => $id, 'updated_by' => $request->user()->id]);   // denetim kaydı modelden
        } else {
            $folio->update(['tax_exemption_id' => $id]);   // denetim kaydı modelden
        }
        $code = $id ? DB::table('pms_tax_exemptions')->where('id', $id)->value('code') : null;

        return back()->with('status', $code ? __('pms.tax_ex.applied', ['code' => $code]) : __('pms.tax_ex.removed'));
    }

    /** FD-16: "Ön kayıtta kapalı" kod, misafir girmeden rezervasyonun folyosuna yazılmaz. */
    private static function assertPreArrival(Folio $folio, TransactionCode $code): void
    {
        if ($code->disabled_in_prearrival && self::preArrival($folio->reservation)) {
            throw new PostingException(__('pms.billing.err_code_disabled', ['code' => $code->code, 'where' => __('pms.dc.in_prearrival')]));
        }
    }

    private static function preArrival(?Reservation $reservation): bool
    {
        return in_array($reservation?->status, ['tentative', 'confirmed', 'waitlist'], true);
    }

    /** Hedef folyo: FA ise folio_id, rezervasyonsa rezervasyon + pencere (pencere yoksa açılır). */
    private function run(Request $request, \Closure $action): RedirectResponse
    {
        $target = $request->validate(['folio_id' => ['nullable', 'integer'], 'reservation_id' => ['nullable', 'integer'], 'window' => ['nullable', 'integer', 'min:1', 'max:8']]);
        try {
            $message = DB::transaction(function () use ($target, $action) {
                if (! empty($target['reservation_id'])) {
                    $reservation = Reservation::findOrFail($target['reservation_id']);
                    $this->own($reservation->property_id);
                    $folio = $this->folios->window($reservation, (int) ($target['window'] ?? 1));
                } else {
                    $folio = Folio::findOrFail($target['folio_id'] ?? 0);
                    $this->own($folio->property_id);
                }

                return $action($folio);
            });
        } catch (PostingException $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('credit_limit', $e instanceof CreditLimitException)
                ->with('refund_cap', $e instanceof RefundCapException);
        }

        return back()->with('status', $message);
    }

    private function page(Request $request, ?Reservation $reservation, $windows, int $current, ?Folio $folio): View
    {
        $showReversed = $request->boolean('corrections');
        $postings = $folio ? DB::table('pms_postings as p')
            ->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->leftJoin('pms_users as u', 'u.id', '=', 'p.posted_by')
            ->where('p.folio_id', $folio->id)
            ->when(! $showReversed, fn ($q) => $q->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id'))
            ->when(! GlobalSettings::value(app(Property::class)->id, 'billing', 'show_zero_postings'), fn ($q) => $q->where('p.amount', '!=', 0))   // Fidelio "Show 0 postings"
            ->orderBy('p.id')
            ->get(['p.id', 'p.business_date', 'tc.code', 'tc.type', 'tc.payment_kind', 'p.description', 'p.quantity', 'p.amount', 'p.net_amount', 'p.tax_amount',
                'p.reference', 'p.kind', 'p.invoice_id', 'p.reversed_by_id', 'p.reversal_of_id', 'p.source', 'u.username', 'p.created_at']) : collect();
        $p = app(Property::class)->id;
        $fee = $reservation && in_array($request->query('fee'), EarlyLateFeeService::TYPES, true) ? $request->query('fee') : null;

        return view('cashiering.billing', [
            'earlyLateFee' => $fee ? $this->earlyLateDialog($reservation, $fee, app(EarlyLateFeeService::class)->quote($reservation, $fee)) : null,   // C/O Options
            'reservation' => $reservation, 'windows' => $windows, 'current' => $current, 'folio' => $folio, 'postings' => $postings,
            'sources' => PostingSource::labels($postings->pluck('id')),   // HATA-160: yönlendirilen kaydın odası ve misafiri
            'windowTypes' => FolioService::windowTypeNames($p),   // SORU-19 / 6, düşük m: sistem tipleri kullanıcının dilinde
            'showReversed' => $showReversed, 'receiptIds' => $postings->filter(fn ($x) => self::hasPaymentReceipt($x))->pluck('id')->flip(),
            'canAdjust' => Gate::allows('permission', 'cashiering.adjust'),
            'adjustReasons' => Gate::allows('permission', 'cashiering.adjust') || Gate::allows('permission', 'cashiering.reverse') ? DB::table('pms_reason_codes')->where('property_id', $p)->where('category', 'correction')
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']) : collect(),   // Suite8 Adjust
            'paymentCodes' => TransactionCode::where('property_id', $p)->whereIn('type', ['payment', 'deposit'])->where('is_active', true)
                ->where('disabled_in_payments', false)->when(self::preArrival($reservation), fn ($q) => $q->where('disabled_in_prearrival', false))->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']),
            'currencies' => DB::table('pms_exchange_rates as e')->where('e.property_id', $p)->where('e.rate_type', 'day')->distinct()->orderBy('e.currency_code')->pluck('e.currency_code'),
            'baseCurrency' => app(Property::class)->base_currency,
            'billTo' => $folio ? app(InvoiceService::class)->defaultBillTo($folio) : null,
            'accountReason' => $folio ? app(InvoiceService::class)->accountReason($folio) : null,
            'invoices' => $folio ? DB::table('pms_invoices')->where('folio_id', $folio->id)->orderBy('id')->get(['id', 'invoice_number', 'total_gross', 'status', 'type']) : collect(),
            'pendingCount' => ($pending = $folio ? app(InvoiceService::class)->pending($folio) : collect())->count(), 'pendingAmount' => (float) $pending->sum('amount'),
            'arAccounts' => DB::table('pms_ar_accounts')->where('property_id', $p)->whereNull('deleted_at')->where('status', 'active')->orderBy('name')->get(['id', 'account_number', 'name']),
            'cityLedgerCodes' => TransactionCode::where('property_id', $p)->where('payment_kind', 'city_ledger')->pluck('id'),
            'voucherCodes' => TransactionCode::where('property_id', $p)->where('payment_kind', 'voucher')->pluck('id'),
            // SORU-13: geçerli muafiyet ve (yetkiyle) değiştirme listesi
            'exemption' => $folio && TaxExemptionService::enabled($p) && ($exId = app(TaxExemptionService::class)->forFolio($folio))
                ? DB::table('pms_tax_exemptions')->where('id', $exId)->first(['id', 'code', 'name']) : null,
            'exemptions' => $folio && TaxExemptionService::enabled($p) && Gate::allows('permission', 'cashiering.tax_exemption_apply')
                ? TaxExemptionService::options($p, app(TaxExemptionService::class)->forFolio($folio)) : collect(),
            'manualCodes' => TransactionCode::where('property_id', $p)->whereNotIn('type', ['payment', 'deposit'])->where('is_active', true)
                ->where('manual_post_allowed', true)->where('disabled_in_billing', false)
                ->when(self::preArrival($reservation), fn ($q) => $q->where('disabled_in_prearrival', false))->orderByRaw('CAST(code AS UNSIGNED)')->get(['code', 'name']),
        ]);
    }

    private function own(int|string|null $propertyId): void
    {
        abort_unless((int) $propertyId === (int) app(Property::class)->id, 404);
    }

    private static function money($v): string
    {
        return number_format((float) $v, 2, ',', '.');
    }
}
