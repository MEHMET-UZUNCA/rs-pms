<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Cashiering\Services\VoucherService;
use App\Domain\Core\Models\Property;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Hediye çeki türleri (Suite8 Voucher Types): kod, ad, numara öneki, ödeme kodu (ödeme türü "voucher"), varsayılan tutar,
 * geçerlilik günü. Çeki olan tür silinmez, pasif yapılır.
 */
class VoucherTypeController extends Controller
{
    public function index(Request $request): View
    {
        $p = $this->p();
        $rows = DB::table('pms_voucher_types as t')->leftJoin('pms_transaction_codes as c', 'c.id', '=', 't.transaction_code_id')
            ->where('t.property_id', $p)->orderBy('t.code')->get(['t.*', 'c.code as payment_code']);
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.voucher-types', [
            'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'codes' => $this->paymentCodes($p, $current?->transaction_code_id), 'saleCodes' => $this->saleCodes($p),
            'counts' => DB::table('pms_vouchers')->whereIn('voucher_type_id', $rows->pluck('id'))->groupBy('voucher_type_id')
                ->selectRaw('voucher_type_id, COUNT(*) AS n')->pluck('n', 'voucher_type_id'),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = $this->p();
        $old = $id ? DB::table('pms_voucher_types')->where('id', $id)->where('property_id', $p)->first() : null;
        $id && abort_unless($old, 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code'))), 'barcode_prefix' => mb_strtoupper(trim((string) $request->input('barcode_prefix'))) ?: null,
            'default_amount' => $request->input('default_amount') ?: null]);   // tutar biçimi: NormalizeAmountInput
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_voucher_types', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'], 'barcode_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9\-]+$/'],
            'transaction_code_id' => ['required', 'integer', Rule::in($this->paymentCodes($p, $old?->transaction_code_id)->pluck('id')->all())],
            'default_amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999'], 'valid_days' => ['nullable', 'integer', 'between:1,3650'],
            'sale_transaction_code_id' => ['nullable', 'integer', Rule::in($this->saleCodes($p)->pluck('id')->all())],
            'next_number' => ['nullable', 'integer', 'between:1,999999999'],
        ], ['transaction_code_id.in' => __('pms.vch.err_payment_code')], ['code' => __('pms.common.code'), 'name' => __('pms.common.name'),
            'transaction_code_id' => __('pms.vch.payment_code'), 'barcode_prefix' => __('pms.vch.prefix'), 'next_number' => __('pms.vch.next_number')]);
        $next = $data['next_number'] ?? null;
        unset($data['next_number']);
        $data['is_active'] = $request->boolean('is_active');
        if ($id) {
            DB::table('pms_voucher_types')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            $id = DB::table('pms_voucher_types')->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
        }
        $oldNext = $old ? VoucherService::nextCounter($p, $id) : null;
        if ($next !== null && (int) $next !== $oldNext) {
            VoucherService::setCounter($p, $id, (int) $next);
        }
        Audit::record('voucher_type', $id, $old ? 'updated' : 'created', $old ? array_intersect_key((array) $old, $data) + ['next_number' => $oldNext] : null,
            $data + ['next_number' => VoucherService::nextCounter($p, $id)], null, $p);

        return redirect()->route('setup.voucher-types.index', ['id' => $id])->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = $this->p();
        $row = DB::table('pms_voucher_types')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($row, 404);
        if (DB::table('pms_vouchers')->where('voucher_type_id', $id)->exists()) {
            return back()->with('error', __('pms.vch.type_in_use', ['code' => $row->code]));
        }
        DB::table('pms_voucher_types')->where('id', $id)->delete();
        Audit::record('voucher_type', $id, 'deleted', (array) $row, null, null, $p);

        return redirect()->route('setup.voucher-types.index')->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    /** Ödeme türü "voucher" olan etkin ödeme kodları (türde seçili eski kod pasif olsa da listede kalır). */
    private function paymentCodes(int $p, ?int $keep)
    {
        return DB::table('pms_transaction_codes')->where('property_id', $p)->where('type', 'payment')->where('payment_kind', 'voucher')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('is_active', true)->whereNull('deleted_at'))->when($keep, fn ($w) => $w->orWhere('id', $keep)))
            ->orderBy('code')->get(['id', 'code', 'name', 'currency_code']);
    }

    /** Satış (yükümlülük) kodu adayları: gelir olmayan, ödeme olmayan etkin kodlar (internal). */
    /** Satış (yükümlülük) kodu adayları: etkin internal kodlar; sistemin aktarım için ayırdığı kodlar (A/R iç ödeme, Fidelio bakiye devri) hariç. */
    private function saleCodes(int $p)
    {
        $sync = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $p)->where('key', FidelioSyncService::KEY)->value('value'), true);
        $reserved = array_filter([(string) GlobalSettings::value($p, 'ar', 'internal_payment_department'),
            (string) ($sync['balance_code'] ?? FidelioSyncService::DEFAULTS['balance_code'])]);

        return DB::table('pms_transaction_codes')->where('property_id', $p)->where('type', 'internal')->where('is_active', true)->whereNull('deleted_at')
            ->whereNotIn('code', $reserved)->orderBy('code')->get(['id', 'code', 'name']);
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
