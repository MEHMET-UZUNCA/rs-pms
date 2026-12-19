<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Cashiering\Services\CommissionService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Ayarlar → Komisyon kodları (Suite8 Commission Codes): kod, ad, para birimi, etkin ve kurallar (esas + yüzde ve / veya gece başı tutar,
 * isteğe bağlı fiyat kodu ve geçerlilik). Profile ya da komisyon satırına bağlı kod silinmez, pasif yapılır.
 */
class CommissionCodeController extends Controller
{
    public function index(Request $request): View
    {
        $p = $this->p();
        $rows = DB::table('pms_commission_codes')->where('property_id', $p)->orderBy('code')->get();
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.commission-codes', [
            'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'rules' => $current ? DB::table('pms_commission_rules as r')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'r.rate_code_id')
                ->where('r.commission_code_id', $current->id)->orderBy('r.valid_from')->orderBy('r.id')->get(['r.*', 'rc.code as rate_code']) : collect(),
            'agents' => $current ? DB::table('pms_profiles')->where('commission_code_id', $current->id)->whereNull('deleted_at')->count() : 0,
            'rateCodes' => DB::table('pms_rate_codes')->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'currencies' => DB::table('pms_currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'base' => app(Property::class)->base_currency,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = $this->p();
        $old = $id ? DB::table('pms_commission_codes')->where('id', $id)->where('property_id', $p)->first() : null;
        $id && abort_unless($old, 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_commission_codes', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'], 'currency_code' => ['required', Rule::exists('pms_currencies', 'code')],
        ], [], ['code' => __('pms.common.code'), 'name' => __('pms.common.name')]);
        $data['is_active'] = $request->boolean('is_active');
        if ($id) {
            DB::table('pms_commission_codes')->where('id', $id)->update($data + ['updated_at' => now()]);
            Audit::record('commission_code', $id, 'updated', array_intersect_key((array) $old, $data), $data, null, $p);
        } else {
            $id = DB::table('pms_commission_codes')->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('commission_code', $id, 'created', null, $data, null, $p);
        }

        return redirect()->route('setup.commission-codes.index', ['id' => $id])->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = $this->p();
        $row = DB::table('pms_commission_codes')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($row, 404);
        if (DB::table('pms_profiles')->where('commission_code_id', $id)->exists() || DB::table('pms_commissions')->where('commission_code_id', $id)->exists()) {
            return back()->with('error', __('pms.comm.code_in_use', ['code' => $row->code]));
        }
        DB::transaction(function () use ($id) {
            DB::table('pms_commission_rules')->where('commission_code_id', $id)->delete();
            DB::table('pms_commission_codes')->where('id', $id)->delete();
        });
        Audit::record('commission_code', $id, 'deleted', (array) $row, null, null, $p);

        return redirect()->route('setup.commission-codes.index')->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    public function addRule(Request $request, int $id): RedirectResponse
    {
        $p = $this->p();
        $code = DB::table('pms_commission_codes')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($code, 404);
        $bd = app(Property::class)->current_business_date->toImmutable();
        foreach (['valid_from', 'valid_to'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);   // Düşük r: çözülemeyen tarih 422, ham değer veritabanına gitmez
        }
        foreach (['percent', 'amount_per_night'] as $f) {
            $raw = str_replace(',', '.', trim((string) $request->input($f)));
            $request->merge([$f => $raw === '' ? null : $raw]);
        }
        $data = $request->validate([
            'basis' => ['required', Rule::in(CommissionService::BASES)],
            'percent' => ['nullable', 'numeric', 'between:0,100', 'required_without:amount_per_night'],
            'amount_per_night' => ['nullable', 'numeric', 'between:0,999999', 'required_without:percent'],
            'rate_code_id' => ['nullable', 'integer', Rule::exists('pms_rate_codes', 'id')->where('property_id', $p)],
            'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date', Rule::when($request->filled('valid_from'), ['after_or_equal:valid_from'])],   // HATA-138
        ], [], ['percent' => __('pms.comm.percent'), 'amount_per_night' => __('pms.comm.per_night'), 'valid_from' => __('pms.ooo.from'), 'valid_to' => __('pms.ooo.to')]);
        // Aynı kod + aynı fiyat kodu (ya da ikisi de genel) için tarihleri çakışan kural reddedilir: hangisinin geçerli olacağı belirsiz kalır
        $overlap = DB::table('pms_commission_rules')->where('commission_code_id', $id)
            ->when($data['rate_code_id'] ?? null, fn ($q, $rate) => $q->where('rate_code_id', $rate), fn ($q) => $q->whereNull('rate_code_id'))
            ->when($data['valid_to'] ?? null, fn ($q, $to) => $q->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $to)))
            ->when($data['valid_from'] ?? null, fn ($q, $from) => $q->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $from)))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['valid_from' => __('pms.comm.err_rule_overlap')]);
        }
        $ruleId = DB::table('pms_commission_rules')->insertGetId($data + ['commission_code_id' => $id]);
        Audit::record('commission_code', $id, 'updated', null, ['rule' => $ruleId] + $data, null, $p);

        return redirect()->route('setup.commission-codes.index', ['id' => $id])->with('status', __('pms.comm.rule_added'));
    }

    public function deleteRule(int $id, int $rule): RedirectResponse
    {
        $p = $this->p();
        abort_unless(DB::table('pms_commission_codes')->where('id', $id)->where('property_id', $p)->exists(), 404);
        $row = DB::table('pms_commission_rules')->where('id', $rule)->where('commission_code_id', $id)->first();
        abort_unless($row, 404);
        DB::table('pms_commission_rules')->where('id', $rule)->delete();
        Audit::record('commission_code', $id, 'updated', ['rule' => $rule] + (array) $row, null, null, $p);

        return redirect()->route('setup.commission-codes.index', ['id' => $id])->with('status', __('pms.comm.rule_deleted'));
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
