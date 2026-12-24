<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Ayarlar → Genel ayarlar (Fidelio Global Settings): sekmeler Otel bilgileri, Billing, A/R, Gece kapanışı, Profil. */
class GlobalSettingsController extends Controller
{
    public const TABS = ['generic', 'billing', 'ar', 'night_audit', 'housekeeping', 'profile', 'registration_card', 'rates', 'logo'];

    public function edit(Request $request): View
    {
        $p = app(Property::class);
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'generic';
        $codes = [];
        foreach (GlobalSettings::GROUPS[$tab] as $field => [$type]) {
            if (str_starts_with($type, 'code:')) {   // alan başına; doğrulamayla aynı kural (GlobalSettings::codeQuery)
                $codes[$field] = GlobalSettings::codeQuery($p->id, $field, substr($type, 5))->orderBy('code')->get(['code', 'name']);
            }
        }

        return view('setup.global-settings', [
            'tab' => $tab, 'values' => GlobalSettings::get($p->id, $tab), 'property' => $p, 'codes' => $codes,
            'countries' => DB::table('pms_countries')->orderBy(app()->getLocale() === 'tr' ? 'name_tr' : 'name_en')->get(['code', 'name_en', 'name_tr']),
        ]);
    }

    public function update(Request $request, string $tab): RedirectResponse
    {
        abort_unless(in_array($tab, self::TABS, true), 404);
        $p = app(Property::class);
        $fields = GlobalSettings::GROUPS[$tab] + ($tab === 'generic' ? array_map(fn ($t) => [$t, null], GlobalSettings::PROPERTY_FIELDS) : []);
        $rules = [];
        foreach ($fields as $field => [$type]) {
            [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null);
            $rules[$field] = match ($kind) {
                'int' => ['nullable', 'integer', 'between:0,99999'],
                'money' => ['nullable', 'numeric', 'between:0,999999999'],
                'text' => [in_array($field, ['name'], true) ? 'required' : 'nullable', 'string', 'max:'.$arg],
                'select' => ['required', Rule::in(explode('|', (string) $arg))],
                'code' => ['nullable', 'string', Rule::in(GlobalSettings::codeQuery($p->id, $field, (string) $arg)->pluck('code')->all())],
                'country' => [$field === 'country_code' ? 'required' : 'nullable', 'string', 'size:2', Rule::exists('pms_countries', 'code')],
                'lang' => ['required', Rule::in(array_keys(GlobalSettings::LANGUAGES))],
                'locale' => ['required', Rule::in(array_keys(config('app.locales')))],
                default => [],
            };
        }
        $rules = array_filter($rules);
        // Tutar Türkçe yazılabilir: "2.500,00" → 2500.00 (AmountInput)
        $request->merge(array_map(fn ($v) => AmountInput::normalize($v),
            $request->only(array_keys(array_filter($fields, fn ($f) => $f[0] === 'money')))));
        $data = $request->validate($rules, [], array_combine(array_keys($rules), array_map(
            fn ($f) => Lang::has('pms.global.short.'.$f) ? __('pms.global.short.'.$f) : __('pms.global.f.'.$f), array_keys($rules))));   // düşük j: uzun açıklamalı alanın kısa adı
        $values = [];
        foreach (GlobalSettings::GROUPS[$tab] as $field => [$type]) {
            $values[$field] = match (true) {
                $type === 'bool' => $request->boolean($field),
                $type === 'int' => (int) ($data[$field] ?? 0),
                $type === 'money' => round((float) ($data[$field] ?? 0), 2),
                default => ($data[$field] ?? null) === '' ? null : ($data[$field] ?? null),
            };
        }
        GlobalSettings::save($p->id, $tab, $values, $request->user()->id);
        if ($tab === 'generic') {
            $prop = array_intersect_key($data, GlobalSettings::PROPERTY_FIELDS);
            $old = DB::table('pms_properties')->where('id', $p->id)->first(array_keys($prop));
            DB::table('pms_properties')->where('id', $p->id)->update($prop + ['updated_at' => now()]);
            Audit::record('property', $p->id, 'updated', (array) $old, $prop, null, $p->id);
        }

        return redirect()->route('setup.global', ['tab' => $tab])->with('status', __('pms.global.saved'));
    }
}
