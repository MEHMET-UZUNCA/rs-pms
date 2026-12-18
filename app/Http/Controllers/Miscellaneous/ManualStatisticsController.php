<?php

namespace App\Http\Controllers\Miscellaneous;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\ManualStatistics;
use App\Http\Controllers\Controller;
use App\Support\AmountInput;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Miscellaneous → Manuel istatistikler (Suite8 Manual Statistics; docs/10 §10.6). İş gününe sayaç değerleri girilir; gece kapanışı
 * günü kapatınca değişiklik yalnız statistics.manual_closed yetkisiyle (Varsayılan (Suite8)). Gelecek güne giriş yapılmaz.
 */
class ManualStatisticsController extends Controller
{
    public function index(Request $request, ManualStatistics $stats): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $date = BusinessDateInput::parse((string) $request->query('date', ''), $bd) ?? $bd;
        $date = $date->gt($bd) ? $bd : $date;
        $values = $stats->values((int) $p->id, $date->toDateString());
        $codes = $stats->codes((int) $p->id)->keyBy('code');
        foreach ($values as $code => $row) {   // pasif yapılmış koda o gün değer girilmişse yine görünür
            $codes[$code] ??= (object) ['code' => $code, 'name' => $row->name];
        }
        $periods = ['ly' => [$date->subYear(), $date->subYear()], 'mtd' => [$date->startOfMonth(), $date]];
        $sums = collect($stats->periodSums((int) $p->id, $periods))->keyBy('code');

        return view('miscellaneous.manual-statistics', ['date' => $date, 'bd' => $bd, 'codes' => $codes->sortKeys(), 'values' => $values, 'sums' => $sums,
            'closed' => $date->lt($bd), 'canEdit' => $this->canEdit($date, $bd)]);
    }

    public function store(Request $request, ManualStatistics $stats): RedirectResponse
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $date = BusinessDateInput::parse((string) $request->input('date', ''), $bd);
        if (! $date || $date->gt($bd)) {
            throw ValidationException::withMessages(['date' => __('pms.mstat.err_future')]);
        }
        if (! $this->canEdit($date, $bd)) {
            return back()->with('error', __('pms.mstat.err_closed', ['date' => $date->format('d.m.Y')]));
        }
        $values = [];
        foreach ((array) $request->input('v', []) as $code => $raw) {
            $raw = trim((string) $raw);
            if ($raw === '') {
                $values[(string) $code] = null;

                continue;
            }
            $v = AmountInput::normalize($raw);
            if (! is_numeric($v) || abs((float) $v) >= 1e11) {
                throw ValidationException::withMessages(['v.'.$code => __('pms.mstat.err_value', ['code' => $code, 'value' => $raw])]);
            }
            $values[(string) $code] = (float) $v;
        }
        $changed = $stats->save((int) $p->id, $date->toDateString(), $values, (int) $request->user()->id);

        return redirect()->route('statistics.manual', ['date' => $date->format('d.m.Y')])->with('status', __('pms.mstat.saved', ['n' => $changed]));
    }

    /** İş gününe herkes (statistics.manual), kapanmış güne yalnız statistics.manual_closed. */
    private function canEdit(CarbonImmutable $date, CarbonImmutable $bd): bool
    {
        return $date->gte($bd) || Gate::allows('permission', 'statistics.manual_closed');
    }
}
