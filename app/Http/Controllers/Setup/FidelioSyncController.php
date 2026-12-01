<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Ayarlar → Fidelio aktarımı: Fidelio veritabanına ODBC bağlantısı, aktarım planı (ay ay, her ay iki dilim), otomatik çalışma,
 * dilimlerin durumu, sıradakini aktar / tekrar dene. docs/06-fidelio-gecis.md §6.6.
 */
class FidelioSyncController extends Controller
{
    public function index(FidelioSyncService $sync): View
    {
        $p = app(Property::class);
        $chunks = DB::table('pms_fidelio_sync_chunks')->where('property_id', $p->id)->orderBy('entity')->orderBy('sort')->get();

        $total = fn ($set) => ['done' => $set->where('status', 'done')->count(), 'all' => $set->count(), 'read' => $set->sum('read'),
            'created' => $set->sum('created'), 'updated' => $set->sum('updated'), 'failed' => $set->sum('failed')];

        return view('setup.fidelio-sync', [
            'settings' => $sync->settings($p->id), 'chunks' => $chunks->groupBy('entity'),
            'next' => $sync->nextChunk($p->id),
            'totals' => collect(FidelioSyncService::ENTITIES)->mapWithKeys(fn ($e) => [$e => $total($chunks->where('entity', $e))])->all(),
            'imported' => ['profiles' => DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(),
                'reservations' => DB::table('pms_reservations')->where('property_id', $p->id)->where('legacy_system', 'fidelio')->count()],
            'businessDate' => $p->current_business_date,
            'odbc' => in_array('odbc', \PDO::getAvailableDrivers(), true),
        ]);
    }

    public function save(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $data = $request->validate([
            'dsn' => ['nullable', 'string', 'max:500'], 'username' => ['nullable', 'string', 'max:100'], 'password' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'string', 'max:30', 'regex:/^\w*$/'], 'encoding' => ['required', Rule::in(['auto', 'UTF-8', 'Windows-1254'])],
            'every_minutes' => ['required', 'integer', 'between:1,1440'],
            'balance_code' => ['required', 'string', 'max:10', Rule::exists('pms_transaction_codes', 'code')->where('property_id', app(Property::class)->id)],
        ]);
        $sync->save(app(Property::class)->id, $data + ['auto' => $request->boolean('auto'), 'with_cancelled' => $request->boolean('with_cancelled')], $request->user()?->id);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.saved'));
    }

    public function test(FidelioSyncService $sync): RedirectResponse
    {
        try {
            $count = $sync->source(app(Property::class)->id)->count('profiles');
        } catch (Throwable $e) {
            return back()->withErrors(['dsn' => __('pms.fidelio_sync.test_failed', ['error' => $e->getMessage()])]);
        }

        return back()->with('status', __('pms.fidelio_sync.test_ok', ['count' => number_format($count, 0, ',', '.')]));
    }

    public function plan(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $data = $request->validate(['entity' => ['required', Rule::in(FidelioSyncService::ENTITIES)],
            'from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m', 'after_or_equal:from']],
            [], ['from' => __('pms.fidelio_sync.from'), 'to' => __('pms.fidelio_sync.to')]);
        $n = $sync->plan(app(Property::class)->id, $data['entity'], $data['from'], $data['to'], $request->boolean('undated'));

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.planned', ['count' => $n]));
    }

    /** Sıradaki dilimi hemen aktarır ya da seçilen dilimi tekrar dener. */
    public function run(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $p = app(Property::class);
        $id = (int) $request->input('chunk') ?: $sync->nextChunk($p->id)?->id;
        if (! $id) {
            return back()->withErrors(['plan' => __('pms.fidelio_sync.nothing')]);
        }
        $chunk = $sync->run($p->id, $id, $request->user()?->id);

        return $chunk->status === 'failed'
            ? back()->withErrors(['plan' => __('pms.fidelio_sync.chunk_failed', ['error' => $chunk->error])])
            : redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.chunk_done', ['read' => $chunk->read, 'created' => $chunk->created, 'updated' => $chunk->updated, 'failed' => $chunk->failed]));
    }

    /** Tamamlanan dilimleri yeniden bekletir (geçişten önce son eşitleme). */
    public function reset(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $entity = $request->validate(['entity' => ['required', Rule::in(FidelioSyncService::ENTITIES)]])['entity'];
        $n = $sync->reset(app(Property::class)->id, $entity);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.reset_done', ['count' => $n]));
    }

    /** Geçiş gecesi: içerideki misafirlerin Fidelio açık bakiyeleri. */
    public function balances(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        try {
            $r = $sync->balances(app(Property::class)->id, $request->user()?->id);
        } catch (Throwable $e) {
            return back()->withErrors(['balances' => __('pms.fidelio_sync.balances_failed', ['error' => $e->getMessage()])]);
        }

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.balances_done', ['windows' => $r['windows'], 'posted' => $r['posted'],
            'fidelio' => number_format((float) $r['fidelio_balance'], 2, ',', '.'), 'imported' => number_format((float) $r['imported_balance'], 2, ',', '.'), 'failed' => $r['failed']]));
    }
}
