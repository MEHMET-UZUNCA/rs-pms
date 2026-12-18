<?php

namespace App\Http\Controllers\FrontOffice;

use App\Domain\Core\Models\Property;
use App\Domain\Pbx\PbxService;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Front Office → Wake Up (Fidelio Wake Up): resepsiyonun kurduğu uyandırma santrale gider (FIAS WR, iptal WC); misafirin oda telefonundan
 * kurduğu uyandırma santralden gelir (kaynak: santral). Santral aradığında sonuç (WA) gelir: yapıldı / cevapsız.
 */
class WakeUpController extends Controller
{
    public function index(Request $request): View
    {
        $p = app(Property::class);
        $day = BusinessDateInput::parse((string) $request->query('date', ''), CarbonImmutable::today()) ?? CarbonImmutable::today();

        return view('front-office.wake-up', [
            'day' => $day,
            'rows' => DB::table('pms_wakeup_calls as w')->join('pms_rooms as rm', 'rm.id', '=', 'w.room_id')
                ->join('pms_reservations as r', 'r.id', '=', 'w.reservation_id')->leftJoin('pms_profiles as g', 'g.id', '=', 'r.profile_id')
                ->where('w.property_id', $p->id)->whereBetween('w.call_at', [$day->startOfDay()->toDateTimeString(), $day->endOfDay()->toDateTimeString()])
                ->orderBy('w.call_at')->orderBy('rm.number')
                ->leftJoin('pms_users as u', 'u.id', '=', 'w.created_by')
                ->get(['w.*', 'rm.number as room', 'g.display_name', 'r.confirmation_number', 'u.username']),
            'pbx' => app(PbxService::class)->hasActive($p->id, 'pbx'),
        ]);
    }

    public function store(Request $request, PbxService $pbx): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['room' => ['required', 'string', 'max:10'], 'date' => ['required', 'string'], 'time' => ['required', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:200']], [], ['room' => __('pms.wakeup.room'), 'date' => __('pms.wakeup.date'), 'time' => __('pms.wakeup.time'), 'note' => __('pms.wakeup.note')]);
        $date = BusinessDateInput::parse($data['date'], CarbonImmutable::today());
        $at = $date ? CarbonImmutable::parse($date->toDateString().' '.$data['time']) : null;
        if (! $at || $at->lt(now()->subMinute())) {
            return back()->withInput()->withErrors(['time' => __('pms.wakeup.err_past')]);
        }
        $reservation = Reservation::query()->where('property_id', $p->id)->where('status', 'in_house')
            ->whereHas('room', fn ($q) => $q->where('number', trim($data['room'])))->orderBy('id')->first();
        if (! $reservation) {
            return back()->withInput()->withErrors(['room' => __('pms.wakeup.err_room', ['room' => $data['room']])]);
        }
        DB::transaction(function () use ($p, $reservation, $at, $pbx, $data, $request) {
            DB::table('pms_wakeup_calls')->insert(['property_id' => $p->id, 'reservation_id' => $reservation->id, 'room_id' => $reservation->room_id,
                'call_at' => $at->toDateTimeString(), 'status' => 'pending', 'source' => 'manual', 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now()]);
            $pbx->wakeUp($p->id, trim($data['room']), $at, false, $reservation);
        });

        return redirect()->route('wake-up.index', ['date' => $at->format('d.m.Y')])->with('status', __('pms.wakeup.saved', ['room' => $data['room'], 'time' => $at->format('d.m.Y H:i')]));
    }

    public function cancel(PbxService $pbx, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $call = DB::table('pms_wakeup_calls as w')->join('pms_rooms as rm', 'rm.id', '=', 'w.room_id')->where('w.property_id', $p->id)->where('w.id', $id)
            ->where('w.status', 'pending')->first(['w.*', 'rm.number as room']) ?? abort(404);
        DB::transaction(function () use ($p, $call, $pbx) {
            DB::table('pms_wakeup_calls')->where('id', $call->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $pbx->wakeUp($p->id, $call->room, CarbonImmutable::parse($call->call_at), true);
        });

        return back()->with('status', __('pms.wakeup.cancelled', ['room' => $call->room]));
    }
}
