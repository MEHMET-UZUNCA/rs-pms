<?php

namespace App\Http\Controllers\Miscellaneous;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Daily\DailyOccupancyService;
use App\Domain\Migration\Daily\FidelioDailyService;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Mutabakat → Günlük doluluk: Fidelio günlük toplamları ile RS PMS (docs/18 §5), CSV ve Fidelio'dan okuma isteği. */
class DailyOccupancyController extends Controller
{
    public function index(Request $request, DailyOccupancyService $service, FidelioRequests $requests): View
    {
        $p = app(Property::class);
        [$from, $to] = $this->dates($request);
        $result = $service->run($p->id, $from->toDateString(), $to->toDateString());
        $onlyDiff = $request->boolean('diff');

        return view('miscellaneous.daily-occupancy', ['from' => $from, 'to' => $to, 'onlyDiff' => $onlyDiff, 'result' => $result,
            'days' => $onlyDiff ? array_filter($result['days'], fn ($d) => $d['diffs'] > 0) : $result['days'],
            'state' => FidelioDailyService::state($p->id), 'last' => $requests->lastFinished($p->id, 'daily')]);
    }

    public function export(Request $request, DailyOccupancyService $service): StreamedResponse
    {
        [$from, $to] = $this->dates($request);
        $result = $service->run(app(Property::class)->id, $from->toDateString(), $to->toDateString());
        $onlyDiff = $request->boolean('diff');

        return response()->streamDownload(function () use ($result, $onlyDiff) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $head = [__('pms.common.date')];
            foreach (array_keys(DailyOccupancyService::METRICS) as $m) {
                $name = __('pms.recon_daily.metrics.'.$m);
                array_push($head, $name.' (Fidelio)', $name.' (RS PMS)', $name.' ('.__('pms.recon_daily.state').')');
            }
            fputcsv($out, $head, ';', '"', '');
            $text = fn ($v) => is_float($v) ? number_format($v, 2, ',', '') : (string) $v;
            foreach ($result['days'] as $d => $day) {
                if ($onlyDiff && $day['diffs'] === 0) {
                    continue;
                }
                $row = [$d];
                foreach ($day['cells'] as $c) {
                    array_push($row, $text($c['fidelio']), $text($c['rs']), __('pms.recon_daily.states.'.$c['state']));
                }
                fputcsv($out, $row, ';', '"', '');
            }
            fclose($out);
        }, 'gunluk-doluluk-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Ekrandaki aralığı (ya da "all" ile ileri bir yıl + geçmişi) Fidelio'dan okuma isteği; web isteği Fidelio okumaz (docs/06 §6.6). */
    public function read(Request $request, FidelioRequests $requests): RedirectResponse
    {
        [$from, $to] = $this->dates($request);
        $r = $requests->queue(app(Property::class)->id, 'daily', $request->boolean('all') ? null : FidelioDailyService::range($from, $to), $request->user()?->id);

        return back()->with('status', __($r->duplicate ? 'pms.fidelio_sync.already_queued' : 'pms.fidelio_sync.queued'));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} varsayılan: bugünden iki hafta; en çok 93 gün */
    private function dates(Request $request): array
    {
        $p = app(Property::class);
        $today = CarbonImmutable::parse(now($p->timezone ?: config('app.timezone'))->toDateString());
        $from = BusinessDateInput::parse((string) $request->input('from', ''), $today) ?? $today;
        $to = BusinessDateInput::parse((string) $request->input('to', ''), $today) ?? $from->addDays(13);

        return [$from, $to->max($from)->min($from->addDays(DailyOccupancyService::MAX_DAYS - 1))];
    }
}
