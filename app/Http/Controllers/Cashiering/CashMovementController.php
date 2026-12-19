<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\CashMovementService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Rules\NotMergedProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Kasa ekranındaki para hareketleri: döviz bozdurma (yetki cashiering.exchange) ve kasa devri / para çekme (cashiering.cash_transfer).
 * Kayıt kullanıcının açık vardiyasına gider (yoksa açılır). docs/19-kasa-hareketleri.md.
 */
class CashMovementController extends Controller
{
    public function __construct(private readonly CashierService $cashiers, private readonly CashMovementService $cash) {}

    public function exchange(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3', Rule::exists('pms_currencies', 'code'), Rule::notIn([$p->base_currency])],
            'foreign_amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'profile_id' => ['nullable', Rule::exists('pms_profiles', 'id')->where('property_id', $p->id), new NotMergedProfile],
            'direction' => ['nullable', Rule::in(['buy'])],   // HATA-76: otel döviz satmaz (SORU-3); satış isteği reddedilir
        ], [], ['foreign_amount' => __('pms.cash.foreign_amount'), 'currency' => __('pms.cashier.currency')]);
        try {
            $id = $this->cash->exchange($this->cashiers->shiftFor($p->id, $request->user()), $data['currency'], (float) $data['foreign_amount'],
                ['profile_id' => $data['profile_id'] ?? null], $request->user()->id);
        } catch (PostingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        $x = DB::table('pms_currency_exchanges')->find($id);

        return redirect()->route('cashier.index')->with('status', __('pms.cash.exchanged', ['no' => $x->document_no,
            'foreign' => number_format((float) $x->foreign_amount, 2, ',', '.').' '.$x->currency_code,
            'local' => number_format((float) $x->local_amount, 2, ',', '.').' '.$p->base_currency]))->with('receipt', $id);
    }

    public function receipt(Request $request, int $exchange): View
    {
        $p = app(Property::class);
        $x = DB::table('pms_currency_exchanges as x')->leftJoin('pms_profiles as pr', 'pr.id', '=', 'x.profile_id')->where('x.id', $exchange)
            ->where('x.property_id', $p->id)->first(['x.*', 'pr.display_name']);
        abort_unless($x, 404);

        return view('cashiering.print.exchange', ['x' => $x, 'property' => $p,
            'user' => \App\Models\User::query()->whereKey($x->posted_by)->value('username')]);
    }

    /** Güvence depozitosu alma / iade makbuzu (SORU-11b; döviz bozdurma makbuzuyla aynı biçim). */
    public function depositReceipt(Request $request, int $movement): View
    {
        $p = app(Property::class);
        $x = DB::table('pms_security_deposit_movements as m')->join('pms_reservations as r', 'r.id', '=', 'm.reservation_id')
            ->leftJoin('pms_profiles as pr', 'pr.id', '=', 'r.profile_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->leftJoin('pms_transaction_codes as t', 't.id', '=', 'm.transaction_code_id')
            ->where('m.id', $movement)->where('m.property_id', $p->id)->whereIn('m.kind', ['security_deposit_in', 'security_deposit_out'])
            ->first(['m.*', 'pr.display_name', 'r.confirmation_number', 'rm.number as room', 't.name as method']);
        abort_unless($x, 404);

        return view('cashiering.print.deposit', ['x' => $x, 'property' => $p,
            'user' => \App\Models\User::query()->whereKey($x->posted_by)->value('username')]);
    }

    public function transfer(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'kind' => ['required', Rule::in(CashMovementService::KINDS)],
            'currency' => ['required', 'string', 'size:3', Rule::exists('pms_currencies', 'code')],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'to_shift_id' => ['nullable', 'required_if:kind,transfer', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['amount' => __('pms.cash.amount'), 'to_shift_id' => __('pms.cash.to_cashier')]);
        try {
            $this->cash->transfer($this->cashiers->shiftFor($p->id, $request->user()), $data['kind'], $data['currency'], (float) $data['amount'],
                isset($data['to_shift_id']) ? (int) $data['to_shift_id'] : null, $data['note'] ?? null, $request->user()->id);
        } catch (PostingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('cashier.index')->with('status', __('pms.cash.transferred.'.$data['kind']));
    }

    public function receive(Request $request, int $transfer): RedirectResponse
    {
        return $this->act(fn ($shift) => $this->cash->receive($transfer, $shift, $request->user()->id), $request, __('pms.cash.received'));
    }

    public function cancel(Request $request, int $transfer): RedirectResponse
    {
        $shift = $this->cashiers->openShift(app(Property::class)->id, $request->user());
        try {
            $this->cash->cancel($transfer, $shift, \Illuminate\Support\Facades\Gate::allows('permission', 'cashiering.shifts'));
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('cashier.index')->with('status', __('pms.cash.cancelled'));
    }

    private function act(\Closure $do, Request $request, string $ok): RedirectResponse
    {
        $shift = $this->cashiers->openShift(app(Property::class)->id, $request->user());
        try {
            abort_unless($shift, 404);
            $do($shift);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('cashier.index')->with('status', $ok);
    }
}
