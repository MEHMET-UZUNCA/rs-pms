<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Support\PhoneDetails;
use App\Domain\Cashiering\Support\PostingSource;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Folyo yazdırma (bilgi amaçlı döküm) ve fatura kesme / yazdırma. */
class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $invoices) {}

    public function folio(Request $request, Folio $folio): View|RedirectResponse
    {
        $this->own($folio->property_id);
        // Suite8 folio currency: ?currency=EUR → tutarların yanında günün kuruyla döviz karşılığı ve kur yazılır
        try {
            $print = InvoiceService::printRate((int) $folio->property_id, $request->string('currency')->toString() ?: null);
        } catch (PostingException $e) {
            return redirect($this->back($folio))->with('error', $e->getMessage());
        }
        $postings = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.folio_id', $folio->id)->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')->orderBy('p.id')
            ->get(['p.id', 'p.business_date', 't.code', 'p.description', 'p.quantity', 'p.amount', 'p.foreign_currency', 'p.foreign_amount']);
        $taxRows = DB::table('pms_posting_taxes as pt')->whereIn('pt.posting_id', $postings->where('amount', '>', 0)->pluck('id'))
            ->groupBy('pt.rate')->orderBy('pt.rate')->selectRaw('pt.rate, SUM(pt.base_amount) AS base, SUM(pt.tax_amount) AS tax')->get();
        $reservation = $folio->reservation_id ? Reservation::with(['room', 'roomType', 'profile'])->find($folio->reservation_id) : null;

        return view('cashiering.print.folio', [
            'folio' => $folio, 'reservation' => $reservation, 'postings' => $postings, 'phone' => PhoneDetails::apply($postings, (int) $folio->property_id, $request), 'sources' => PostingSource::labels($postings->pluck('id')), 'billTo' => $this->invoices->defaultBillTo($folio),
            'charges' => $postings->where('amount', '>', 0)->sum('amount'), 'payments' => -$postings->where('amount', '<', 0)->sum('amount'),
            'taxes' => $taxRows->map(fn ($t) => ['rate' => (float) $t->rate, 'base' => round((float) $t->base, 2), 'tax' => round((float) $t->tax, 2)])->all(),
            'currency' => app(Property::class)->base_currency, 'back' => $this->back($folio),
            'printCurrency' => $print[0] ?? null, 'printRate' => $print[1] ?? null,
            'rateDate' => app(Property::class)->current_business_date->toDateString(),
        ]);
    }

    public function issue(Request $request, Folio $folio): RedirectResponse
    {
        $this->own($folio->property_id);
        $data = $request->validate([
            'bill_to_name' => ['required', 'string', 'max:250'], 'bill_to_tax_office' => ['nullable', 'string', 'max:100'],
            'bill_to_tax_number' => ['nullable', 'string', 'max:30'], 'bill_to_address' => ['nullable', 'string', 'max:500'],
            'print_currency' => ['nullable', 'string', 'size:3', 'exists:pms_currencies,code'],
        ], [], ['bill_to_name' => __('pms.invoice.bill_to'), 'print_currency' => __('pms.invoice.print_currency')]);
        try {
            $id = $this->invoices->issue($folio, ['name' => $data['bill_to_name'], 'tax_office' => $data['bill_to_tax_office'] ?? null,
                'tax_number' => $data['bill_to_tax_number'] ?? null, 'address' => $data['bill_to_address'] ?? null,
                'profile_id' => $this->invoices->defaultBillTo($folio)['profile_id']], $request->user()->id, $request->boolean('force'), $data['print_currency'] ?? null);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('invoices.show', $id);
    }

    /** Credit Bill: faturayı iade faturasıyla iptal eder; kayıtlar yeniden düzeltilebilir / faturalanabilir. */
    public function credit(Request $request, int $invoice): RedirectResponse
    {
        $row = DB::table('pms_invoices')->where('id', $invoice)->first();
        abort_unless($row, 404);
        $this->own($row->property_id);
        // Suite8: Credit Bill neden ister (SORU-9)
        $data = $request->validate(['reason_code_id' => ['required', 'integer', Rule::exists('pms_reason_codes', 'id')
            ->where('property_id', $row->property_id)->where('category', 'credit_bill')->where('is_active', true)]], [], ['reason_code_id' => __('pms.invoice.credit_reason')]);
        try {
            $id = $this->invoices->credit($row->id, $request->user()->id, (int) $data['reason_code_id']);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('invoices.show', $id)->with('status', __('pms.invoice.credited', ['no' => $row->invoice_number]));
    }

    public function show(Request $request, int $invoice): View
    {
        $row = DB::table('pms_invoices')->where('id', $invoice)->first();
        abort_unless($row, 404);
        $this->own($row->property_id);
        $folio = Folio::query()->findOrFail($row->folio_id);

        $lines = DB::table('pms_invoice_lines as l')->leftJoin('pms_postings as p', 'p.id', '=', 'l.posting_id')->where('l.invoice_id', $row->id)->orderBy('l.id')
            ->get(['l.*', 'p.amount as posting_amount', 'p.foreign_currency', 'p.foreign_amount']);   // HATA-121: satırın kendi döviz tutarı

        return view('cashiering.print.invoice', [
            'invoice' => $row, 'folio' => $folio, 'lines' => $lines, 'phone' => PhoneDetails::apply($lines, (int) $row->property_id, $request), 'sources' => PostingSource::labels($lines->pluck('posting_id')),   // HATA-160
            'taxes' => $this->invoices->taxSummary($row->id),
            'reservation' => $row->reservation_id ? Reservation::with(['room', 'profile'])->find($row->reservation_id) : null,
            'issuer' => DB::table('pms_users')->where('id', $row->issued_by)->value('username'), 'back' => $this->back($folio),
            'original' => $row->credit_note_for_id ? DB::table('pms_invoices')->where('id', $row->credit_note_for_id)->first(['id', 'invoice_number', 'business_date']) : null,
            'creditNote' => DB::table('pms_invoices')->where('credit_note_for_id', $row->id)->first(['id', 'invoice_number']),
            'creditReasons' => DB::table('pms_reason_codes')->where('property_id', $row->property_id)->where('category', 'credit_bill')->where('is_active', true)
                ->orderBy('code')->get(['id', 'code', 'name']),
            // Neden asıl faturada tutulur; iade faturasında da (aslından) gösterilir
            'cancelReason' => ($reasonId = $row->cancel_reason_code_id ?? ($row->credit_note_for_id ? DB::table('pms_invoices')->where('id', $row->credit_note_for_id)->value('cancel_reason_code_id') : null))
                ? DB::table('pms_reason_codes')->where('id', $reasonId)->value('name') : null,
            // SORU-13 / HATA-81: muafiyet notu faturaya kesildiği an yazılır (iade faturası aslınınkini taşır); sonradan değişmez
            'exemptions' => collect(json_decode((string) $row->tax_exemptions, true) ?: [])->map(fn ($e) => (object) $e),
            'exemptionNumber' => $row->tax_exemption_number,
        ]);
    }

    /** Yazdırma sayacı: yalnız tarayıcıda gerçekten yazdırılınca artar (sayfayı açmak saymaz — HATA-34). */
    public function printed(int $invoice): JsonResponse
    {
        $row = DB::table('pms_invoices')->where('id', $invoice)->first(['id', 'property_id']);
        abort_unless($row, 404);
        $this->own($row->property_id);
        DB::table('pms_invoices')->where('id', $row->id)->increment('print_count');

        return response()->json(['print_count' => (int) DB::table('pms_invoices')->where('id', $row->id)->value('print_count')]);
    }

    private function back(Folio $folio): string
    {
        return $folio->reservation_id ? route('billing.reservation', [$folio->reservation_id, 'window' => $folio->window]) : route('billing.account', $folio);
    }

    private function own(int|string|null $propertyId): void
    {
        abort_unless((int) $propertyId === (int) app(Property::class)->id, 404);
    }
}
