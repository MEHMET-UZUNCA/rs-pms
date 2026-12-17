<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Cashiering\Services\RebateService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Ayarlar → İndirim kodları (Suite8 Rebate Codes, Fidelio ZRDF): kod, ad, etkin ve kurallar (gelir kodu ya da kod grubu; yüzde, tutar
 * ya da ücretsiz adet; isteğe bağlı indirim kodu). Rezervasyona ya da kayda bağlı kod silinmez, pasif yapılır.
 */
class RebateCodeController extends Controller
{
    public function index(Request $request): View
    {
        $p = $this->p();
        $rows = DB::table('pms_rebate_codes')->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get();
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.rebate-codes', [
            'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'rules' => $current ? DB::table('pms_rebate_code_rules as r')
                ->leftJoin('pms_transaction_codes as tc', 'tc.id', '=', 'r.transaction_code_id')
                ->leftJoin('pms_transaction_code_groups as g', 'g.id', '=', 'r.transaction_code_group_id')
                ->leftJoin('pms_transaction_codes as dc', 'dc.id', '=', 'r.discount_transaction_code_id')
                ->where('r.rebate_code_id', $current->id)->orderBy('r.id')
                ->get(['r.*', 'tc.code as tc_code', 'tc.name as tc_name', 'g.code as group_code', 'g.name as group_name', 'dc.code as dc_code']) : collect(),
            'reservations' => $current ? DB::table('pms_reservation_rebates')->where('rebate_code_id', $current->id)->count() : 0,
            'codes' => $this->revenueCodes($p),
            'groups' => DB::table('pms_transaction_code_groups')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = $this->p();
        $old = $id ? DB::table('pms_rebate_codes')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->first() : null;
        $id && abort_unless($old, 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_rebate_codes', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'],
        ], [], ['code' => __('pms.common.code'), 'name' => __('pms.common.name')]);
        $data['is_active'] = $request->boolean('is_active');
        if ($id) {
            DB::table('pms_rebate_codes')->where('id', $id)->update($data + ['updated_at' => now()]);
            Audit::record('rebate_code', $id, 'updated', array_intersect_key((array) $old, $data), $data, null, $p);
        } else {
            $id = DB::table('pms_rebate_codes')->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('rebate_code', $id, 'created', null, $data, null, $p);
        }

        return redirect()->route('setup.rebate-codes.index', ['id' => $id])->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = $this->p();
        $row = DB::table('pms_rebate_codes')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->first();
        abort_unless($row, 404);
        if (DB::table('pms_reservation_rebates')->where('rebate_code_id', $id)->exists() || DB::table('pms_postings')->where('rebate_code_id', $id)->exists()) {
            return back()->with('error', __('pms.rbt.code_in_use', ['code' => $row->code]));
        }
        DB::transaction(function () use ($id) {
            DB::table('pms_rebate_code_rules')->where('rebate_code_id', $id)->delete();
            DB::table('pms_rebate_codes')->where('id', $id)->delete();
        });
        Audit::record('rebate_code', $id, 'deleted', (array) $row, null, null, $p);

        return redirect()->route('setup.rebate-codes.index')->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    public function addRule(Request $request, int $id): RedirectResponse
    {
        $p = $this->p();
        abort_unless(DB::table('pms_rebate_codes')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->exists(), 404);
        foreach (['value', 'max_count'] as $f) {
            $raw = str_replace(',', '.', trim((string) $request->input($f)));
            $request->merge([$f => $raw === '' ? null : $raw]);
        }
        $codeRule = fn () => Rule::exists('pms_transaction_codes', 'id')->where('property_id', $p)->where('type', 'revenue')->whereNull('deleted_at');
        $data = $request->validate([
            'transaction_code_id' => ['nullable', 'integer', $codeRule(), 'required_without:transaction_code_group_id', 'prohibits:transaction_code_group_id'],
            'transaction_code_group_id' => ['nullable', 'integer', Rule::exists('pms_transaction_code_groups', 'id')->where('property_id', $p)],
            'type' => ['required', Rule::in(RebateService::TYPES)],
            'value' => ['required_unless:type,free_count', 'nullable', 'numeric', 'gt:0', 'max:999999'],
            'max_count' => ['required_if:type,free_count', 'nullable', 'integer', 'between:1,999'],
            'discount_transaction_code_id' => ['nullable', 'integer', $codeRule()],
        ], [], [
            'transaction_code_id' => __('pms.rbt.charge_code'), 'transaction_code_group_id' => __('pms.rbt.group'), 'value' => __('pms.rbt.value'),
            'max_count' => __('pms.rbt.max_count'), 'discount_transaction_code_id' => __('pms.rbt.discount_code'),
        ]);
        if ($data['type'] === 'percent' && (float) $data['value'] > 100) {
            throw ValidationException::withMessages(['value' => __('pms.rbt.err_percent')]);
        }
        // İndirim kodunun kendisine kural kurulmaz (indirim kaydına indirim); aynı kod içinde aynı kapsamda ikinci kural olmaz
        $charge = $data['transaction_code_id'] ?? null;
        if ($charge && ((int) $charge === (int) ($data['discount_transaction_code_id'] ?? 0)
            || DB::table('pms_transaction_codes')->where('id', $charge)->value('is_discount'))) {
            throw ValidationException::withMessages(['transaction_code_id' => __('pms.rbt.err_self')]);
        }
        $clash = DB::table('pms_rebate_code_rules')->where('rebate_code_id', $id)
            ->when($charge, fn ($q) => $q->where('transaction_code_id', $charge), fn ($q) => $q->whereNull('transaction_code_id')->where('transaction_code_group_id', $data['transaction_code_group_id']))
            ->exists();
        if ($clash) {
            throw ValidationException::withMessages([$charge ? 'transaction_code_id' : 'transaction_code_group_id' => __('pms.rbt.err_overlap')]);
        }
        $data['value'] ??= 0;
        $data['max_count'] = $data['type'] === 'free_count' ? $data['max_count'] : null;
        $ruleId = DB::table('pms_rebate_code_rules')->insertGetId($data + ['rebate_code_id' => $id]);
        Audit::record('rebate_code', $id, 'updated', null, ['rule' => $ruleId] + $data, null, $p);

        return redirect()->route('setup.rebate-codes.index', ['id' => $id])->with('status', __('pms.rbt.rule_added'));
    }

    public function deleteRule(int $id, int $rule): RedirectResponse
    {
        $p = $this->p();
        abort_unless(DB::table('pms_rebate_codes')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->exists(), 404);
        $row = DB::table('pms_rebate_code_rules')->where('id', $rule)->where('rebate_code_id', $id)->first();
        abort_unless($row, 404);
        DB::table('pms_rebate_code_rules')->where('id', $rule)->delete();
        Audit::record('rebate_code', $id, 'updated', ['rule' => $rule] + (array) $row, null, null, $p);

        return redirect()->route('setup.rebate-codes.index', ['id' => $id])->with('status', __('pms.rbt.rule_deleted'));
    }

    private function revenueCodes(int $p)
    {
        return DB::table('pms_transaction_codes')->where('property_id', $p)->where('type', 'revenue')->where('is_active', true)->whereNull('deleted_at')
            ->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']);
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
