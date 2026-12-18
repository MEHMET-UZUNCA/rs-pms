<?php

namespace App\Http\Controllers\Miscellaneous;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\Budget;
use App\Domain\Reports\ReportBuilder;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Miscellaneous → Bütçe (Suite8 Budget; docs/10 §10.5). Yıl görünümü: 12 ay bütçe / gerçekleşen / geçen yıl. Ay görünümü: ay toplamı
 * (günlere eşit dağıtılır) ve günlük giriş, yanında gerçekleşen. Gerçekleşen Manager raporuyla aynı hesaptır (ReportBuilder::periodStats).
 */
class BudgetController extends Controller
{
    public function index(Request $request, Budget $budget, ReportBuilder $builder): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $pid = (int) $p->id;
        $rooms = $budget->rooms($pid);

        if (preg_match('/^(\d{4})-(\d{2})$/', (string) $request->query('month', ''), $m) && checkdate((int) $m[2], 1, (int) $m[1])) {
            $month = CarbonImmutable::create((int) $m[1], (int) $m[2], 1);
            $end = $month->endOfMonth()->startOfDay();
            $periods = [];
            for ($d = $month; $d->lte($end); $d = $d->addDay()) {
                $periods[$d->toDateString()] = [$d, $d];
            }
            $actual = $builder->periodStats($p, $periods);
            $days = $budget->days($pid, $month, $end);
            $rows = collect($periods)->map(fn ($x, $date) => ['date' => CarbonImmutable::parse($date), 'budget' => $days[$date] ?? [],
                'derived' => $budget->derive($days[$date] ?? [], $rooms), 'actual' => $actual[$date], 'closed' => $date < $bd->toDateString()]);
            $monthBudget = $budget->figures($pid, $month, $end);

            return view('miscellaneous.budget-month', ['month' => $month, 'rows' => $rows, 'rooms' => $rooms, 'total' => $monthBudget,
                'actualTotal' => $builder->periodStats($p, ['m' => [$month, $end]])['m'], 'base' => $p->base_currency]);
        }

        $year = (int) $request->query('year', $bd->year);
        $year = $year >= 2000 && $year <= 2100 ? $year : $bd->year;
        $periods = [];
        $figures = [];
        for ($i = 1; $i <= 12; $i++) {
            $from = CarbonImmutable::create($year, $i, 1);
            $to = $from->endOfMonth()->startOfDay();
            $periods[$i] = [$from, $to];
            $periods[$i.'_ly'] = [$from->subYear(), $from->subYear()->endOfMonth()->startOfDay()];
            $figures[$i] = $budget->figures($pid, $from, $to);
        }
        $first = CarbonImmutable::create($year, 1, 1);
        $periods['year'] = [$first, $first->endOfYear()->startOfDay()];
        $periods['year_ly'] = [$first->subYear(), $first->subYear()->endOfYear()->startOfDay()];

        return view('miscellaneous.budget', ['year' => $year, 'figures' => $figures, 'actual' => $builder->periodStats($p, $periods),
            'yearBudget' => $budget->figures($pid, ...$periods['year']), 'rooms' => $rooms, 'base' => $p->base_currency]);
    }

    /** Ay toplamı: ayın günlerine eşit dağıtılır (boş alan o göstergeyi siler). */
    public function month(Request $request, Budget $budget): RedirectResponse
    {
        $month = $this->parseMonth($request);
        $totals = $this->values($request->input('total', []), 'total', $budget->rooms((int) app(Property::class)->id) * $month->daysInMonth);
        $changed = $budget->saveDays((int) app(Property::class)->id, $budget->distribute($month, $totals), $month->format('Y-m').' '.__('pms.budget.month_total'));

        return redirect()->route('statistics.budget', ['month' => $month->format('Y-m')])->with('status', __('pms.budget.saved', ['n' => $changed]));
    }

    /** Günlük giriş. */
    public function days(Request $request, Budget $budget): RedirectResponse
    {
        $month = $this->parseMonth($request);
        $rooms = $budget->rooms((int) app(Property::class)->id);
        $days = [];
        foreach ((array) $request->input('d', []) as $date => $values) {
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || substr($date, 0, 7) !== $month->format('Y-m') || ! is_array($values)) {
                continue;
            }
            $days[$date] = $this->values($values, 'd.'.$date, $rooms);
        }
        $changed = $budget->saveDays((int) app(Property::class)->id, $days, $month->format('Y-m').' '.__('pms.budget.daily'));

        return redirect()->route('statistics.budget', ['month' => $month->format('Y-m')])->with('status', __('pms.budget.saved', ['n' => $changed]));
    }

    private function parseMonth(Request $request): CarbonImmutable
    {
        $value = (string) $request->input('month', '');
        if (! preg_match('/^(\d{4})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], 1, (int) $m[1]) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            throw ValidationException::withMessages(['month' => __('pms.budget.err_month')]);
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], 1);
    }

    /**
     * Girilen göstergeler: boş = null (sil); oda sayısı tam sayı ve 0 ile $maxRooms arasında, tutarlar 0 ya da üstü.
     *
     * @return array<string, float|int|null>
     */
    private function values(mixed $input, string $field, int $maxRooms): array
    {
        $out = [];
        foreach (Budget::METRICS as $m) {
            if (! is_array($input) || ! array_key_exists($m, $input)) {
                continue;
            }
            $raw = trim((string) $input[$m]);
            if ($raw === '') {
                $out[$m] = null;

                continue;
            }
            $v = AmountInput::normalize($raw);
            $ok = is_numeric($v) && (float) $v >= 0 && (float) $v < 1e11
                && ($m !== 'rooms_sold' || (floor((float) $v) == (float) $v && (float) $v <= max($maxRooms, 0)));
            if (! $ok) {
                throw ValidationException::withMessages([$field.'.'.$m => __('pms.budget.err_value', ['metric' => __('pms.budget.metrics.'.$m), 'value' => $raw])
                    .($m === 'rooms_sold' ? ' '.__('pms.budget.err_rooms', ['max' => $maxRooms]) : '')]);
            }
            $out[$m] = $m === 'rooms_sold' ? (int) $v : round((float) $v, 2);
        }

        return $out;
    }
}
