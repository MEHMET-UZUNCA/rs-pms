<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\InspectionService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * B5 — Kat Hizmetleri → Kontrol (Inspected): odanın kontrol listesi işaretlenir; zorunlu adımların hepsi tamamsa oda Inspected olur.
 * Şablon yoksa kontrol tek adımda Inspected verir. Odanın son kontrolleri aynı ekranda.
 */
class InspectionController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    public function show(Request $request, string $room): View
    {
        $p = app(Property::class)->id;
        $row = DB::table('pms_rooms as rm')->leftJoin('pms_room_types as rt', 'rt.id', '=', 'rm.room_type_id')->where('rm.property_id', $p)->where('rm.number', $room)
            ->first(['rm.id', 'rm.number', 'rm.room_type_id', 'rm.hk_status', 'rm.fo_status', 'rm.hk_status_changed_at', 'rt.code as room_type']) ?? abort(404);

        return view('housekeeping.inspect', [
            'room' => $row, 'template' => InspectionService::template($p, $row->room_type_id ? (int) $row->room_type_id : null),
            'required' => ReservationOptions::get($p)['inspection_checklist'] === 'required',
            'back' => $this->back($request), 'backKey' => $request->query('back') === 'mobile' ? 'mobile' : 'index',
            'history' => DB::table('pms_room_inspections as i')->leftJoin('pms_users as u', 'u.id', '=', 'i.inspected_by')->where('i.room_id', $row->id)
                ->orderByDesc('i.id')->limit(10)->get(['i.id', 'i.created_at', 'i.passed', 'i.results', 'i.note', 'u.username']),
        ]);
    }

    public function store(Request $request, string $room): RedirectResponse
    {
        $p = app(Property::class)->id;
        $roomId = DB::table('pms_rooms')->where('property_id', $p)->where('number', $room)->value('id') ?? abort(404);
        $data = $request->validate(['steps' => ['nullable', 'array'], 'steps.*' => ['integer'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $result = $this->inspections->record($p, (int) $roomId, $data['steps'] ?? [], $data['note'] ?? null, $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }
        if (! $result['passed']) {
            return back()->with('error', __('pms.insp.failed', ['steps' => implode(', ', $result['missing'])]));
        }

        return redirect()->to($this->back($request))->with('status', __('pms.insp.passed', ['room' => $room]));
    }

    /** Geldiği ekrana döner (Kat Hizmetleri ya da telefon ekranı); yalnız bu uygulamanın kat hizmetleri adresleri. */
    private function back(Request $request): string
    {
        $back = (string) $request->input('back', '');

        return in_array($back, ['mobile', 'index'], true) ? route('housekeeping.'.$back) : route('housekeeping.index');
    }
}
