<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\LegacyGapRecorder;
use App\Domain\Migration\LegacyRawRecordView;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ReportController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ayarlar → Fidelio aktarımı → Veri farkı (docs/06 §6.8): Fidelio'da dolu olup RS PMS'te alana yazılmayan kolonlar ve değer kayıpları.
 * Doluluk oranı, tür, en uzun değer, örnekler, "Alan açılsın mı?" kararı, CSV. Kişisel veri olabilecek kolonun örneği (LegacyGapRecorder::personal)
 * ana tabloda, üstteki grupta ve CSV'de gösterilmez (yalnız gösterim; saklanan veri değişmez).
 */
class LegacyGapController extends Controller
{
    public const DECISIONS = ['open', 'ignore'];

    public function index(Request $request): View
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(LegacyGapRecorder::KINDS)], 'show' => ['nullable', Rule::in(['all', 'open'])]],
            [], ['kind' => __('pms.fidelio_gaps.kind'), 'show' => __('pms.fidelio_gaps.show')]);

        $p = app(Property::class)->id;

        return view('setup.fidelio-gaps', ['gaps' => self::rows($p, $data['kind'] ?? null, $data['show'] ?? null), 'unused' => self::unused($p),
            'kind' => $data['kind'] ?? null, 'show' => $data['show'] ?? null, 'orphans' => LegacyRawRecordView::orphans($p)]);
    }

    /** Kimliksiz satır ("bos:" anahtarı): "Fidelio kaydı" ekranında, satırın bütün kolonlarıyla (salt okunur). */
    public function orphan(string $entity, string $key): View
    {
        $records = LegacyRawRecordView::orphan(app(Property::class)->id, $entity, $key);
        abort_if($records === null, 404);

        return view('legacy-record', ['records' => $records, 'back' => route('setup.fidelio-sync.gaps'),
            'label' => __('pms.fidelio_gaps.orphan_label', ['entity' => __('pms.legacy_record.entities.'.$entity), 'key' => $key])]);
    }

    public function export(): StreamedResponse
    {
        $rows = self::rows(app(Property::class)->id, null, 'all');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}");
            fputcsv($out, ['entity', 'view', 'column', 'kind', 'non_empty', 'seen', 'fill_pct', 'max_length', 'examples', 'decision', 'first_seen_at', 'last_seen_at'], ';', '"', '');
            $cell = fn ($v) => ReportController::safeCell((string) $v);   // Fidelio serbest metni: formül enjeksiyonu (= + - @)
            foreach ($rows as $r) {
                fputcsv($out, [$r->entity, $r->view_name, $cell($r->column_name), $r->kind, $r->non_empty, $r->seen, $r->fill, $r->max_length,
                    $r->private ? __('pms.fidelio_gaps.unused_private') : $cell(implode(' | ', $r->examples)), $r->decision, $r->first_seen_at, $r->last_seen_at], ';', '"', '');
            }
            fclose($out);
        }, 'fidelio-veri-farki-'.now()->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function decide(Request $request, int $gap): RedirectResponse
    {
        $data = $request->validate(['decision' => ['nullable', Rule::in(self::DECISIONS)]], [], ['decision' => __('pms.fidelio_gaps.decision')]);
        DB::table('pms_legacy_field_gaps')->where('property_id', app(Property::class)->id)->where('id', $gap)->update(['decision' => $data['decision'] ?? null]);

        return back()->with('status', __('pms.fidelio_gaps.saved'));
    }

    /**
     * Raporun üstündeki grup: "Fidelio'da dolu, RS PMS'te kullanılmıyor" (tür unmapped), kolon başına kaç kayıtta dolu. Karar süzgeci uygulanmaz
     * (bütün resim). Kişisel veri olabilecek kolonda (LegacyGapRecorder::personal) örnek boşaltılır, `private` işaretlenir.
     *
     * @return Collection<int, object>
     */
    public static function unused(int $propertyId): Collection
    {
        return self::rows($propertyId, 'unmapped', 'all');
    }

    /**
     * Rapor satırları: doluluk = farklı kayıt sayısı / görülen kayıt (aynı view). Karar "gerek yok" olanlar "all" dışında gizlenir;
     * "open" yalnız "alan açılsın" denenleri gösterir. Kişisel veri olabilecek kolonda örnek boşaltılır, `private` işaretlenir (ekran ve CSV).
     *
     * @return Collection<int, object>
     */
    public static function rows(int $propertyId, ?string $kind, ?string $show): Collection
    {
        $all = DB::table('pms_legacy_field_gaps')->where('property_id', $propertyId)->get();
        $seen = $all->where('kind', 'seen')->mapWithKeys(fn ($r) => [$r->view_name => (int) $r->non_empty]);

        return $all->whereIn('kind', LegacyGapRecorder::KINDS)
            ->when($kind, fn ($c) => $c->where('kind', $kind))
            ->when($show === null, fn ($c) => $c->where('decision', '!==', 'ignore'))
            ->when($show === 'open', fn ($c) => $c->where('decision', 'open'))
            ->filter(fn ($r) => (int) $r->non_empty > 0 || str_starts_with($r->kind, 'schema_'))
            ->map(function ($r) use ($seen) {
                $r->seen = $seen[$r->view_name] ?? 0;
                $r->fill = $r->seen > 0 ? round(100 * min((int) $r->non_empty, $r->seen) / $r->seen, 1) : null;
                $r->private = LegacyGapRecorder::personal((string) $r->column_name);
                $r->examples = $r->private ? [] : (array) json_decode((string) $r->examples, true);

                return $r;
            })
            ->sortBy([['entity', 'asc'], [fn ($a, $b) => $b->non_empty <=> $a->non_empty]])->values();
    }
}
