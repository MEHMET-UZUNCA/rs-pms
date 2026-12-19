<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Core\Models\Property;
use App\Domain\Logo\LogoException;
use App\Domain\Logo\LogoExportService;
use App\Domain\Logo\LogoMappings;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logo aktarımı (docs/05): iş günü partileri (üret, yeniden üret, XML indir, gönder), satırlar, gece kapanışıyla mutabakat; Ayarlar →
 * Logo hesap eşlemesi ve eksik eşleme raporu. REST / LObjects otel Logo erişimini verene kadar "yapılandırılmadı" hatası verir.
 */
class LogoController extends Controller
{
    public function __construct(private readonly LogoExportService $logo) {}

    public function index(Request $request): View
    {
        $property = app(Property::class);
        $p = (int) $property->id;
        $bd = $this->date($request);
        $batches = DB::table('pms_logo_export_batches as b')->leftJoin('pms_users as u', 'u.id', '=', 'b.exported_by')
            ->where('b.property_id', $p)->where('b.business_date', $bd)->orderByRaw("CASE WHEN b.status = 'cancelled' THEN 1 ELSE 0 END")->orderBy('b.id')
            ->get(['b.*', 'u.name as exported_by_name']);
        $selected = (int) $request->query('batch') ?: null;

        return view('cashiering.logo', [
            'date' => $bd, 'batches' => $batches, 'selected' => $selected,
            'lines' => $selected && $batches->contains('id', $selected)
                ? DB::table('pms_logo_export_lines')->where('batch_id', $selected)->orderBy('line_no')->get() : collect(),
            'reconciliation' => $this->logo->reconcile($p, $bd),
            'missing' => LogoMappings::missing($p)->where('used', true)->count(),
            'transport' => (string) GlobalSettings::value($p, 'logo', 'transport'),
            'closed' => $bd < $this->current(),
            'canRegenerate' => Gate::allows('permission', 'cashiering.logo_regenerate'),
        ]);
    }

    /** Günün eksik partilerini üretir (var olana dokunmaz). */
    public function generate(Request $request): RedirectResponse
    {
        $p = (int) app(Property::class)->id;
        $bd = $this->date($request);
        if ($bd >= $this->current()) {
            return back()->with('error', __('pms.logo.err_open_day'));
        }
        foreach (LogoExportService::TYPES as $type) {
            $this->logo->generate($p, $bd, $type, $request->user()->id);
        }
        $this->logo->storeReconciliation($p, $bd);

        return redirect()->route('logo.index', ['date' => CarbonImmutable::parse($bd)->format('d.m.Y')])->with('status', __('pms.logo.generated'));
    }

    /**
     * Yeniden üretim: eski parti iptal, yenisi onun yerine. Hatalı parti (eşleme tamamlandıktan sonra) aktarım yetkisiyle; hazır ya da
     * aktarılmış parti yalnız "yeniden üretme" yetkisiyle (Varsayılan: SUP / IT1).
     */
    public function regenerate(Request $request, int $id): RedirectResponse
    {
        $batch = $this->batch($id);
        if ($batch->status === 'cancelled') {
            return back()->with('error', __('pms.logo.err_not_exportable', ['status' => __('pms.logo.statuses.cancelled')]));
        }
        if ($batch->status !== 'failed' && ! Gate::allows('permission', 'cashiering.logo_regenerate')) {
            return back()->with('error', __('pms.logo.err_regenerate'));
        }
        // Logo düşük (c): Logo'ya aktarılmış parti için uyarı ve gerekçe zorunlu (gerekçe denetim kaydına yazılır)
        $reason = trim((string) $request->input('reason'));
        if ($batch->status === 'exported' && mb_strlen($reason) < 3) {
            return back()->with('error', __('pms.logo.err_regenerate_reason'));
        }
        try {
            $new = $this->logo->generate((int) $batch->property_id, (string) $batch->business_date, $batch->type, $request->user()->id, true, mb_substr($reason, 0, 500));
        } catch (LogoException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->logo->storeReconciliation((int) $batch->property_id, (string) $batch->business_date);

        return redirect()->route('logo.index', ['date' => CarbonImmutable::parse($batch->business_date)->format('d.m.Y'), 'batch' => $new->id])
            ->with($new->status === 'failed' ? 'error' : 'status', $new->status === 'failed' ? $new->error : __('pms.logo.regenerated'));
    }

    /** XML dosyası (Logo'da elle içe aktarma). Düşük u: GET yan etkisizdir; parti durumu değişmez, "aktarıldı" işareti ayrı POST (send). */
    public function download(Request $request, int $id): Response|RedirectResponse
    {
        try {
            $file = $this->logo->render($this->batch($id), 'xml');
        } catch (LogoException $e) {
            return back()->with('error', $e->getMessage());
        }

        return response($file['content'], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$file['file_name'].'"',
        ]);
    }

