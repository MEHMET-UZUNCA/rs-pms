<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\RoomDiscrepancyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Rooms Management → Discrepant Rooms (Suite8; EKSIK-20). Alt+1 uyuşmazlıklar (skip / sleep / kişi sayısı, kontrol notu),
 * Alt+2 kat hizmeti bildirimi (her oda için dolu / boş ve kişi sayısı, F10 kaydet). Yazdırma ve CSV rapor ekranından (Discrepant Rooms).
 * Görmek: kat hizmetleri ya da rezervasyon yetkisi. Bildirim: housekeeping.hk_occupancy. Not: bildirim ya da rezervasyon düzenleme yetkisi.
 */
class RoomDiscrepancyController extends Controller
{
    public function __construct(private readonly RoomDiscrepancyService $service) {}

    public function index(Request $request): View
    {
        abort_unless(Gate::allows('permission', 'housekeeping.view') || Gate::allows('permission', 'reservations.view'), 403);
        $property = app(Property::class);
        $tab = $request->query('tab') === 'entry' && Gate::allows('permission', 'housekeeping.hk_occupancy') ? 'entry' : 'list';
        $type = in_array($request->query('type'), RoomDiscrepancyService::TYPES, true) ? $request->query('type') : null;
        $floor = (int) $request->query('floor');
        $rooms = $this->service->rooms($property->id);
        $discrepant = $rooms->whereNotNull('type');

        return view('housekeeping.discrepancies', [
            'tab' => $tab, 'type' => $type, 'floor' => $floor, 'businessDate' => $property->current_business_date,
            'rows' => $tab === 'entry' ? $rooms->when($floor, fn ($c) => $c->where('floor_id', $floor))->values() : $discrepant->when($type, fn ($c) => $c->where('type', $type))->values(),
            'counts' => collect(RoomDiscrepancyService::TYPES)->mapWithKeys(fn ($t) => [$t => $discrepant->where('type', $t)->count()]),
            'reported' => $rooms->whereNotNull('hk_reported')->count(), 'total' => $rooms->count(),
            'floors' => DB::table('pms_floors')->where('property_id', $property->id)->orderBy('sort')->get(['id', 'name']),
            'canReport' => Gate::allows('permission', 'housekeeping.hk_occupancy'),
            'canNote' => Gate::allows('permission', 'housekeeping.hk_occupancy') || Gate::allows('permission', 'reservations.edit'),
            'canPrint' => Gate::allows('permission', 'reports.housekeeping'),
        ]);
    }

    public function report(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'hk' => ['required', 'array'], 'hk.*.status' => ['nullable', Rule::in(array_merge(['', 'occupied', 'vacant']))],
            'hk.*.persons' => ['nullable', 'integer', 'between:0,20'],
        ], [], ['hk.*.persons' => __('pms.hk2.hk_persons')]);
        try {
            $count = $this->service->report(app(Property::class)->id, collect($data['hk'])->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all(), $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hkscreen.updated', ['count' => $count]));
    }

    public function note(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('permission', 'housekeeping.hk_occupancy') || Gate::allows('permission', 'reservations.edit'), 403);
        $data = $request->validate(['room_id' => ['required', 'integer'], 'note' => ['required', 'string', 'max:500']]);
        try {
            $this->service->note(app(Property::class)->id, (int) $data['room_id'], $data['note'], $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.hk2.note_saved'));
    }
}
