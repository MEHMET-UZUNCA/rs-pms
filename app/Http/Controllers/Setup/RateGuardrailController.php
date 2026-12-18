<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Fiyat sınırları (Kamra rate_guardrail, SORU-19/3d): oda tipi ve / veya fiyat kodu için elle fiyatın alt / üst sınırı, hafta
 * günleri, etkin. Denetim RateGuardrailService'te. Her değişiklik denetim kaydına yazılır.
 */
class RateGuardrailController extends Controller
{
    public function index(): View
    {
        $p = app(Property::class);

        return view('setup.rate-guardrails', [
            'rows' => DB::table('pms_rate_guardrails')->where('property_id', $p->id)->orderByDesc('is_active')->orderBy('rate_code_id')->orderBy('room_type_id')->orderBy('id')->get()->push(null),
            'roomTypes' => DB::table('pms_room_types')->where('property_id', $p->id)->orderBy('sort')->get(['id', 'code', 'name']),
            'rateCodes' => DB::table('pms_rate_codes')->where('property_id', $p->id)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'currency_code']),
            'base' => $p->base_currency,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = $id ? DB::table('pms_rate_guardrails')->where('id', $id)->where('property_id', $p)->first() : null;
        $id && abort_unless($old, 404);
        foreach (['floor_price', 'ceiling_price'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : AmountInput::normalize($raw)]);
        }
        $data = $request->validate([
            'room_type_id' => ['nullable', 'integer', Rule::exists('pms_room_types', 'id')->where('property_id', $p)],
            'rate_code_id' => ['nullable', 'integer', Rule::exists('pms_rate_codes', 'id')->where('property_id', $p)],
            'floor_price' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'required_without:ceiling_price'],
            'ceiling_price' => ['nullable', 'numeric', 'min:0', 'max:99999999', Rule::when($request->filled('floor_price'), ['gte:floor_price'])],   // HATA-138: yalnız üst sınır da olur
            'days' => ['required', 'array', 'min:1'], 'days.*' => ['integer', 'between:0,6'],
        ], ['days.required' => __('pms.rates.err_days'), 'floor_price.required_without' => __('pms.guardrail.err_no_limit')],
            ['floor_price' => __('pms.guardrail.floor'), 'ceiling_price' => __('pms.guardrail.ceiling')]);
        $row = [
            'room_type_id' => $data['room_type_id'] ?? null, 'rate_code_id' => $data['rate_code_id'] ?? null,
            'floor_price' => $data['floor_price'] ?? null, 'ceiling_price' => $data['ceiling_price'] ?? null,
            'weekdays' => array_sum(array_map(fn ($d) => 1 << (int) $d, array_unique($data['days']))), 'is_active' => $request->boolean('is_active'),
        ];
        if ($id) {
            DB::table('pms_rate_guardrails')->where('id', $id)->update($row + ['updated_at' => now()]);
        } else {
            $id = DB::table('pms_rate_guardrails')->insertGetId($row + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
        }
        Audit::record('rate_guardrail', $id, $old ? 'updated' : 'created', $old ? array_intersect_key((array) $old, $row) : null, $row, null, $p);

        return back()->with('status', __('pms.guardrail.saved'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = DB::table('pms_rate_guardrails')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($old, 404);
        DB::table('pms_rate_guardrails')->where('id', $id)->delete();
        Audit::record('rate_guardrail', $id, 'deleted', (array) $old, null, null, $p);

        return back()->with('status', __('pms.guardrail.deleted'));
    }
}
