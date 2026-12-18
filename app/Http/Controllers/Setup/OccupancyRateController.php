<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\OccupancyRateService;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Doluluğa göre fiyat (Suite8 occupancy based rates, parti 6): fiyat kodu, oda tipi (boş = hepsi), doluluk tabanı (otel / oda tipi),
 * eşik %, eylem (tutar ekle / yüzde ekle / başka fiyat koduna geç), etkin. Hesap OccupancyRateService'te. Her değişiklik denetim kaydına yazılır.
 */
class OccupancyRateController extends Controller
{
    public function index(): View
    {
        $p = app(Property::class);

        return view('setup.occupancy-rates', [
            'rows' => DB::table('pms_occupancy_rate_rules')->where('property_id', $p->id)->orderByDesc('is_active')->orderBy('rate_code_id')->orderBy('room_type_id')
                ->orderBy('occupancy_from_pct')->orderBy('id')->get()->push(null),
            'roomTypes' => DB::table('pms_room_types')->where('property_id', $p->id)->where('is_pseudo', false)->whereNull('deleted_at')->orderBy('sort')->get(['id', 'code', 'name']),
            'rateCodes' => DB::table('pms_rate_codes')->where('property_id', $p->id)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'currency_code']),
            'mode' => GlobalSettings::value($p->id, 'rates', 'occupancy_rate_mode'),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = $id ? DB::table('pms_occupancy_rate_rules')->where('id', $id)->where('property_id', $p)->first() : null;
        $id && abort_unless($old, 404);
        foreach (['occupancy_from_pct', 'value'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : AmountInput::normalize($raw)]);
        }
        $rateCodes = Rule::exists('pms_rate_codes', 'id')->where('property_id', $p)->whereNull('deleted_at');
        $data = $request->validate([
            'rate_code_id' => ['required', 'integer', $rateCodes],
            'room_type_id' => ['nullable', 'integer', Rule::exists('pms_room_types', 'id')->where('property_id', $p)],
            'basis' => ['required', Rule::in(OccupancyRateService::BASES)],
            'occupancy_from_pct' => ['required', 'numeric', 'between:0,100'],
            'action' => ['required', Rule::in(OccupancyRateService::ACTIONS)],
            'value' => ['nullable', 'required_unless:action,rate_code', 'numeric', $request->input('action') === 'percent' ? 'between:-100,1000' : 'between:-99999999,99999999'],
            'target_rate_code_id' => ['nullable', 'required_if:action,rate_code', 'integer', $rateCodes, 'different:rate_code_id'],
        ], ['value.required_unless' => __('pms.occrate.err_value'), 'target_rate_code_id.required_if' => __('pms.occrate.err_target')], [
            'rate_code_id' => __('pms.occrate.rate_code'), 'room_type_id' => __('pms.occrate.room_type'), 'basis' => __('pms.occrate.basis'),
            'occupancy_from_pct' => __('pms.occrate.threshold'), 'action' => __('pms.occrate.action'), 'value' => __('pms.occrate.value'),
            'target_rate_code_id' => __('pms.occrate.target'),
        ]);
        $isLevel = $data['action'] === 'rate_code';
        if ($isLevel) {
            // Fiyat seviyesine geçişte hedef fiyat kodu aynı para biriminde olmalı (gece tutarı o koddan alınır)
            $currencies = DB::table('pms_rate_codes')->whereIn('id', [$data['rate_code_id'], $data['target_rate_code_id']])->pluck('currency_code')->unique();
            if ($currencies->count() > 1) {
                return back()->withInput()->withErrors(['target_rate_code_id' => __('pms.occrate.err_currency')]);
            }
        }
        $row = [
            'rate_code_id' => (int) $data['rate_code_id'], 'room_type_id' => $data['room_type_id'] ?? null, 'basis' => $data['basis'],
            'occupancy_from_pct' => round((float) $data['occupancy_from_pct'], 2), 'action' => $data['action'],
            'value' => $isLevel ? null : round((float) $data['value'], 2), 'target_rate_code_id' => $isLevel ? (int) $data['target_rate_code_id'] : null,
            'is_active' => $request->boolean('is_active'),
        ];
        if ($id) {
            DB::table('pms_occupancy_rate_rules')->where('id', $id)->update($row + ['updated_at' => now()]);
        } else {
            $id = DB::table('pms_occupancy_rate_rules')->insertGetId($row + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
        }
        Audit::record('occupancy_rate_rule', $id, $old ? 'updated' : 'created', $old ? array_intersect_key((array) $old, $row) : null, $row, null, $p);

        return back()->with('status', __('pms.occrate.saved'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        $old = DB::table('pms_occupancy_rate_rules')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($old, 404);
        DB::table('pms_occupancy_rate_rules')->where('id', $id)->delete();
        Audit::record('occupancy_rate_rule', $id, 'deleted', (array) $old, null, null, $p);

        return back()->with('status', __('pms.occrate.deleted'));
    }
}
