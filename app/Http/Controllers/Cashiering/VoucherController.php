<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\VoucherService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\TransactionCode;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Kasa → Hediye çekleri (Suite8 Voucher Management): liste (numara / alıcı arama, durum), çek kesme, iptal, çek yazdırma.
 * Çek folyoda türün ödeme koduyla, çek numarası girilerek kullanılır (BillingController::payment).
 */
class VoucherController extends Controller
{
    public const FILTERS = ['active', 'used', 'expired', 'cancelled'];

    public function __construct(private readonly VoucherService $vouchers) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $q = trim((string) $request->query('q', ''));
        $status = in_array($request->query('status'), self::FILTERS, true) ? $request->query('status') : null;
        $bd = $p->current_business_date->toDateString();
        $rows = DB::table('pms_vouchers as v')->join('pms_voucher_types as t', 't.id', '=', 'v.voucher_type_id')
            ->leftJoin('pms_postings as po', 'po.id', '=', 'v.used_posting_id')->leftJoin('pms_folios as f', 'f.id', '=', 'po.folio_id')
            ->where('v.property_id', $p->id)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('v.number', strtoupper($q))->orWhere(fn ($y) => Like::contains($y, 'v.issued_to_name', $q))))
            ->when($status === 'active', fn ($w) => $w->where('v.status', 'active')->where(fn ($x) => $x->whereNull('v.valid_until')->orWhere('v.valid_until', '>=', $bd)))
            ->when($status === 'expired', fn ($w) => $w->where('v.status', 'active')->where('v.valid_until', '<', $bd))
            ->when(in_array($status, ['used', 'cancelled'], true), fn ($w) => $w->where('v.status', $status))
            ->orderByDesc('v.id')->limit(500)
            ->leftJoin('pms_folios as sf', 'sf.id', '=', 'v.sale_folio_id')
            ->get(['v.*', 't.code as type_code', 't.name as type_name', 'f.folio_number', 'sf.folio_number as sale_folio_number']);
        $rows->each(fn ($r) => $r->shown_status = $this->vouchers->status($r));

        return view('cashiering.vouchers', ['rows' => $rows, 'q' => $q, 'status' => $status, 'bd' => $p->current_business_date,
            'types' => DB::table('pms_voucher_types')->where('property_id', $p->id)->where('is_active', true)->orderBy('code')->get(),
            'currencies' => DB::table('pms_currencies')->orderBy('code')->pluck('code'), 'base' => $p->base_currency, 'paymentCodes' => $this->paymentCodes($p->id)]);
    }

    public function store(Request $request, CashierService $cashiers): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'voucher_type_id' => ['required', 'integer', Rule::exists('pms_voucher_types', 'id')->where('property_id', $p->id)->where('is_active', true)],
            'number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-]+$/'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'currency_code' => ['required', Rule::exists('pms_currencies', 'code')], 'issued_to_name' => ['nullable', 'string', 'max:150'],
            'valid_until' => ['nullable', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:500'],
            'is_complimentary' => ['nullable', 'boolean'], 'collect' => ['nullable', 'boolean', 'prohibited_if:is_complimentary,1'],
            'payment_code_id' => ['required_if:collect,1', 'nullable', 'integer', Rule::in($this->paymentCodes($p->id)->pluck('id')->all())],
        ], ['collect.prohibited_if' => __('pms.vch.err_sell_free')], ['voucher_type_id' => __('pms.vch.type'), 'number' => __('pms.vch.number'),
            'amount' => __('pms.billing.amount'), 'payment_code_id' => __('pms.billing.payment_code')]);
        $bd = $p->current_business_date->toImmutable();
        if (filled($data['valid_until'] ?? null)) {
            $until = BusinessDateInput::parse((string) $data['valid_until'], $bd);
            if (! $until || $until->lt($bd)) {
                return back()->withInput()->withErrors(['valid_until' => __('pms.vch.err_valid_until')]);
            }
            $data['valid_until'] = $until->toDateString();
        }
        try {
            $id = DB::transaction(function () use ($p, $data, $request, $cashiers) {
                $id = $this->vouchers->issue($p->id, $data, $request->user()->id);
                if (! empty($data['collect'])) {   // bedeli tahsil et: passer-by folyosu + ödeme
                    $this->vouchers->sell($id, TransactionCode::query()->findOrFail($data['payment_code_id']), $request->user()->id,
                        $cashiers->shiftFor($p->id, $request->user())->id);
                }

                return $id;
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('vouchers.index')->with('status', __('pms.vch.issued', ['number' => DB::table('pms_vouchers')->where('id', $id)->value('number')]))
            ->with('voucher_print', $id);
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $voucher = $this->voucher($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:200']], [], ['reason' => __('pms.vch.reason')])['reason'];
        try {
            $this->vouchers->cancel($voucher, $reason, $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.vch.cancelled', ['number' => $voucher->number]));
    }

    public function print(int $id): View
    {
        $p = app(Property::class);
        $v = $this->voucher($id);

        return view('cashiering.print.voucher', ['v' => $v, 'type' => DB::table('pms_voucher_types')->find($v->voucher_type_id), 'property' => $p,
            'status' => $this->vouchers->status($v), 'back' => route('vouchers.index')]);
    }

    /** Satış tahsilatı için ödeme kodları (çek ve şehir hesabı hariç). */
    private function paymentCodes(int $propertyId)
    {
        return DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('type', 'payment')->where('is_active', true)->where('disabled_in_payments', false)->whereNull('deleted_at')
            ->whereNotIn('payment_kind', ['voucher', 'city_ledger', 'withholding'])->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']);
    }

    private function voucher(int $id): object
    {
        return DB::table('pms_vouchers')->where('property_id', app(Property::class)->id)->where('id', $id)->first() ?? abort(404);
    }
}
