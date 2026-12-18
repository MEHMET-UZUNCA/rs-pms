<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Ayarlar → Rezervasyon seçenekleri (Fidelio Global Settings → Reservation 1). */
class ReservationOptionsController extends Controller
{
    public function edit(): View
    {
        $p = app(Property::class)->id;
        $codes = fn (string $table) => DB::table($table)->where('property_id', $p)->whereNull('deleted_at')->orderBy('code')->get(['code', 'name']);

        return view('setup.options.reservation', ['options' => ReservationOptions::get($p),
            'paymentCodes' => DB::table('pms_transaction_codes')->where('property_id', $p)->whereIn('type', ['payment', 'deposit'])->where('is_active', true)
                ->whereNull('deleted_at')->orderByRaw('CAST(code AS UNSIGNED)')->get(['code', 'name']),
            'resTypes' => $codes('pms_reservation_types'), 'markets' => $codes('pms_market_segments'), 'sources' => $codes('pms_source_codes')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $time = ['required', 'date_format:H:i'];
        $status = ['required', Rule::in(ReservationOptions::ROOM_STATUSES)];
        $data = $request->validate([
            'check_in_time' => $time, 'check_out_time' => $time, 'day_use_check_in_time' => $time, 'day_use_check_out_time' => $time,
            'status_after_check_in' => $status, 'status_after_check_out' => $status, 'status_after_audit_occupied' => $status, 'status_after_no_show' => $status,
            'dirty_room_check_in' => ['required', Rule::in(ReservationOptions::DIRTY_CHECK_IN)],
            'inspection_checklist' => ['nullable', Rule::in(ReservationOptions::INSPECTION_CHECKLIST)],
            'web_reservation_type' => ['nullable', 'string', 'max:10'], 'web_market' => ['nullable', 'string', 'max:10'], 'web_source' => ['nullable', 'string', 'max:10'],
            'web_status' => ['nullable', Rule::in(['confirmed', 'tentative'])],
            'privacy_retention_years' => ['nullable', 'integer', 'between:0,30'],
            'deposit_applied_code' => ['nullable', 'string', Rule::exists('pms_transaction_codes', 'code')->where('property_id', app(Property::class)->id)
                ->whereIn('type', ['payment', 'deposit'])->whereNull('deleted_at')],
        ]);
        $data['web_status'] ??= 'confirmed';
        $data['inspection_checklist'] ??= ReservationOptions::get(app(Property::class)->id)['inspection_checklist'];
        $data['deposit_applied_code'] ??= \App\Domain\Reservations\Services\ReservationOptionsService::DEPOSIT_APPLIED_CODE;
        $data['privacy_retention_years'] = (int) ($data['privacy_retention_years'] ?? 0);
        foreach (['queue_rooms', 'meal_plan', 'day_use_same_day_arrival'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        foreach (['meals_first_day', 'meals_departure_day', 'meals_day_use'] as $group) {
            $data[$group] = ['breakfast' => $request->boolean("{$group}.breakfast"), 'lunch' => $request->boolean("{$group}.lunch"), 'dinner' => $request->boolean("{$group}.dinner")];
        }
        ReservationOptions::save(app(Property::class)->id, $data, $request->user()->id);

        return redirect()->route('setup.options.reservation')->with('status', __('pms.options.saved'));
    }
}
