<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\RateGuardrailService;
use App\Domain\Reservations\Exceptions\RateGuardrailException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Services\NightPriceService;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rezervasyon kartı → Gece fiyatları: gece bazlı fiyat değişikliği (SORU-19 / 7, yetki reservations.rate_override, neden zorunlu). */
class NightPriceController extends Controller
{
    public function update(Request $request, Reservation $reservation, NightPriceService $prices): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $request->merge(['prices' => array_map(fn ($v) => AmountInput::normalize(trim((string) $v)), (array) $request->input('prices', []))]);
        $data = $request->validate([
            'prices' => ['required', 'array'], 'prices.*' => ['required', 'numeric', 'gte:0', 'max:99999999'],
            'reason_code_id' => ['required', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $reservation->property_id)->where('category', 'rate_override')],
        ], [], ['reason_code_id' => __('pms.nprice.reason'), 'prices.*' => __('pms.card.amount')]);
        $valid = array_filter($data['prices'], fn ($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $k) === 1, ARRAY_FILTER_USE_KEY);
        try {
            $count = $prices->change($reservation, array_map('floatval', $valid), (int) $data['reason_code_id'], $request->user()->id,
                RateGuardrailService::overrideReason($request));
        } catch (ReservationException $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('guardrail', $e instanceof RateGuardrailException ? 'nights' : null);
        }

        return back()->with('status', __('pms.nprice.saved', ['count' => $count]));
    }

    /** Suite8 Exchange rates, rezervasyon düzeyi: kur yenileme ayarı (boş = fiyat kodundan / genel ayardan). Denetim kaydı fx_refresh_changed. */
    public function fxRefresh(Request $request, Reservation $reservation, ContractExchangeRate $rates): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $data = $request->validate(['fx_refresh_at_check_in' => ['nullable', Rule::in(['0', '1'])], ...ContractExchangeRate::rules()], [],
            ['fx_refresh_at_check_in' => __('pms.rates.refresh_at_checkin'), 'fx_refresh_method' => __('pms.rates.fx_refresh_method'),
                'fx_refresh_value' => __('pms.rates.fx_refresh_value'), 'fx_refresh_day' => __('pms.rates.fx_refresh_day')]);
        $data = ContractExchangeRate::normalize($data);
        $data['fx_refresh_at_check_in'] = ($data['fx_refresh_at_check_in'] ?? null) === null ? null : $data['fx_refresh_at_check_in'] === '1';
        $changed = $rates->saveOverride($reservation, $data, $request->user()->id);

        return back()->with('status', $changed ? __('pms.fxr.saved') : __('pms.fxr.unchanged'));
    }
}