    /**
     * Genel Ayarlar → Logo aktarım yöntemiyle gönderim (POST, CSRF). XML'de dosya Logo'ya elle aktarılır: bu işlem partiyi "aktarıldı" işaretler
     * (Düşük u; indirme işaretlemez). REST / LObjects henüz yapılandırılmadı.
     */
    public function send(Request $request, int $id): Response|RedirectResponse
    {
        $transport = (string) GlobalSettings::value((int) app(Property::class)->id, 'logo', 'transport');
        try {
            $this->logo->export($this->batch($id), $transport, $request->user()->id);
        } catch (LogoException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __($transport === 'xml' ? 'pms.logo.marked_exported' : 'pms.logo.exported'));
    }

    public function mappings(): View
    {
        $p = (int) app(Property::class)->id;

        return view('setup.logo-mappings', ['groups' => LogoMappings::rows($p), 'missing' => LogoMappings::missing($p)]);
    }

    public function saveMappings(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'map' => ['required', 'array'], 'map.*' => ['array'], 'map.*.*.account' => ['nullable', 'string', 'max:30'],
            'map.*.*.cost_center' => ['nullable', 'string', 'max:30'],
        ], [], ['map.*.*.account' => __('pms.logo.account'), 'map.*.*.cost_center' => __('pms.logo.cost_center')]);
        $p = (int) app(Property::class)->id;
        $rows = collect(LogoMappings::rows($p));
        DB::transaction(function () use ($d, $p, $rows) {
            foreach ($d['map'] as $type => $items) {
                if (! in_array($type, LogoMappings::TYPES, true)) {
                    continue;
                }
                $known = $rows[$type]->keyBy(fn ($r) => (string) $r->key);
                foreach ($items as $key => $v) {
                    $row = $known[(string) $key] ?? null;
                    // yalnız bu tesisin kalemleri ve değişen satırlar
                    if (! $row || (trim((string) ($v['account'] ?? '')) === (string) $row->account && trim((string) ($v['cost_center'] ?? '')) === (string) $row->cost_center)) {
                        continue;
                    }
                    LogoMappings::save($p, $type, $row->key, $v['account'] ?? null, $v['cost_center'] ?? null);
                }
            }
        });

        return redirect()->route('setup.logo.index')->with('status', __('pms.logo.saved'));
    }

    /** Seçilen iş günü; varsayılan son kapanan gün. */
    private function date(Request $request): string
    {
        $current = CarbonImmutable::parse(app(Property::class)->current_business_date);

        return (BusinessDateInput::parse((string) $request->input('date', ''), $current) ?? $current->subDay())->toDateString();
    }

    private function current(): string
    {
        return CarbonImmutable::parse(app(Property::class)->current_business_date)->toDateString();
    }

    private function batch(int $id): object
    {
        $batch = DB::table('pms_logo_export_batches')->where('id', $id)->where('property_id', app(Property::class)->id)->first();
        abort_unless($batch, 404);

        return $batch;
    }
}
