<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Ayarlar → İptal ve depozito politikaları (Suite8 Cancellation Policies / Deposit Rules, SORU-19/1). Politika: kod, ad (iptalde açıklama)
 * ve kurallar. Fiyat kodu formunda seçilir; rezervasyon fiyat kodunun politikasını kullanır. Kullanılan politika silinmez.
 */
class PolicyController extends Controller
{
    private const TABLES = [
        'cancellation' => ['pms_cancellation_policies', 'pms_cancellation_policy_rules', 'cancellation_policy_id'],
        'deposit' => ['pms_deposit_policies', 'pms_deposit_policy_rules', 'deposit_policy_id'],
    ];

    public function index(Request $request): View
    {
        $type = $request->query('type') === 'deposit' ? 'deposit' : 'cancellation';
        [$table, $rulesTable] = self::TABLES[$type];
        $p = $this->p();
        $rows = DB::table($table)->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get();
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.policies', [
            'type' => $type, 'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'rules' => $current ? DB::table($rulesTable)->where('policy_id', $current->id)
                ->orderBy($type === 'cancellation' ? 'days_before_arrival' : 'id', $type === 'cancellation' ? 'desc' : 'asc')->get() : collect(),
            'rateCodes' => $current ? DB::table('pms_rate_codes')->where(self::TABLES[$type][2], $current->id)->whereNull('deleted_at')->orderBy('code')->pluck('code') : collect(),
        ]);
    }

    public function save(Request $request, string $type, ?int $id = null): RedirectResponse
    {
        [$table] = self::TABLES[$type];
        $p = $this->p();
        $old = $id ? $this->policy($type, $id) : null;
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique($table, 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'],
        ] + ($type === 'cancellation' ? ['description' => ['nullable', 'string', 'max:1000']] : []),
            [], ['code' => __('pms.common.code'), 'name' => __('pms.common.name'), 'description' => __('pms.common.description')]);
        if ($id) {
            DB::table($table)->where('id', $id)->update($data + ['updated_at' => now()]);
            Audit::record($type.'_policy', $id, 'updated', array_intersect_key((array) $old, $data), $data, null, $p);
        } else {
            $id = DB::table($table)->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record($type.'_policy', $id, 'created', null, $data, null, $p);
        }

        return redirect()->route('setup.policies.index', ['type' => $type, 'id' => $id])->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(string $type, int $id): RedirectResponse
    {
        [$table, $rulesTable, $column] = self::TABLES[$type];
        $row = $this->policy($type, $id);
        $used = DB::table('pms_rate_codes')->where($column, $id)->exists() || DB::table('pms_event_bookings')->where($column, $id)->exists()
            || ($type === 'cancellation' && DB::table('pms_reservations')->where($column, $id)->exists());
        if ($used) {
            return back()->with('error', __('pms.pol.in_use', ['code' => $row->code]));
        }
        DeletedRows::record($type.'_policy', $id, $this->p(), DB::table($rulesTable)->where('policy_id', $id), DB::table($table)->where('id', $id));

        return redirect()->route('setup.policies.index', ['type' => $type])->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    public function addRule(Request $request, string $type, int $id): RedirectResponse
    {
        [, $rulesTable] = self::TABLES[$type];
        $this->policy($type, $id);
        foreach (['penalty_value', 'amount_value'] as $f) {
            if ($request->has($f)) {
                $request->merge([$f => AmountInput::normalize(trim((string) $request->input($f)))]);
            }
        }
        $labels = ['days_before_arrival' => __('pms.pol.days_before'), 'hour' => __('pms.pol.hour'), 'penalty_value' => __('pms.pol.value'),
            'amount_value' => __('pms.pol.value'), 'due_days' => __('pms.pol.due_days')];
        if ($type === 'cancellation') {
            $data = $request->validate([
                'days_before_arrival' => ['required', 'integer', 'between:0,999'],
                'hour' => ['nullable', 'date_format:H:i'],
                'penalty_type' => ['required', Rule::in(CancellationPenaltyService::TYPES)],
                'penalty_value' => ['required', 'numeric', 'gte:0', 'max:9999999'],
            ], [], $labels);
            $data['applies_to_no_show'] = $request->boolean('applies_to_no_show');
            $percent = $data['penalty_type'] === 'percent' ? 'penalty_value' : null;
        } else {
            $data = $request->validate([
                'due_type' => ['required', Rule::in(DepositPolicyService::DUE_TYPES)],
                'due_days' => ['required_if:due_type,days_before_arrival', 'nullable', 'integer', 'between:0,999'],
                'amount_type' => ['required', Rule::in(DepositPolicyService::AMOUNT_TYPES)],
                'amount_value' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            ], [], $labels);
            $data['due_days'] = $data['due_type'] === 'days_before_arrival' ? (int) $data['due_days'] : 0;
            $percent = $data['amount_type'] === 'percent' ? 'amount_value' : null;
        }
        if ($percent && (float) $data[$percent] > 100) {
            throw ValidationException::withMessages([$percent => __('pms.pol.err_percent')]);
        }
        $ruleId = DB::table($rulesTable)->insertGetId($data + ['policy_id' => $id]);
        Audit::record($type.'_policy', $id, 'updated', null, ['rule' => $ruleId] + $data, null, $this->p());

        return redirect()->route('setup.policies.index', ['type' => $type, 'id' => $id])->with('status', __('pms.pol.rule_added'));
    }

    public function deleteRule(string $type, int $id, int $rule): RedirectResponse
    {
        [, $rulesTable] = self::TABLES[$type];
        $this->policy($type, $id);
        $row = DB::table($rulesTable)->where('id', $rule)->where('policy_id', $id)->first();
        abort_unless($row, 404);
        DB::table($rulesTable)->where('id', $rule)->delete();
        Audit::record($type.'_policy', $id, 'updated', ['rule' => $rule] + (array) $row, null, null, $this->p());

        return redirect()->route('setup.policies.index', ['type' => $type, 'id' => $id])->with('status', __('pms.pol.rule_deleted'));
    }

    private function policy(string $type, int $id): object
    {
        $row = DB::table(self::TABLES[$type][0])->where('id', $id)->where('property_id', $this->p())->whereNull('deleted_at')->first();
        abort_unless($row, 404);

        return $row;
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
