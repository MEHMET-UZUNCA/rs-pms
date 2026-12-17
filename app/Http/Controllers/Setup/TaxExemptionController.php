<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Vergi muafiyetleri (SORU-13, Suite8 Tax Exemption): kod, ad, fatura notu ve muaf gelir kodları.
 * Profile / rezervasyona bağlı muafiyet silinmez, pasif yapılır (yeni seçilemez, bağlı olanlarda çalışmaya devam eder).
 */
class TaxExemptionController extends Controller
{
    public function index(Request $request): View
    {
        $p = $this->p();
        $rows = DB::table('pms_tax_exemptions')->where('property_id', $p)->orderBy('code')->get();
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.tax-exemptions', [
            'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'enabled' => TaxExemptionService::enabled($p),
            'counts' => DB::table('pms_tax_exemption_codes')->whereIn('tax_exemption_id', $rows->pluck('id'))->groupBy('tax_exemption_id')
                ->selectRaw('tax_exemption_id, COUNT(*) AS n')->pluck('n', 'tax_exemption_id'),
            'selected' => $current ? DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $current->id)->pluck('transaction_code_id')->map(fn ($id) => (int) $id)->all() : [],
            'codes' => $this->revenueCodes($p, $current?->id),
            'usage' => $current ? [
                'profiles' => DB::table('pms_profiles')->where('tax_exemption_id', $current->id)->count(),
                'reservations' => DB::table('pms_reservations')->where('tax_exemption_id', $current->id)->whereIn('status', ['confirmed', 'tentative', 'in_house', 'waitlist'])->count(),
            ] : null,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = $this->p();
        $old = $id ? DB::table('pms_tax_exemptions')->where('id', $id)->where('property_id', $p)->first() : null;
        $id && abort_unless($old, 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $allowed = $this->revenueCodes($p, $id)->pluck('id')->all();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_tax_exemptions', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'], 'invoice_note' => ['nullable', 'string', 'max:200'],
            'codes' => ['nullable', 'array'], 'codes.*' => ['integer', Rule::in($allowed)],
        ], ['codes.*.in' => __('pms.codes.err_revenue_code')], ['code' => __('pms.common.code'), 'name' => __('pms.common.name'), 'codes' => __('pms.tax_ex.codes')]);
        $codes = array_values(array_unique(array_map('intval', $data['codes'] ?? [])));
        unset($data['codes']);
        $data['is_active'] = $request->boolean('is_active');

        $id = DB::transaction(function () use ($p, $id, $old, $data, $codes) {
            if ($id) {
                DB::table('pms_tax_exemptions')->where('id', $id)->update($data + ['updated_at' => now()]);
            } else {
                $id = DB::table('pms_tax_exemptions')->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            }
            $before = DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $id)->pluck('transaction_code_id')->map(fn ($c) => (int) $c)->sort()->values()->all();
            DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $id)->whereNotIn('transaction_code_id', $codes)->delete();
            DB::table('pms_tax_exemption_codes')->insertOrIgnore(array_map(fn ($c) => ['tax_exemption_id' => $id, 'transaction_code_id' => $c], array_diff($codes, $before)));
            $after = collect($codes)->sort()->values()->all();
            $code = fn (array $ids) => DB::table('pms_transaction_codes')->whereIn('id', $ids)->orderBy('code')->pluck('code')->implode(', ');
            Audit::record('tax_exemption', $id, $old ? 'updated' : 'created',
                $old ? array_intersect_key((array) $old, $data) + ($before !== $after ? ['codes' => $code($before)] : []) : null,
                $data + ($before !== $after ? ['codes' => $code($after)] : []), null, $p);

            return $id;
        });

        return redirect()->route('setup.tax-exemptions.index', ['id' => $id])->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = $this->p();
        $row = DB::table('pms_tax_exemptions')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($row, 404);
        $used = DB::table('pms_profiles')->where('tax_exemption_id', $id)->exists() || DB::table('pms_reservations')->where('tax_exemption_id', $id)->exists()
            || DB::table('pms_folios')->where('tax_exemption_id', $id)->exists() || DB::table('pms_postings')->where('tax_exemption_id', $id)->exists();
        if ($used) {
            return back()->with('error', __('pms.tax_ex.in_use', ['code' => $row->code]));
        }
        DB::transaction(function () use ($id) {
            DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $id)->delete();
            DB::table('pms_tax_exemptions')->where('id', $id)->delete();
        });
        Audit::record('tax_exemption', $id, 'deleted', (array) $row, null, null, $p);

        return redirect()->route('setup.tax-exemptions.index')->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    /** Muafiyete eklenebilen kodlar: etkin gelir kodları (muafiyetteki eski kod pasif olsa da listede kalır). */
    private function revenueCodes(int $p, ?int $exemptionId)
    {
        $kept = $exemptionId ? DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $exemptionId)->pluck('transaction_code_id')->all() : [];

        return DB::table('pms_transaction_codes')->where('property_id', $p)->where('type', 'revenue')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('is_active', true)->whereNull('deleted_at'))->orWhereIn('id', $kept))
            ->orderByRaw('CAST(code AS UNSIGNED)')->orderBy('code')->get(['id', 'code', 'name', 'is_tax_inclusive']);
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
