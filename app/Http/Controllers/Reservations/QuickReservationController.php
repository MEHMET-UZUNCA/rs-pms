<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Support\ChildCategories;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Reservation → Quick Reservation (Fidelio): geliş, gece, kişi ve fiyat kodu girilir; her oda tipi için konaklama boyunca en az kalan oda
 * ve fiyat kodundan konaklama toplamı (gece ortalaması ile) gösterilir. Satırdan rezervasyon kartı bu bilgilerle dolu açılır;
 * misafir adı girilip kaydedilir.
 */
class QuickReservationController extends Controller
{
    public function index(Request $request, RateCalculator $rates, AvailabilityService $availability): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $arrival = BusinessDateInput::parse((string) $request->query('arrival', ''), $bd) ?? $bd;
        $arrival = $arrival->lt($bd) ? $bd : $arrival;
        $nights = max(1, min(60, (int) $request->query('nights', 1)));
        $departure = $arrival->addDays($nights);
        $adults = max(1, min(9, (int) $request->query('adults', 2)));
        $bands = ChildCategories::fromQuery($request);
        $children = array_sum($bands);
        $rateCodes = RateCode::query()->where('property_id', $p->id)->where('is_active', true)->orderBy('code')->get();
        $rateCode = $rateCodes->firstWhere('id', (int) $request->query('rate')) ?? $rateCodes->first();

        $availability->rebuild($p->id, $arrival, $departure->subDay());   // yeni kurulumda / ileri tarihte tablo boş olabilir

        $types = DB::table('pms_room_types')->where('property_id', $p->id)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')
            ->orderBy('sort')->orderBy('code')->get(['id', 'code', 'name', 'max_adults', 'max_children', 'max_occupancy']);
        $avail = DB::table('pms_inventory_daily')->where('property_id', $p->id)->where('date', '>=', $arrival->toDateString())->where('date', '<', $departure->toDateString())
            ->groupBy('room_type_id')->selectRaw('room_type_id, MIN(available) AS a, COUNT(*) AS days')->get()->keyBy('room_type_id');

        $rules = app(\App\Domain\Reservations\Services\BookingRules::class);
        $rows = $types->map(function ($t) use ($avail, $nights, $rateCode, $rates, $arrival, $adults, $children, $bands, $rules, $bd) {
            $a = $avail[$t->id] ?? null;
            $total = null;
            $occupancy = false;   // doluluğa göre fiyat kuralı uygulanan gece var mı
            if ($rateCode) {
                $total = 0.0;
                for ($i = 0; $i < $nights; $i++) {
                    $quote = $rates->quote($rateCode, (int) $t->id, $arrival->addDays($i), $adults, $bands);
                    if (! $quote->found()) {
                        $total = null;
                        break;
                    }
                    $total += $quote->amount;
                    $occupancy = $occupancy || $quote->occupancyRuleId !== null;
                }
            }

            return (object) ['id' => $t->id, 'code' => $t->code, 'name' => $t->name,
                'available' => $a && (int) $a->days === $nights ? (int) $a->a : null,
                'fits' => \App\Domain\Inventory\Models\RoomType::exceeded($t, $adults, $children) === null,   // SORU-36: tek kural
                'total' => $total !== null ? round($total, 2) : null, 'average' => $total !== null ? round($total / $nights, 2) : null, 'occupancy' => $occupancy,
                'restricted' => $rateCode ? implode('; ', $rules->rateIssues($rateCode, $bd, $arrival, $nights, (int) $t->id)) : ''];   // parti 6: fiyat kısıtlaması
        });

        return view('reservations.quick', [
            'rows' => $rows, 'rateCodes' => $rateCodes, 'rateCode' => $rateCode, 'arrival' => $arrival, 'departure' => $departure,
            'nights' => $nights, 'adults' => $adults, 'childInputs' => ChildCategories::inputs($p->id, $bands), 'childQuery' => ['children' => array_sum($bands)] + array_filter(ChildCategories::columns($bands)),
        ]);
    }
}
