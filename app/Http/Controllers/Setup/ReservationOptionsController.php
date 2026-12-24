<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Services\EarlyLateFeeService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Rezervasyon seçenekleri (Fidelio Global Settings → Reservation 1–4, Rates, Policies): sekmeli ve gruplu (ReservationOptions::TABS).
 * Her sekme ayrı formdur, yalnız kendi alanlarını kaydeder (kısmi kayıt): bir sekmeyi kaydetmek ötekilerin değerini silmez. Kur ve politika
 * sekmeleri Genel ayarlar gruplarını (GlobalSettings) aynı yerden düzenler.
 */
class ReservationOptionsController extends Controller
{
    public function edit(Request $request): View
    {
        $p = app(Property::class)->id;
        $tab = array_key_exists((string) $request->query('tab'), ReservationOptions::TABS) ? (string) $request->query('tab') : 'general';
        // Kod listeleri alan başına; doğrulamayla aynı kural (GlobalSettings::codeQuery)
        $codes = [];
        foreach (ReservationOptions::TABS[$tab] as $f) {
            if (str_starts_with(ReservationOptions::type($f), 'code:')) {
                $codes[$f] = GlobalSettings::codeQuery($p, $f, substr(ReservationOptions::type($f), 5))->orderBy('code')->get(['code', 'name']);
            }
        }
        $globals = ReservationOptions::tabGlobals($tab);
        foreach ($globals as $group => $fields) {
            foreach ($fields as $f) {
                if (str_starts_with(GlobalSettings::GROUPS[$group][$f][0], 'code:')) {
                    $codes[$f] = GlobalSettings::codeQuery($p, $f, substr(GlobalSettings::GROUPS[$group][$f][0], 5))->orderByRaw('CAST(code AS UNSIGNED)')->get(['code', 'name']);
                }
            }
        }

        return view('setup.options.reservation', [
            'tab' => $tab, 'options' => ReservationOptions::get($p), 'globals' => $globals,
            'globalValues' => collect($globals)->mapWithKeys(fn ($f, $group) => [$group => GlobalSettings::get($p, $group)])->all(),
            'codes' => $codes,
            'paymentCodes' => GlobalSettings::codeQuery($p, 'deposit_applied_code', 'pms_transaction_codes')->orderByRaw('CAST(code AS UNSIGNED)')->get(['code', 'name']),
            'tabFields' => collect(ReservationOptions::TABS)->map(fn ($fields, $t) => self::searchLabels($t))->all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $p = app(Property::class)->id;
        $tab = (string) $request->input('tab', 'general');
        abort_unless(array_key_exists($tab, ReservationOptions::TABS), 404);
        $fields = ReservationOptions::tabOptions($tab);
        $rules = [];
        foreach ($fields as $f) {
            $rules[$f] = $this->rule(ReservationOptions::type($f), $f, $p);
        }
        $globals = ReservationOptions::tabGlobals($tab);
        if (! $request->has('early_arrival_action')) {   // bu alanları göndermeyen istek (önceden açık kalmış sayfa) Early / Late ayarını silmez
            unset($globals['early_late']);
        }
        foreach ($globals as $group => $list) {
            foreach ($list as $f) {
                $rules[$f] = $this->rule(GlobalSettings::GROUPS[$group][$f][0], $f, $p);
            }
        }
        if (isset($rules['refresh_value'])) {   // Suite8 Exchange rates: değer yönteme göre (ContractExchangeRate)
            $rules['refresh_value'] = ContractExchangeRate::valueRule((string) $request->input('refresh_method', GlobalSettings::value($p, 'exchange', 'refresh_method')));
        }
        foreach (array_intersect(['early_arrival_buffer', 'late_departure_buffer'], array_keys($rules)) as $f) {
            $rules[$f] = ['nullable', 'integer', 'between:0,1439'];
        }
        $moneyFields = collect($globals)->flatMap(fn ($list, $group) => array_filter($list, fn ($f) => GlobalSettings::GROUPS[$group][$f][0] === 'money'))->all();
        $request->merge(array_map(fn ($v) => AmountInput::normalize($v), $request->only($moneyFields)));
        $request->merge(['block_code_format' => mb_strtoupper(trim((string) $request->input('block_code_format')))]);
        $rules = array_filter($rules);
        $data = $request->validate($rules, [], array_combine(array_keys($rules), array_map(fn ($f) => self::label($f), array_keys($rules))));
        if (isset($globals['early_late'])) {
            EarlyLateFeeService::assertSettings($data);   // kodsuz Ask / Automatic kaydedilmez
        }

        $values = [];
        foreach ($fields as $f) {
            $type = ReservationOptions::type($f);
            $values[$f] = match (true) {
                $type === 'bool' => $request->boolean($f),
                str_starts_with($f, 'meals_') => ['breakfast' => $request->boolean("{$f}.breakfast"), 'lunch' => $request->boolean("{$f}.lunch"), 'dinner' => $request->boolean("{$f}.dinner")],
                default => ($data[$f] ?? null) === '' ? null : ($data[$f] ?? null),
            };
        }
        $values = array_replace($values, array_filter([
            'web_status' => array_key_exists('web_status', $values) ? ($values['web_status'] ?? 'confirmed') : null,
            'deposit_applied_code' => array_key_exists('deposit_applied_code', $values) ? ($values['deposit_applied_code'] ?? ReservationOptionsService::DEPOSIT_APPLIED_CODE) : null,
            'inspection_checklist' => array_key_exists('inspection_checklist', $values) ? ($values['inspection_checklist'] ?? ReservationOptions::get($p)['inspection_checklist']) : null,
        ], fn ($v) => $v !== null));
        if ($values) {
            ReservationOptions::save($p, $values, $request->user()->id);
        }
        foreach ($globals as $group => $list) {
            $g = [];
            foreach ($list as $f) {
                $type = GlobalSettings::GROUPS[$group][$f][0];
                $g[$f] = match (true) {
                    $type === 'bool' => $request->boolean($f),
                    $f === 'refresh_value' && ! in_array($request->input('refresh_method'), ['day_of_month', 'x_days_after_arrival'], true) => 0,   // gizli alan
                    $type === 'int' => (int) ($data[$f] ?? 0),
                    $type === 'money' => round((float) ($data[$f] ?? 0), 2),
                    default => ($data[$f] ?? null) === '' ? null : ($data[$f] ?? null),
                };
            }
            GlobalSettings::save($p, $group, $g, $request->user()->id);
        }

        return redirect()->route('setup.options.reservation', ['tab' => $tab])->with('status', __('pms.options.saved'));
    }

    /** Alanın adı: rezervasyon seçeneğiyse pms.options, Genel ayarlar alanıysa pms.global.f (kısa adı varsa o). */
    public static function label(string $field): string
    {
        if (array_key_exists($field, ReservationOptions::DEFAULTS) || $field === 'meals') {
            return __('pms.options.'.($field === 'meals' ? 'meal_defaults' : $field));
        }

        return Lang::has('pms.global.short.'.$field) ? __('pms.global.short.'.$field) : __('pms.global.f.'.$field);
    }

    /** Ayar aramasının sekmede baktığı metin: sekme adı, alan adları ve açıklamaları, bütün dillerde. */
    public static function searchLabels(string $tab): string
    {
        $out = [];
        foreach (array_keys(config('app.locales')) as $locale) {
            $out[] = __('pms.options.tabs.'.$tab, [], $locale);
            foreach (ReservationOptions::TABS[$tab] as $f) {
                if (str_starts_with($f, 'global:')) {
                    foreach (ReservationOptions::tabGlobals($tab) as $group => $list) {
                        foreach ($list as $g) {
                            $out[] = __('pms.global.f.'.$g, [], $locale);
                        }
                    }

                    continue;
                }
                $key = $f === 'meals' ? 'meal_defaults' : $f;
                $out[] = __('pms.options.'.$key, [], $locale);
                if (Lang::has('pms.options.d.'.$key, $locale, false)) {
                    $out[] = __('pms.options.d.'.$key, [], $locale);
                }
            }
        }

        return implode(' ', array_unique(array_filter($out, 'is_string')));
    }

    /** @return list<mixed> */
    private function rule(string $type, string $field, int $p): array
    {
        [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null);

        return match ($kind) {
            'time' => ['required', 'date_format:H:i'],
            'status' => ['required', Rule::in(ReservationOptions::ROOM_STATUSES)],
            'select' => [in_array($field, ['inspection_checklist', 'web_status'], true) ? 'nullable' : 'required', Rule::in(explode('|', (string) $arg))],
            // Listedeki kodlar (GlobalSettings::codeQuery): uygun olmayan kod gönderilirse reddedilir
            'code' => ['nullable', 'string', Rule::in(GlobalSettings::codeQuery($p, $field, (string) $arg)->pluck('code')->all())],
            'payment_code' => ['nullable', 'string', Rule::in(GlobalSettings::codeQuery($p, $field, 'pms_transaction_codes')->pluck('code')->all())],
            'block_format' => ['required', 'string', 'max:20', 'regex:/^['.ReservationOptions::BLOCK_CODE_LETTERS.'0-9._\-]+$/'],
            'int' => ['nullable', 'integer', 'between:0,99999'],
            'money' => ['nullable', 'numeric', 'between:0,999999999'],
            'text' => ['nullable', 'string', 'max:'.$arg],
            'meals' => [],
            default => [],
        };
    }
}
