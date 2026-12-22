<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * EKSIK-73: günün ikram teslim listesi (kat hizmetleri / F&B). Teslim edildi işareti rezervasyon kartındakiyle aynı işlem
 * (ücretliyse folyoya yazılır). Yetki: reservations.amenity_deliver (rezervasyon yetkisi gerekmez).
 */
class AmenityDeliveryController extends Controller
{
    public const DEPARTMENTS = ['housekeeping', 'fnb', 'front_office'];

    public function __construct(private readonly ReservationOptionsService $options) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $date = BusinessDateInput::parse((string) $request->query('date', ''), $bd) ?? $bd;
        $department = in_array($request->query('department'), self::DEPARTMENTS, true) ? (string) $request->query('department') : null;
        $rows = $this->options->amenitiesDue($p->id, $date->toDateString())->when($department, fn ($c) => $c->where('department', $department)->values());

        return view('housekeeping.amenities', ['rows' => $rows, 'date' => $date, 'department' => $department, 'businessDate' => $bd,
            'guests' => DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
                ->whereIn('r.id', $rows->pluck('reservation_id')->unique())->pluck('p.display_name', 'r.id')]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['status' => ['required', Rule::in(['delivered', 'pending'])], 'date' => ['nullable', 'date_format:Y-m-d']],
            [], ['date' => __('pms.common.date')]);
        $status = $data['status'];
        $row = DB::table('pms_reservation_amenities as x')->join('pms_reservations as r', 'r.id', '=', 'x.reservation_id')
            ->where('x.id', $id)->where('r.property_id', $p->id)->first(['x.id', 'x.reservation_id']);
        abort_unless($row, 404);
        try {
            $this->options->setAmenityStatus(Reservation::query()->findOrFail($row->reservation_id), (int) $row->id, $status, $request->user()->id, $data['date'] ?? null);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __($status === 'delivered' ? 'pms.amenity_list.delivered_done' : 'pms.amenity_list.reopened'));
    }
}
