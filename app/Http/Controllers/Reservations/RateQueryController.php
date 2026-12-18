<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\RateQueryService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Reservation → Rate Query (Suite8): geliş, gece, yetişkin, çocuk ve (isteğe bağlı) fiyat kategorisi girilir; fiyat kodu × oda tipi
 * tablosunda konaklama toplamı, boş oda ve kısıtlamalar görünür. Hücreye tıklayınca kart o tip, kod, tarih ve kişilerle dolu açılır.
 */
class RateQueryController extends Controller
{
    public function index(Request $request, RateQueryService $query): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $arrival = BusinessDateInput::parse((string) $request->query('arrival', ''), $bd) ?? $bd;
        $arrival = $arrival->lt($bd) ? $bd : $arrival;
        $nights = max(1, min(31, (int) $request->query('nights', 1)));
        $adults = max(1, min(9, (int) $request->query('adults', 2)));
        $children = max(0, min(9, (int) $request->query('children', 0)));
        $categories = DB::table('pms_rate_categories')->where('property_id', $p->id)->orderBy('sort')->orderBy('code')->get(['id', 'code', 'name']);
        $category = $categories->firstWhere('id', (int) $request->query('category'))?->id;

        return view('reservations.rate-query', $query->grid($p->id, $bd, $arrival, $nights, $adults, $children, $category) + [
            'categories' => $categories, 'category' => $category, 'arrival' => $arrival, 'departure' => $arrival->addDays($nights),
            'nights' => $nights, 'adults' => $adults, 'children' => $children,
        ]);
    }
}
