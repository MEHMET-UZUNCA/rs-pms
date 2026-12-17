<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\RoomServiceFlagService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Kat Hizmetleri ekranından oda servis işareti (Suite8 MUR / DND): seçili odalara Make Up Room (Alt+M), Do Not Disturb (Alt+D)
 * ya da kaldır (Alt+X). Yetki: housekeeping.service_flags.
 */
class RoomServiceFlagController extends Controller
{
    public function update(Request $request, RoomServiceFlagService $flags): RedirectResponse
    {
        $property = app(Property::class);
        $data = $request->validate([
            'rooms' => ['required', 'array', 'min:1'], 'rooms.*' => ['integer'],
            'service_flag' => ['required', Rule::in(['mur', 'dnd', 'off'])],
        ], ['rooms.required' => __('pms.hkscreen.select_rooms')]);
        $by = ['user_id' => $request->user()->id, 'source' => 'user'];
        $count = 0;
        try {
            DB::transaction(function () use ($data, $property, $flags, $by, &$count) {
                foreach (DB::table('pms_rooms')->where('property_id', $property->id)->whereIn('id', $data['rooms'])->get(['id', 'service_flag']) as $room) {
                    $changed = $data['service_flag'] === 'off'
                        ? ($room->service_flag && $flags->set($property->id, (int) $room->id, $room->service_flag, false, $by))
                        : $flags->set($property->id, (int) $room->id, $data['service_flag'], true, $by);
                    $count += (int) $changed;
                }
            });
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hkscreen.updated', ['count' => $count]));
    }
}
