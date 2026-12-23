<?php

namespace App\Http\Controllers;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\ReportCatalog;
use App\Support\Audit\DeletedRows;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Favori raporlar (pms_saved_reports; docs/10 §10.7): kullanıcı raporu süzgeçleriyle kaydeder, rapor listesinde tek tıkla yeniden açar.
 * Varsayılan (Suite8): tarihler iş gününe göre kaydedilir ("iş günü", "iş günü +13"), her açılışta o günün iş gününe göre hesaplanır;
 * "Sabit tarih" işaretlenirse girilen tarihler aynen kalır. Paylaşılan favoriyi tesisin bütün kullanıcıları görür (açmak için yine
 * raporun yetkisi gerekir); paylaşmak ve paylaşılanı silmek reports.saved_share yetkisiyle.
 */
class SavedReportController extends Controller
{
    /** Kullanıcının görebildiği favoriler (kendi + paylaşılan), yalnız yetkisi olan raporlar. */
    public static function visible(int $propertyId, int $userId): Collection
    {
        return DB::table('pms_saved_reports')->where('property_id', $propertyId)
            ->where(fn ($q) => $q->where('user_id', $userId)->orWhere('is_shared', true))
            ->orderBy('title')->get(['id', 'user_id', 'title', 'is_shared', 'dataset', 'filters'])
            ->filter(fn ($r) => isset(ReportCatalog::REPORTS[$r->dataset]) && Gate::allows('permission', ReportCatalog::permission(ReportCatalog::REPORTS[$r->dataset]['group'])))
            ->values();
    }

    public function store(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $data = $request->validate([
            'r' => ['required', 'string', Rule::in(array_keys(ReportCatalog::REPORTS))], 'title' => ['required', 'string', 'max:150'],
            'from' => ['nullable', 'string', 'max:20'], 'to' => ['nullable', 'string', 'max:20'], 'room_type' => ['nullable', 'integer'], 'user' => ['nullable', 'integer'],
        ], [], ['r' => __('pms.tasks.report'), 'title' => __('pms.saved.title_field'), 'room_type' => __('pms.reports.col.room_type'), 'user' => __('pms.moves.user')]);
        $report = ReportCatalog::REPORTS[$data['r']];
        abort_unless(Gate::allows('permission', ReportCatalog::permission($report['group'])), 403);
        $shared = $request->boolean('is_shared');
        if ($shared && ! Gate::allows('permission', 'reports.saved_share')) {
            return back()->with('error', __('pms.saved.err_share'));
        }
        $fixed = $request->boolean('fixed_dates');
        $filters = ['dates' => $fixed ? 'fixed' : 'relative'];
        $hasDate = array_intersect(['date', 'range'], $report['filters']) !== [];
        foreach (['from', 'to'] as $f) {
            if (! $hasDate || ($f === 'to' && ! in_array('range', $report['filters'], true))) {
                continue;
            }
            $date = BusinessDateInput::parse((string) ($data[$f] ?? ''), $bd);
            if ($date) {
                $filters[$f] = $fixed ? $date->toDateString() : (int) $bd->diffInDays($date, false);
            }
        }
        foreach (['room_type', 'user'] as $f) {
            if (in_array($f, $report['filters'], true) && ! empty($data[$f])) {
                $filters[$f] = (int) $data[$f];
            }
        }
        foreach (['unassigned', 'clean'] as $f) {
            if (in_array($f, $report['filters'], true) && $request->boolean($f)) {
                $filters[$f] = true;
            }
        }
        if (! empty($report['modes'])) {
            $filters['mode'] = ReportCatalog::mode($report, $request->input('mode'));
        }
        $id = DB::table('pms_saved_reports')->insertGetId(['property_id' => $p->id, 'user_id' => $request->user()->id, 'title' => $data['title'],
            'is_shared' => $shared, 'dataset' => $data['r'], 'filters' => json_encode($filters), 'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('reports.saved.run', $id)->with('status', __('pms.saved.saved', ['title' => $data['title']]));
    }

    /** Favoriyi açar: rapor ekranına süzgeçleriyle (göreli tarihler bugünün iş gününe göre) yönlendirir. */
    public function run(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $row = self::visible((int) $p->id, (int) $request->user()->id)->firstWhere('id', $id) ?? abort(404);
        $request->session()->reflash();   // kaydetme bilgisi rapor ekranında görünsün

        return redirect()->route('reports.index', self::query($row, $p->current_business_date->toImmutable()));
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $row = DB::table('pms_saved_reports')->where('property_id', $p->id)->where('id', $id)->first() ?? abort(404);
        $own = (int) $row->user_id === (int) $request->user()->id;
        if (! $own && ! ($row->is_shared && Gate::allows('permission', 'reports.saved_share'))) {
            return back()->with('error', __('pms.saved.err_delete'));
        }
        DeletedRows::record('saved_report', $id, $p->id, DB::table('pms_saved_reports')->where('id', $id));

        return redirect()->route('reports.index', ['r' => $row->dataset])->with('status', __('pms.saved.deleted', ['title' => $row->title]));
    }

    /** @return array<string, mixed> rapor ekranının sorgu parametreleri */
    public static function query(object $row, CarbonImmutable $bd): array
    {
        $f = json_decode((string) $row->filters, true) ?: [];
        $q = ['r' => $row->dataset, 'show' => 1, 'saved' => $row->id];
        foreach (['from', 'to'] as $k) {
            if (isset($f[$k])) {
                $q[$k] = ($f['dates'] ?? 'relative') === 'fixed' ? CarbonImmutable::parse($f[$k])->format('d.m.Y') : $bd->addDays((int) $f[$k])->format('d.m.Y');
            }
        }
        foreach (['room_type', 'user', 'unassigned', 'clean', 'mode'] as $k) {
            if (! empty($f[$k])) {
                $q[$k] = $f[$k] === true ? 1 : $f[$k];
            }
        }

        return $q;
    }
}
