<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use App\Mail\StatementMail;
use App\Rules\NonZeroAmount;
use App\Rules\NotMergedProfile;
use App\Support\AmountInput;
use App\Support\BusinessDateInput;
use App\Support\GlobalSettings;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Cashiering → Cari hesaplar (Fidelio Accounts Receivable): hesap listesi (bakiye, vadesi geçmiş), hesap kartı, hesap detayı
 * (faturalar, tahsilatlar, yaşlandırma), tahsilat, elle borç, tahsilat iptali, ekstre ve hatırlatma mektubu.
 */
class ArController extends Controller
{
    /**
     * Cari tahsilatta kullanılamayan ödeme türleri: şehir hesabı (borcu cariye atar), stopaj (906, tahsilatla birlikte kendiliğinden),
     * hediye çeki (HATA-85: çek numarasıyla folyoda kullanılır; cari tahsilatta numarasız kabul ediliyordu).
     */
    private const EXCLUDED_PAYMENT_KINDS = ['city_ledger', 'withholding', 'voucher', 'deposit_applied'];

    /** Güvence depozitosundan mahsup kodu (ayar, varsayılan 905) cari tahsilatta kullanılmaz: listede yok, sunucu reddeder. */
    private static function depositAppliedCode(int $propertyId): string
    {
        return (string) (ReservationOptions::get($propertyId)['deposit_applied_code'] ?: ReservationOptionsService::DEPOSIT_APPLIED_CODE);
    }

