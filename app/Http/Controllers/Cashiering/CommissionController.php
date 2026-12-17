<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Services\CommissionService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Kasa → Acenta komisyonları (Suite8 Travel Agent Processing): dönemde çıkış yapmış acentalı rezervasyonların komisyonu hesaplanır,
 * gerekirse elle düzeltilir (not zorunlu), onaylanır, ödendi işaretlenir (referansla) ya da iptal edilir; acenta ekstresi yazdırılır.
 */
class CommissionController extends Controller
{
    public function __construct(private readonly CommissionService $commissions) {}

    public function index(Request $request): View
    {
        [$p, $from, $to] = $this->period($request);
        $agent = (int) $request->query('acenta') ?: null;
        $status = in_array($request->query('durum'), CommissionService::STATUSES, true) ? $request->query('durum') : null;

        return view('cashiering.commissions', [
            'rows' => $this->rows($p, $from, $to, $agent, $status),
            'from' => $from, 'to' => $to, 'agent' => $agent, 'status' => $status,
            'agents' => DB::table('pms_profiles')->where('property_id', $p)->whereIn('type', ['travel_agent', 'agent', 'source'])->whereNull('deleted_at')
                ->whereNull('merged_into_id')->orderBy('display_name')->get(['id', 'display_name']),
        ]);
    }

    public function calculate(Request $request): RedirectResponse
    {
        [$p, $from, $to] = $this->period($request);
        $agent = (int) $request->input('acenta') ?: null;
        $count = $this->commissions->calculatePeriod($p, $from, $to, $agent, $request->user()->id);

        return redirect()->route('commissions.index', $this->query($from, $to, $agent))->with('status', __('pms.comm.calculated', ['count' => $count]));
    }

    public function adjust(Request $request, int $id): RedirectResponse
    {
        $this->own($id);
        $request->merge(['amount' => str_replace(',', '.', (string) $request->input('amount'))]);
        $d = $request->validate(['amount' => ['required', 'numeric', 'between:0,99999999'], 'note' => ['required', 'string', 'max:500']],
            [], ['amount' => __('pms.comm.amount'), 'note' => __('pms.comm.note')]);
        $this->commissions->adjust($id, (float) $d['amount'], $d['note'], $request->user()->id);

        return back()->with('status', __('pms.comm.adjusted'));
    }

    public function action(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'action' => ['required', Rule::in(['approve', 'pay', 'cancel', 'reopen'])], 'ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer'],
            'reference' => ['nullable', 'required_if:action,pay', 'string', 'max:60'],
        ], ['ids.required' => __('pms.comm.err_select')], ['reference' => __('pms.comm.reference')]);
        $count = $this->commissions->transition((int) app(Property::class)->id, array_map('intval', $d['ids']), $d['action'], $request->user()->id, $d['reference'] ?? null);

        return back()->with($count ? 'status' : 'error', $count ? __('pms.comm.done.'.$d['action'], ['count' => $count]) : __('pms.comm.err_none_changed'));
    }

    /** Acenta komisyon ekstresi (yazdırma): dönemdeki iptal olmayan satırlar. */
    public function statement(Request $request, int $agent): View
    {
        [$p, $from, $to] = $this->period($request);
        $profile = DB::table('pms_profiles')->where('id', $agent)->where('property_id', $p)->first();
        abort_unless($profile, 404);

        return view('cashiering.print.commission-statement', [
            'profile' => $profile, 'from' => $from, 'to' => $to,
            'rows' => $this->rows($p, $from, $to, $agent, null)->where('status', '!=', 'cancelled')->values(),
            'back' => route('commissions.index', $this->query($from, $to, $agent)),
        ]);
    }

    private function rows(int $p, string $from, string $to, ?int $agent, ?string $status)
    {
        return DB::table('pms_commissions as c')->join('pms_reservations as r', 'r.id', '=', 'c.reservation_id')
            ->join('pms_profiles as g', 'g.id', '=', 'r.profile_id')->join('pms_profiles as a', 'a.id', '=', 'c.agent_profile_id')
            ->leftJoin('pms_commission_codes as cc', 'cc.id', '=', 'c.commission_code_id')
            ->where('c.property_id', $p)->whereBetween('r.departure_date', [$from, $to])
            ->when($agent, fn ($q) => $q->where('c.agent_profile_id', $agent))->when($status, fn ($q) => $q->where('c.status', $status))
            ->orderBy('a.display_name')->orderBy('r.departure_date')->orderBy('c.id')
            ->get(['c.*', 'r.confirmation_number', 'r.arrival_date', 'r.departure_date', 'r.external_reference', 'g.display_name as guest',
                'a.display_name as agent', 'cc.code as code']);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function period(Request $request): array
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        $from = BusinessDateInput::parse((string) $request->input('bas', ''), $bd) ?? $bd->subMonthNoOverflow()->startOfMonth();
        $to = BusinessDateInput::parse((string) $request->input('bit', ''), $bd) ?? $bd;
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        return [(int) $property->id, $from->toDateString(), $to->toDateString()];
    }

    private function query(string $from, string $to, ?int $agent): array
    {
        return array_filter(['bas' => CarbonImmutable::parse($from)->format('d.m.Y'), 'bit' => CarbonImmutable::parse($to)->format('d.m.Y'), 'acenta' => $agent]);
    }

    private function own(int $id): void
    {
        abort_unless(DB::table('pms_commissions')->where('id', $id)->where('property_id', app(Property::class)->id)->exists(), 404);
    }
}
