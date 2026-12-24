<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\MealPlanService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

/** Multiboard: rezervasyonda gece bazında pansiyon değişikliği (Meal Plan sekmesi) ve mutfak için gün gün öğün sayıları. */
class MealPlanController extends Controller
{
    public function __construct(private readonly MealPlanService $meals) {}

    public function forecast(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $from = BusinessDateInput::parse((string) $request->query('from', ''), $bd) ?? $bd;
        $days = max(1, min(31, (int) $request->query('days', 7)));

        // Günün misafir listesi (Suite8 Display guests on mealplan forecast screen): ?day= aralıktaki gün, yoksa ilk gün
        $day = BusinessDateInput::parse((string) $request->query('day', ''), $bd);
        $day = $day && $day->betweenIncluded($from, $from->addDays($days - 1)) ? $day : $from;

        return view('reservations.meal-forecast', [
            'rows' => $this->meals->forecast($p->id, $from, $from->addDays($days - 1)), 'from' => $from, 'days' => $days,
            'blocks' => $this->meals->blocks($p->id, $from, $from->addDays($days - 1)),
            'guestDay' => $day, 'guests' => $this->meals->guestsOn($p->id, $day),
            'boards' => DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
                ->leftJoin('pms_packages as pk', 'pk.id', '=', 'n.package_id')
                ->where('n.property_id', $p->id)->where('n.status', '!=', 'cancelled')->whereIn('r.status', ['confirmed', 'tentative', 'in_house', 'checked_out'])
                ->whereBetween('n.stay_date', [$from->toDateString(), $from->addDays($days - 1)->toDateString()])
                ->groupBy('pk.code')->selectRaw("COALESCE(pk.code, '-') AS board, COUNT(*) AS room_nights, SUM(n.adults) AS adults, SUM(n.children) AS children")
                ->orderBy('board')->get(),
        ]);
    }

    public function change(Request $request, Reservation $reservation): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        // low g: yalnız ISO tarih (Y-m-d); "12/11/2026" gibi biçimler gün / ay karışıklığıyla yanlış geceye gitmesin
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'], 'package_id' => ['nullable', 'integer'], 'adjust_rate' => ['nullable', 'boolean']],
            // Düşük (e): çevrilmiş ileti (çerçevenin varsayılan İngilizce "must match the format" iletisi yerine)
            ['from.required' => __('pms.meal.err_date'), 'to.required' => __('pms.meal.err_date'), 'from.date_format' => __('pms.meal.err_date'),
                'to.date_format' => __('pms.meal.err_date'), 'to.after_or_equal' => __('pms.meal.err_range')],
            ['from' => __('pms.meal.from_date'), 'to' => __('pms.meal.to_date')]);
        try {
            $result = $this->meals->changeBoard($reservation, $data['from'], $data['to'], $data['package_id'] ? (int) $data['package_id'] : null, $request->boolean('adjust_rate'));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $message = __('pms.meal.changed', ['count' => $result['count']]);
        if ($result['difference'] != 0.0) {
            $message .= ' '.__('pms.meal.rate_adjusted', ['amount' => number_format($result['difference'], 2, ',', '.'), 'currency' => $reservation->currency_code]);
        }

        return back()->with('status', $message);
    }
}
