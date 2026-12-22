<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\PromotionService;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Promosyonlar (Suite8 Promotions, SORU-19 / 3b): kod, ad, promosyon kodu, tür (yüzde / tutar / ücretsiz gece), değer,
 * konaklama ve satış aralığı, en az gece, en çok kullanım, geçerli fiyat kodları (boş = hepsi), etkin. Uygulama PromotionService'te.
 */
class PromotionController extends Controller
{
    public function index(): View
    {
        $p = app(Property::class)->id;
        $rows = DB::table('pms_promotions')->where('property_id', $p)->whereNull('deleted_at')->orderByDesc('is_active')->orderBy('code')->get();
        $links = DB::table('pms_promotion_rate_codes')->whereIn('promotion_id', $rows->pluck('id')->all() ?: [0])->get()->groupBy('promotion_id');

        return view('setup.promotions', [
            'rows' => $rows->push(null),
            'links' => $links->map(fn ($g) => $g->pluck('rate_code_id')->map(fn ($id) => (int) $id)->all()),
            'rateCodes' => DB::table('pms_rate_codes')->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'types' => PromotionService::TYPES,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = $id ? DB::table('pms_promotions')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->first() : null;
        $id && abort_unless($old, 404);
        $raw = trim((string) $request->input('value'));
        $request->merge(['value' => $raw === '' ? null : AmountInput::normalize($raw)]);
        // Düşük r: tarih kutusu (ISO) ya da gg.aa.yyyy kabul edilir; çözülemeyen değer 422 olur (ham değer veritabanında 500 veriyordu)
        $bd = app(Property::class)->current_business_date->toImmutable();
        foreach (['stay_from', 'stay_to', 'booking_from', 'booking_to'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('pms_promotions', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:30'],
            'rule_type' => ['required', Rule::in(PromotionService::TYPES)],
            'value' => ['required', 'numeric', 'gt:0', 'max:99999999', Rule::when($request->input('rule_type') === 'percent', ['max:100']),
                Rule::when($request->input('rule_type') === 'free_nights', ['integer', 'max:365'])],
            'stay_from' => ['nullable', 'date'], 'stay_to' => ['nullable', 'date', Rule::when($request->filled('stay_from'), ['after_or_equal:stay_from'])],   // HATA-138
            'booking_from' => ['nullable', 'date'], 'booking_to' => ['nullable', 'date', Rule::when($request->filled('booking_from'), ['after_or_equal:booking_from'])],
            'min_nights' => ['nullable', 'integer', 'min:1', 'max:365'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'rate_codes' => ['nullable', 'array'], 'rate_codes.*' => ['integer', Rule::exists('pms_rate_codes', 'id')->where('property_id', $p)],
        ], [], ['value' => __('pms.promo.value'), 'code' => __('pms.promo.code'), 'name' => __('pms.promo.name')]);
        $row = [
            'code' => strtoupper($data['code']), 'name' => $data['name'], 'promo_code' => $data['promo_code'] ?? null, 'rule_type' => $data['rule_type'],
            'value' => $data['value'], 'stay_from' => $data['stay_from'] ?? null, 'stay_to' => $data['stay_to'] ?? null,
            'booking_from' => $data['booking_from'] ?? null, 'booking_to' => $data['booking_to'] ?? null,
            'min_nights' => $data['min_nights'] ?? null, 'max_uses' => $data['max_uses'] ?? null, 'is_active' => $request->boolean('is_active'),
        ];
        $rates = array_values(array_unique(array_map('intval', $data['rate_codes'] ?? [])));
        DB::transaction(function () use (&$id, $row, $rates, $p) {
            if ($id) {
                DB::table('pms_promotions')->where('id', $id)->update($row + ['updated_at' => now()]);
            } else {
                $id = DB::table('pms_promotions')->insertGetId($row + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('pms_promotion_rate_codes')->where('promotion_id', $id)->delete();
            DB::table('pms_promotion_rate_codes')->insert(array_map(fn ($r) => ['promotion_id' => $id, 'rate_code_id' => $r], $rates));
        });
        Audit::record('promotion', $id, $old ? 'updated' : 'created', $old ? array_intersect_key((array) $old, $row) : null, $row + ['rate_codes' => $rates], null, $p);

        return back()->with('status', __('pms.promo.saved'));
    }

    /** Silme yumuşak silmedir: promosyonlu rezervasyonların gece indirim kayıtları korunur; yeni rezervasyona seçilemez. */
    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = DB::table('pms_promotions')->where('id', $id)->where('property_id', $p)->whereNull('deleted_at')->first();
        abort_unless($old, 404);
        DB::table('pms_promotions')->where('id', $id)->update(['deleted_at' => now(), 'is_active' => false]);
        Audit::record('promotion', $id, 'deleted', (array) $old, null, null, $p);

        return back()->with('status', __('pms.promo.deleted'));
    }
}
