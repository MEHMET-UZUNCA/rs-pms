<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\TurndownService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Kat Hizmetleri → Turndown (akşam yatak hazırlığı) listesi ve yapıldı / reddetti işareti. Ayar kapalıysa sayfa yoktur (404). */
class TurndownController extends Controller
{
    public function __construct(private readonly TurndownService $turndown) {}

    public function index(Request $request): View
    {
        $property = app(Property::class);
        abort_unless(TurndownService::enabled($property->id), 404);
        $floor = (int) $request->query('floor');
        $rows = $this->turndown->list($property->id, $property->current_business_date->toDateString(), $floor ?: null);

        return view('housekeeping.turndown', [
            'rows' => $rows, 'floor' => $floor, 'businessDate' => $property->current_business_date,
            'floors' => DB::table('pms_floors')->where('property_id', $property->id)->orderBy('sort')->get(['id', 'name']),
        ]);
    }

    public function mark(Request $request, int $reservation): RedirectResponse
    {
        $property = app(Property::class);
        abort_unless(TurndownService::enabled($property->id), 404);
        $data = $request->validate(['status' => ['required', Rule::in([...TurndownService::STATUSES, 'clear'])]]);
        try {
            $this->turndown->mark($property->id, $property->current_business_date->toDateString(), $reservation, $data['status'], $request->user()->id);
        } catch (HousekeepingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.turndown.saved'));
    }
}
