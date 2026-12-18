<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\CashMovementService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Cashiering → Close Cashier: kullanıcının açık vardiyası (ödeme kodu × döviz sistem toplamı, sayılan tutar, fark), kapanış ve rapor;
 * son vardiyalar listesi (cashiering.shifts yetkisiyle bütün kasiyerler).
 */
class CashierController extends Controller
{
    public function __construct(private readonly CashierService $cashiers) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $shift = $this->cashiers->openShift($p->id, $request->user());
        $all = Gate::allows('permission', 'cashiering.shifts');
        $recent = DB::table('pms_cashier_shifts as s')->join('pms_cashiers as c', 'c.id', '=', 's.cashier_id')->where('s.property_id', $p->id)
            ->when(! $all, fn ($q) => $q->where('c.user_id', $request->user()->id))
            ->orderByDesc('s.id')->limit(30)->get(['s.*', 'c.number', 'c.name']);
        // Fark döviz döviz (farklı dövizler toplanmaz); vardiya => [döviz => fark]
        $differences = DB::table('pms_cashier_shift_totals')->whereIn('shift_id', $recent->pluck('id'))->groupBy('shift_id', 'currency_code')
            ->orderBy('currency_code')->selectRaw('shift_id, currency_code, SUM(COALESCE(difference, 0)) AS diff')->get()
            ->groupBy('shift_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->currency_code => round((float) $r->diff, 2)])->filter(fn ($v) => abs($v) >= 0.005)->all());

        $cash = app(CashMovementService::class);

        return view('cashiering.cashier', [
            'shift' => $shift, 'blind' => $this->blind($request), 'totals' => $shift ? $this->cashiers->totals($shift) : collect(), 'charges' => $shift ? $this->cashiers->charges($shift) : collect(),
            'movements' => $shift ? $cash->movements($shift) : ['exchanges' => collect(), 'transfers' => collect(), 'deposits' => ['rows' => collect(), 'totals' => []]],
            'incoming' => $shift ? $cash->pendingFor($shift) : collect(),
            'outstanding' => $cash->outstanding($p->id, $shift, Gate::allows('permission', 'cashiering.shifts')),
            'openShifts' => DB::table('pms_cashier_shifts as s')->join('pms_cashiers as c', 'c.id', '=', 's.cashier_id')->where('s.property_id', $p->id)->where('s.status', 'open')
                ->when($shift, fn ($q) => $q->where('s.id', '<>', $shift->id))->orderBy('c.number')->get(['s.id', 'c.number', 'c.name']),
            'currencies' => DB::table('pms_currencies')->where('is_active', true)->orderBy('sort')->orderBy('code')->pluck('code'),
            'base' => $p->base_currency,
            'cashRates' => DB::table('pms_currencies')->where('is_active', true)->where('code', '<>', $p->base_currency)->orderBy('sort')->pluck('code')
                ->mapWithKeys(function ($c) use ($cash, $p) {
                    try {
                        return [$c => $cash->quote($p->id, $c, 1)];
                    } catch (PostingException) {
                        return [];
                    }
                })->all(),
            'recent' => $recent, 'differences' => $differences, 'all' => $all,
            'cashier' => DB::table('pms_cashiers')->where('property_id', $p->id)->where('user_id', $request->user()->id)->first(),
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        $shift = $this->cashiers->openShift(app(Property::class)->id, $request->user());
        abort_unless($shift, 404);
        $data = $request->validate(['counted' => ['nullable', 'array'], 'counted.*' => ['nullable', 'regex:/^-?\d{1,9}([.,]\d{1,2})?$/'], 'notes' => ['nullable', 'string', 'max:500']],
            [], ['counted.*' => __('pms.cashier.counted')]);
        // Kör sayım (Suite8 blind count): sistem tutarı görünmediği için nakit satırları boş bırakılamaz (boş = sistem tutarı kuralı yok)
        if ($this->blind($request)) {
            $missing = $this->cashiers->totals($shift)->filter(fn ($t) => in_array($t->payment_kind, ['cash', 'foreign_cash'], true)
                && blank($data['counted'][$t->transaction_code_id.'|'.$t->currency_code] ?? null));
            if ($missing->isNotEmpty()) {
                return back()->withInput()->withErrors($missing->mapWithKeys(fn ($t) => ['counted.'.$t->transaction_code_id.'|'.$t->currency_code => __('pms.cashier.blind_required', ['code' => $t->code, 'currency' => $t->currency_code])])->all());
            }
        }
        try {
            $this->cashiers->close($shift, $data['counted'] ?? [], $data['notes'] ?? null, $request->user()->id);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('cashier.report', $shift->id)->with('status', __('pms.cashier.closed_ok'));
    }

    public function report(Request $request, int $shift): View
    {
        $row = DB::table('pms_cashier_shifts')->where('id', $shift)->first();
        abort_unless($row && (int) $row->property_id === (int) app(Property::class)->id, 404);
        $cashier = DB::table('pms_cashiers')->where('id', $row->cashier_id)->first();
        abort_unless((int) $cashier->user_id === (int) $request->user()->id || Gate::allows('permission', 'cashiering.shifts'), 403);
        abort_if($row->status === 'open' && $this->blind($request), 403);   // kör sayım: açık vardiyanın sistem tutarları kasiyere gösterilmez

        return view('cashiering.print.shift', [
            'shift' => $row, 'movements' => app(CashMovementService::class)->movements($row), 'cashier' => $cashier, 'totals' => $this->cashiers->totals($row), 'charges' => $this->cashiers->charges($row),
            'closedTotals' => DB::table('pms_cashier_shift_totals')->where('shift_id', $row->id)->get()->keyBy(fn ($t) => $t->transaction_code_id.'|'.$t->currency_code),
        ]);
    }

    /**
     * Kör sayım (Suite8 blind count, Ayarlar → Global ayarlar → Billing): açıkken kasiyer kapanışta sistem tutarlarını görmez, nakdi sayıp
     * girer; farklar kapanıştan sonra raporda görünür. Vardiya yetkilisi (cashiering.shifts) her zaman görür. Varsayılan (Suite8): kapalı.
     */
    private function blind(Request $request): bool
    {
        return (bool) GlobalSettings::value(app(Property::class)->id, 'billing', 'blind_cashier_closing') && ! Gate::allows('permission', 'cashiering.shifts');
    }
}