    public function __construct(private readonly ArService $ar) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $q = trim((string) $request->query('q', ''));
        $bd = $p->current_business_date->toImmutable();
        $accounts = DB::table('pms_ar_accounts as a')->leftJoin('pms_ar_account_types as t', 't.id', '=', 'a.ar_account_type_id')
            ->where('a.property_id', $p->id)->whereNull('a.deleted_at')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => Like::contains($x, 'a.name', $q)->orWhere('a.account_number', $q)))
            ->when($request->query('type'), fn ($w, $t) => $w->where('a.ar_account_type_id', $t))
            ->when(! $request->boolean('closed'), fn ($w) => $w->where('a.status', '!=', 'closed'))
            ->orderBy('a.name')->limit(500)->get(['a.*', 't.code as type_code']);
        $accounts->each(function ($a) use ($bd) {
            $aging = $this->ar->aging((int) $a->id, $bd);
            $a->balance = $aging['total'];
            $a->overdue = round($aging['d30'] + $aging['d60'] + $aging['d90'] + $aging['over90'], 2);
        });
        if ($request->boolean('with_balance')) {
            $accounts = $accounts->filter(fn ($a) => abs($a->balance) >= 0.005)->values();
        }

        return view('cashiering.ar.index', ['accounts' => $accounts, 'q' => $q, 'types' => $this->types(), 'filters' => $request->query(),
            'total' => round($accounts->sum('balance'), 2), 'overdue' => round($accounts->sum('overdue'), 2)]);
    }

    public function create(Request $request): View
    {
        $p = app(Property::class);
        $type = DB::table('pms_ar_account_types')->where('property_id', $p->id)->where('code', GlobalSettings::value($p->id, 'ar', 'default_account_type'))->first();

        return $this->form((object) ['id' => null, 'account_number' => '', 'ar_account_type_id' => $type?->id, 'profile_id' => (int) $request->query('profile') ?: null,
            'name' => '', 'status' => 'active', 'credit_limit' => $type?->credit_limit_default, 'payment_terms_days' => $type->payment_terms_days ?? 30, 'withholding_rate' => null, 'withholding_basis' => 'net',
            'currency_code' => $p->base_currency, 'statement_email' => '', 'logo_cari_code' => '', 'contact_name' => '', 'contact_phone' => '', 'notes' => '', 'restricted_reason' => '']);
    }

    public function edit(int $id): View
    {
        return $this->form($this->account($id));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        return $this->save($request, $this->account($id));
    }

    public function show(Request $request, int $id): View
    {
        $p = app(Property::class);
        $a = $this->account($id);
        $bd = $p->current_business_date->toImmutable();
        $days = (int) GlobalSettings::value($p->id, 'ar', 'closed_transactions_days');
        $all = $request->boolean('all');
        $invoices = DB::table('pms_ar_invoices as i')->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->leftJoin('pms_folios as f', 'f.id', '=', 'i.folio_id')
            ->where('i.ar_account_id', $id)
            ->when(! $all, fn ($q) => $q->where(fn ($w) => $w->whereIn('i.status', ['open', 'partially_paid', 'disputed'])->orWhere('i.updated_at', '>=', now()->subDays(max(0, $days)))))
            ->orderBy('i.due_date')->orderBy('i.id')->get(['i.*', 'inv.invoice_number', 'f.folio_number', 'f.name as folio_name']);
        $payments = DB::table('pms_ar_payments as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')->leftJoin('pms_users as u', 'u.id', '=', 'p.posted_by')
            ->where('p.ar_account_id', $id)->when(! $all, fn ($q) => $q->where('p.created_at', '>=', now()->subDays(max(0, $days))))
            ->orderByDesc('p.id')->get(['p.*', 'tc.code', 'tc.name as code_name', 'u.username']);
        $reversed = DB::table('pms_ar_payments')->where('ar_account_id', $id)->whereNotNull('reversal_of_id')->pluck('reversal_of_id')->flip();

        return view('cashiering.ar.show', [
            'a' => $a, 'manualCharge' => (bool) GlobalSettings::value($p->id, 'ar', 'create_new_invoice'), 'receipts' => (bool) GlobalSettings::value($p->id, 'ar', 'print_payment_receipt'), 'invoices' => $invoices, 'payments' => $payments, 'reversed' => $reversed, 'all' => $all, 'days' => $days,
            'aging' => $this->ar->aging($id, $bd), 'bd' => $bd,
            'type' => DB::table('pms_ar_account_types')->where('id', $a->ar_account_type_id)->first(),
            'profile' => DB::table('pms_profiles')->where('id', $a->profile_id)->first(['id', 'display_name', 'type']),
            'paymentCodes' => DB::table('pms_transaction_codes')->where('property_id', $p->id)->where('type', 'payment')->where('is_active', true)
                ->where('disabled_in_ar', false)->where('disabled_in_payments', false)   // FD-16
                ->where(fn ($q) => $q->whereNull('payment_kind')->orWhereNotIn('payment_kind', self::EXCLUDED_PAYMENT_KINDS))
                ->where('code', '<>', self::depositAppliedCode($p->id))->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']),
            'reminders' => DB::table('pms_ar_reminders')->where('ar_account_id', $id)->orderByDesc('id')->limit(5)->get(),
            'withholdings' => DB::table('pms_tax_withholdings as w')->leftJoin('pms_users as u', 'u.id', '=', 'w.received_by')->where('w.ar_account_id', $id)
                ->when(! $all, fn ($q) => $q->where(fn ($x) => $x->where('w.status', 'pending')->orWhere('w.updated_at', '>=', now()->subDays(max(0, $days)))))
                ->orderByDesc('w.id')->get(['w.*', 'u.username as received_username']),
            'suggestedWithholding' => $this->ar->withholdingSuggestion($a),
            // Suite8: dağıtımlar (geri alınabilir), silme neden kodları
            // EKSIK-111: alacak uygulamaları da (tahsilatsız, credit_ar_invoice_id)
            'allocations' => DB::table('pms_ar_allocations as x')->leftJoin('pms_ar_payments as p', 'p.id', '=', 'x.ar_payment_id')->join('pms_ar_invoices as i', 'i.id', '=', 'x.ar_invoice_id')
                ->leftJoin('pms_ar_invoices as c', 'c.id', '=', 'x.credit_ar_invoice_id')
                ->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->where('i.ar_account_id', $id)->whereNull('x.reversed_at')
                ->where(fn ($q) => $q->whereNull('x.ar_payment_id')->orWhere(fn ($w) => $w->whereNull('p.reversal_of_id')->whereNotIn('p.id', $reversed->keys())))
                ->orderByDesc('x.id')->limit($all ? 500 : 50)
                ->get(['x.id', 'x.amount', 'x.allocated_on', 'x.credit_ar_invoice_id', 'p.payment_date', 'p.reference as payment_reference', 'c.document_date as credit_date',
                    'c.reference as credit_reference', 'i.reference as invoice_reference', 'inv.invoice_number', 'i.document_date']),
            'writeOffReasons' => Gate::allows('permission', 'cashiering.ar_write_off') ? DB::table('pms_reason_codes')->where('property_id', $p->id)->where('category', 'ar_write_off')
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']) : collect(),
        ]);
    }

    public function payment(Request $request, int $id, CashierService $cashiers): RedirectResponse
    {
        $p = app(Property::class);
        $a = $this->account($id);
        $data = $request->validate([
            'transaction_code_id' => ['required', 'integer', Rule::exists('pms_transaction_codes', 'id')->where('property_id', $p->id)->where('type', 'payment')
                ->where('is_active', true)->where('disabled_in_ar', false)->where('disabled_in_payments', false)   // FD-16
                ->where(fn ($q) => $q->whereNull('payment_kind')->orWhereNotIn('payment_kind', self::EXCLUDED_PAYMENT_KINDS))
                ->whereNot('code', self::depositAppliedCode($p->id))],   // HATA-85; 905 güvence depozitosu mahsubu cari tahsilat değildir
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'], 'payment_date' => ['nullable', 'string'], 'reference' => ['nullable', 'string', 'max:100'],
            'invoices' => ['nullable', 'array'], 'invoices.*' => ['integer'],
            'withholding_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'certificate_number' => ['nullable', 'string', 'max:60'],
            'certificate_date' => ['nullable', 'string', 'max:20'],
        ], [], ['amount' => __('pms.billing.amount'), 'transaction_code_id' => __('pms.billing.payment_code'), 'withholding_amount' => __('pms.arwh.amount')]);
        $bd = $p->current_business_date->toImmutable();
        $date = BusinessDateInput::parse((string) ($data['payment_date'] ?? ''), $bd) ?? $bd;
        $certDate = filled($data['certificate_date'] ?? null) ? BusinessDateInput::parse((string) $data['certificate_date'], $bd) : null;
        if (filled($data['certificate_date'] ?? null) && ! $certDate) {
            return back()->withInput()->withErrors(['certificate_date' => __('pms.arwh.err_date')]);
        }
        try {
            $shift = $cashiers->shiftFor($p->id, $request->user())->id;
            $paymentId = $this->ar->payment($a, (int) $data['transaction_code_id'], (float) $data['amount'], $date->toDateString(), $data['reference'] ?? null, $request->user()->id,
                array_map('intval', $data['invoices'] ?? []), $shift,
                ['amount' => (float) ($data['withholding_amount'] ?? 0), 'certificate_number' => $data['certificate_number'] ?? null, 'certificate_date' => $certDate?->toDateString()]);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        if (GlobalSettings::value($p->id, 'ar', 'print_payment_receipt')) {   // Suite8 "Print A/R payment receipt": kayıttan sonra sorulur
            session()->flash('ar_payment_receipt', $paymentId);
        }

        return back()->with('status', __('pms.ar.paid', ['amount' => number_format((float) $data['amount'], 2, ',', '.')]));
    }

    /** Stopaj belgesi alındı (numara, tarih). */
    public function withholdingCertificate(Request $request, int $id, int $withholding): RedirectResponse
    {
        $p = app(Property::class);
        $this->account($id);
        $row = DB::table('pms_tax_withholdings')->where('ar_account_id', $id)->where('id', $withholding)->first() ?? abort(404);
        $data = $request->validate(['certificate_number' => ['required', 'string', 'max:60'], 'certificate_date' => ['nullable', 'string', 'max:20']],
            [], ['certificate_number' => __('pms.arwh.certificate')]);
        $bd = $p->current_business_date->toImmutable();
        $date = filled($data['certificate_date'] ?? null) ? BusinessDateInput::parse((string) $data['certificate_date'], $bd) : $bd;
        if (! $date) {
            return back()->withErrors(['certificate_date' => __('pms.arwh.err_date')]);
        }
        try {
            $this->ar->receiveCertificate($row, trim($data['certificate_number']), $date->toDateString(), $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.arwh.received'));
    }

    /** Cari tahsilat makbuzu (Suite8 A/R payment receipt); yeniden basılabilir. */
    public function paymentReceipt(int $id, int $payment): View
    {
        $p = app(Property::class);
        $a = $this->account($id);
        abort_unless(GlobalSettings::value($p->id, 'ar', 'print_payment_receipt'), 404);
        $row = DB::table('pms_ar_payments')->where('ar_account_id', $id)->where('id', $payment)->whereNull('reversal_of_id')->first();
        abort_unless($row, 404);

        return view('cashiering.print.payment', ['p' => $row, 'a' => $a, 'property' => $p, 'back' => route('ar.show', $id),
            'code' => DB::table('pms_transaction_codes')->where('id', $row->transaction_code_id)->first(['code', 'name']),
            'user' => DB::table('pms_users')->where('id', $row->posted_by)->value('username'),
            'reversed' => DB::table('pms_ar_payments')->where('reversal_of_id', $payment)->exists()]);
    }

    /** Suite8 "Create new invoice for postings": kapalıysa cari hesapta elle borç / alacak kaydı yapılmaz. */
    public function charge(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        if (! GlobalSettings::value($p->id, 'ar', 'create_new_invoice')) {
            return back()->with('error', __('pms.ar.err_manual_disabled'));
        }
        $a = $this->account($id);
        $data = $request->validate(['amount' => ['required', 'numeric', new NonZeroAmount, 'min:-999999999', 'max:999999999'], 'document_date' => ['nullable', 'string'],
            'reference' => ['required', 'string', 'max:100']], [], ['amount' => __('pms.billing.amount'), 'reference' => __('pms.ar.reference')]);
        $date = BusinessDateInput::parse((string) ($data['document_date'] ?? ''), $p->current_business_date->toImmutable()) ?? $p->current_business_date->toImmutable();
        $this->ar->manualCharge($a, (float) $data['amount'], $date->toDateString(), $data['reference'], $request->user()->id);

        return back()->with('status', __('pms.ar.charged'));
    }

    public function reversePayment(Request $request, int $id, int $payment, CashierService $cashiers): RedirectResponse
    {
        $this->account($id);
        $row = DB::table('pms_ar_payments')->where('ar_account_id', $id)->where('id', $payment)->first() ?? abort(404);
        try {
            // HATA-84: vardiyasız satırın (stopaj 906) tersi de vardiyasız; kasa vardiyası açtırılmaz
            $this->ar->reversePayment($row, $request->user()->id, $row->cashier_shift_id ? $cashiers->shiftFor((int) $row->property_id, $request->user())->id : null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.ar.reversed'));
    }

    /** Dağıtılmamış tahsilatı işaretli faturalara (yoksa en eski açık faturadan) dağıtır. */
    public function allocate(Request $request, int $id, int $payment): RedirectResponse
    {
        $this->account($id);
        $row = DB::table('pms_ar_payments')->where('ar_account_id', $id)->where('id', $payment)->whereNull('reversal_of_id')->first() ?? abort(404);
        if (DB::table('pms_ar_payments')->where('reversal_of_id', $row->id)->exists() || (float) $row->unallocated_amount < 0.005) {
            return back()->with('error', __('pms.ar.err_nothing_to_allocate'));
        }
        $ids = array_map('intval', (array) $request->input('invoices', []));
        DB::transaction(fn () => $this->ar->allocate((int) $row->id, $ids, $request->user()->id));

        return back()->with('status', __('pms.ar.allocated'));
    }

    /** EKSIK-111: açık alacak satırı işaretli faturalara (yoksa en eski açık faturadan) uygulanır. */
    public function applyCredit(Request $request, int $id, int $credit): RedirectResponse
    {
        $this->account($id);
        DB::table('pms_ar_invoices')->where('ar_account_id', $id)->where('id', $credit)->exists() || abort(404);
        try {
            $applied = $this->ar->applyCredit($credit, array_map('intval', (array) $request->input('invoices', [])), $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.ar.credit_applied', ['amount' => number_format($applied, 2, ',', '.')]));
    }

    /** Suite8 un-allocation: dağıtım geri alınır, fatura yeniden açılır. */
    public function unallocate(Request $request, int $id, int $allocation): RedirectResponse
    {
        $this->account($id);
        DB::table('pms_ar_allocations as a')->join('pms_ar_invoices as i', 'i.id', '=', 'a.ar_invoice_id')->where('i.ar_account_id', $id)->where('a.id', $allocation)->exists() || abort(404);
        try {
            $this->ar->unallocate($allocation, $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.ar.unallocated_ok'));
    }

    /** Suite8 Write-off (yetki cashiering.ar_write_off): işaretli faturanın açık tutarı (ya da tek faturada girilen tutar) neden koduyla silinir. */
    public function writeOff(Request $request, int $id): RedirectResponse
    {
        $this->account($id);
        $request->merge(['write_off_amount' => ($v = trim((string) $request->input('write_off_amount'))) === '' ? null : AmountInput::normalize($v)]);
        $data = $request->validate(['invoices' => ['required', 'array', 'min:1'], 'invoices.*' => ['integer'], 'write_off_amount' => ['nullable', 'numeric', 'gt:0'],
            'reason_code_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:200']], [],
            ['invoices' => __('pms.ar.invoices'), 'write_off_amount' => __('pms.billing.amount'), 'reason_code_id' => __('pms.ar.write_off_reason')]);
        if (count($data['invoices']) > 1 && isset($data['write_off_amount'])) {
            return back()->with('error', __('pms.ar.err_write_off_one'));
        }
        try {
            DB::transaction(function () use ($data, $id, $request) {
                foreach ($data['invoices'] as $invoiceId) {
                    $inv = DB::table('pms_ar_invoices')->where('ar_account_id', $id)->where('id', $invoiceId)->first() ?? abort(404);
                    $this->ar->writeOff($inv, isset($data['write_off_amount']) ? (float) $data['write_off_amount'] : null, (int) $data['reason_code_id'], $data['note'] ?? null, $request->user()->id);
                }
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.ar.written_off'));
    }

    /** Hesaplar arası aktarım: işaretli faturaların açık tutarı hedef hesaba (hesap no ile). */
    public function transfer(Request $request, int $id): RedirectResponse
    {
        $this->account($id);
        $data = $request->validate(['invoices' => ['required', 'array', 'min:1'], 'invoices.*' => ['integer'], 'target_account' => ['required', 'string', 'max:30']], [],
            ['invoices' => __('pms.ar.invoices'), 'target_account' => __('pms.ar.transfer_target')]);
        $target = DB::table('pms_ar_accounts')->where('property_id', app(Property::class)->id)->where('account_number', trim($data['target_account']))->whereNull('deleted_at')->first();
        if (! $target) {
            return back()->with('error', __('pms.ar.err_transfer_target', ['number' => $data['target_account']]));
        }
        try {
            DB::transaction(function () use ($data, $id, $target, $request) {
                foreach ($data['invoices'] as $invoiceId) {
                    $inv = DB::table('pms_ar_invoices')->where('ar_account_id', $id)->where('id', $invoiceId)->first() ?? abort(404);
                    $this->ar->transferInvoice($inv, $target, $request->user()->id);
                }
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.ar.transferred', ['number' => $target->account_number]));
    }

    /** Ekstre (yazdır): dönem başı bakiye, hareketler, dönem sonu bakiye; kaydedilir. */
    public function statement(Request $request, int $id): View
    {
        $p = app(Property::class);
        $a = $this->account($id);
        $bd = $p->current_business_date->toImmutable();
        $from = BusinessDateInput::parse((string) $request->query('from', ''), $bd) ?? $bd->startOfMonth();
        $to = BusinessDateInput::parse((string) $request->query('to', ''), $bd) ?? $bd;
        $st = $this->ar->statement($id, $from, $to);   // yaşlandırma dönem sonuna göre (eşlenmemiş tahsilat dahil; toplam = kapanış)
        if (! GlobalSettings::value($p->id, 'ar', 'print_zero_balance')) {
            $st['lines'] = $st['lines']->filter(fn ($l) => abs($l->debit - $l->credit) >= 0.005)->values();
        }
        DB::table('pms_ar_statements')->insert(['ar_account_id' => $id, 'statement_date' => $bd->toDateString(), 'period_from' => $from->toDateString(),
            'period_to' => $to->toDateString(), 'opening_balance' => $st['opening'], 'closing_balance' => $st['closing'], 'created_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now()]);

        return view('cashiering.ar.statement', ['a' => $a, 'from' => $from, 'to' => $to, 'st' => $st, 'aging' => $this->ar->aging($id, $to), 'bd' => $bd]);
    }

    /** Ekstreyi hesabın ekstre e-postasına gönderir (yazdırma sayfası ekli). */
    public function mailStatement(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $a = $this->account($id);
        if (MigrationSettings::for($p->id)->silenced('email')) {
            return back()->with('error', __('pms.migration.email_silenced'));
        }
        if (! filter_var((string) $a->statement_email, FILTER_VALIDATE_EMAIL)) {
            return back()->with('error', __('pms.ar.err_no_email'));
        }
        $bd = $p->current_business_date->toImmutable();
        $from = BusinessDateInput::parse((string) $request->input('from', ''), $bd) ?? $bd->startOfMonth();
        $to = BusinessDateInput::parse((string) $request->input('to', ''), $bd) ?? $bd;
        $st = $this->ar->statement($id, $from, $to);
        if (! GlobalSettings::value($p->id, 'ar', 'print_zero_balance')) {   // yazdırılan ekstreyle aynı satırlar
            $st['lines'] = $st['lines']->filter(fn ($l) => abs($l->debit - $l->credit) >= 0.005)->values();
        }
        // HATA-69: ek kendi başına açılan belge (araç çubuğu, betik, iç adres yok); metin müşteriye yazılmış
        $html = view('cashiering.ar.statement', ['a' => $a, 'from' => $from, 'to' => $to, 'st' => $st, 'aging' => $this->ar->aging($id, $to), 'bd' => $bd,
            'standalone' => true])->render();
        $contact = collect([$p->email, $p->phone])->filter()->implode(' · ');
        try {
            Mail::to($a->statement_email)->send(new StatementMail(__('pms.ar.statement').' '.$a->account_number.' — '.$p->name,
                __('pms.ar.statement_mail_body', ['name' => $a->contact_name ?: $a->name, 'from' => $from->format('d.m.Y'), 'to' => $to->format('d.m.Y'),
                    'balance' => number_format($st['closing'], 2, ',', '.').' '.$a->currency_code]),
                __('pms.ar.statement_mail_signature', ['hotel' => $p->legal_name ?: $p->name, 'contact' => $contact]),
                'statement-'.$a->account_number.'-'.$to->format('Ymd').'.html', $html));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('pms.ar.err_mail', ['error' => Str::limit($e->getMessage(), 120)]));
        }
        DB::table('pms_ar_statements')->insert(['ar_account_id' => $id, 'statement_date' => $bd->toDateString(), 'period_from' => $from->toDateString(),
            'period_to' => $to->toDateString(), 'opening_balance' => $st['opening'], 'closing_balance' => $st['closing'], 'sent_at' => now(),
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('status', __('pms.ar.statement_sent', ['email' => $a->statement_email]));
    }

    /** Hatırlatma mektubu (yazdır): vadesi geçmiş faturalar; seviye bir artar (en çok 3). */
    public function reminder(Request $request, int $id): View
    {
        $p = app(Property::class);
        $a = $this->account($id);
        $bd = $p->current_business_date->toImmutable();
        $level = min(3, (int) DB::table('pms_ar_reminders')->where('ar_account_id', $id)->max('level') + 1);
        DB::table('pms_ar_reminders')->insert(['ar_account_id' => $id, 'level' => $level, 'sent_at' => now(), 'created_by' => $request->user()->id]);

        return view('cashiering.ar.reminder', ['a' => $a, 'level' => $level, 'bd' => $bd,
            'overdue' => DB::table('pms_ar_invoices as i')->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->leftJoin('pms_folios as f', 'f.id', '=', 'i.folio_id')
                ->where('i.ar_account_id', $id)->whereIn('i.status', ['open', 'partially_paid'])->where('i.due_date', '<', $bd->toDateString())->where('i.open_amount', '>', 0)
                ->orderBy('i.due_date')->get(['i.*', 'inv.invoice_number', 'f.folio_number']),
            // EKSIK-111: açık alacaklar ve dağıtılmamış tahsilatlar mektupta gösterilir, net ödenecek tutardan düşülür
            'credits' => DB::table('pms_ar_invoices as i')->leftJoin('pms_invoices as inv', 'inv.id', '=', 'i.invoice_id')->where('i.ar_account_id', $id)
                ->where('i.open_amount', '<', 0)->orderBy('i.document_date')->get(['i.document_date as date', 'i.reference', 'inv.invoice_number', 'i.open_amount as amount'])
                ->concat(DB::table('pms_ar_payments')->where('ar_account_id', $id)->whereNull('reversal_of_id')->where('unallocated_amount', '>', 0)->orderBy('payment_date')
                    ->get(['payment_date as date', 'reference', DB::raw('NULL as invoice_number'), DB::raw('-unallocated_amount as amount')]))]);
    }

    private function save(Request $request, ?object $account): RedirectResponse
    {
        $p = app(Property::class);
        $ar = GlobalSettings::get($p->id, 'ar');
        $request->merge(['credit_limit' => $request->input('credit_limit') ?: null,   // tutar biçimi: NormalizeAmountInput
            'withholding_rate' => filled($request->input('withholding_rate')) ? AmountInput::normalize($request->input('withholding_rate')) : null,
            'withholding_basis' => $request->input('withholding_basis') ?: ($account->withholding_basis ?? 'net')]);
        $data = $request->validate([
            'account_number' => [$ar['account_number_mandatory'] && ! $ar['account_auto_creation'] ? 'required' : 'nullable', 'string', 'max:30',
                Rule::unique('pms_ar_accounts', 'account_number')->where('property_id', $p->id)->ignore($account?->id)],
            'ar_account_type_id' => ['nullable', 'integer', Rule::exists('pms_ar_account_types', 'id')->where('property_id', $p->id)],
            'profile_id' => ['required', 'integer', Rule::exists('pms_profiles', 'id')->where('property_id', $p->id), new NotMergedProfile],
            'name' => ['required', 'string', 'max:200'], 'status' => ['required', Rule::in(['active', 'on_hold', 'closed'])],
            'restricted_reason' => ['nullable', 'string', 'max:500'], 'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_terms_days' => ['required', 'integer', 'between:0,365'], 'currency_code' => ['required', Rule::exists('pms_currencies', 'code')],
            'statement_email' => ['nullable', 'email', 'max:190'], 'logo_cari_code' => ['nullable', 'string', 'max:30'],
            'withholding_rate' => ['nullable', 'numeric', 'min:0', 'max:100'], 'withholding_basis' => ['required', Rule::in(ArService::WITHHOLDING_BASES)],
            'contact_name' => ['nullable', 'string', 'max:150'], 'contact_phone' => ['nullable', 'string', 'max:40'], 'notes' => ['nullable', 'string', 'max:2000'],
        ], [], ['account_number' => __('pms.ar.number'), 'ar_account_type_id' => __('pms.ar.type'), 'profile_id' => __('pms.ar.profile'), 'name' => __('pms.common.name'),
            'status' => __('pms.res.status'), 'restricted_reason' => __('pms.ar.restricted_reason'), 'credit_limit' => __('pms.ar.credit_limit'),
            'payment_terms_days' => __('pms.ar.terms'), 'currency_code' => __('pms.fa.currency'), 'statement_email' => __('pms.ar.statement_email'),
            'logo_cari_code' => __('pms.ar.logo_code'), 'withholding_rate' => __('pms.arwh.rate'), 'withholding_basis' => __('pms.arwh.basis'),
            'contact_name' => __('pms.ar.contact'), 'contact_phone' => __('pms.ar.phone'), 'notes' => __('pms.ar.notes')]);   // düşük j: ekrandaki alan adları
        try {
            $id = $this->ar->saveAccount($p->id, $data, $account, $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('ar.show', $id)->with('status', __('pms.common.saved', ['name' => $data['name']]));
    }

    private function form(object $a): View
    {
        $p = app(Property::class);

        return view('cashiering.ar.form', ['a' => $a, 'types' => $this->types(),
            'profiles' => DB::table('pms_profiles')->where('property_id', $p->id)->whereIn('type', ['company', 'travel_agent', 'source', 'individual'])
                ->where('status', '!=', 'inactive')->whereNull('merged_into_id')->when($a->profile_id, fn ($q) => $q->orWhere('id', $a->profile_id))
                ->orderByRaw("CASE type WHEN 'individual' THEN 1 ELSE 0 END")->orderBy('display_name')->limit(2000)->get(['id', 'display_name', 'type']),
            // FD-5: yalnız otel para birimi; eskiden dövizli açılmış hesapta kendi para birimi de görünür
            'currencies' => collect([$p->base_currency, $a->currency_code ?? null])->filter()->unique()->values()]);
    }

    private function types()
    {
        return DB::table('pms_ar_account_types')->where('property_id', app(Property::class)->id)->orderBy('code')->get(['id', 'code', 'name', 'payment_terms_days', 'credit_limit_default']);
    }

    private function account(int $id): object
    {
        return DB::table('pms_ar_accounts')->where('property_id', app(Property::class)->id)->where('id', $id)->whereNull('deleted_at')->first() ?? abort(404);
    }
}
