<?php

namespace App\Http\Controllers\Miscellaneous;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\ReconciliationService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Miscellaneous → Mutabakat: paralel dönemde eski PMS ile RS PMS'in gün karşılaştırması (docs/18-gecis-merkezi.md §5). */
class ReconciliationController extends Controller
{
    public function index(Request $request, ReconciliationService $service): View
    {
        $p = app(Property::class);
        $today = now($p->timezone ?: config('app.timezone'))->toImmutable()->startOfDay();
        $date = BusinessDateInput::parse((string) $request->query('date', ''), $today) ?? $today;
        $section = in_array($request->query('section'), ReconciliationService::SECTIONS, true) ? $request->query('section') : null;
        $onlyDiff = $request->boolean('diff');
        $result = $service->run($p->id, $date->toDateString());
        $lines = collect($result['lines'])->when($section, fn ($c) => $c->where('section', $section))->when($onlyDiff, fn ($c) => $c->where('kind', 'diff'))->values();

        return view('miscellaneous.reconciliation', ['date' => $date, 'result' => $result, 'lines' => $lines, 'section' => $section, 'onlyDiff' => $onlyDiff]);
    }
}
