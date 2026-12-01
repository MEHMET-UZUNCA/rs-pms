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

        return view('setup.fidelio-sync', [
            'settings' => $sync->settings($p->id), 'chunks' => $chunks,
            'next' => $sync->nextChunk($p->id, 'profiles'),
            'totals' => ['done' => $chunks->where('status', 'done')->count(), 'all' => $chunks->count(), 'read' => $chunks->sum('read'),
                'created' => $chunks->sum('created'), 'updated' => $chunks->sum('updated'), 'failed' => $chunks->sum('failed')],
            'imported' => DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(),
            'odbc' => in_array('odbc', \PDO::getAvailableDrivers(), true),
        ]);
    }

    public function save(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $data = $request->validate([
            'dsn' => ['nullable', 'string', 'max:500'], 'username' => ['nullable', 'string', 'max:100'], 'password' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'string', 'max:30', 'regex:/^\w*$/'], 'encoding' => ['required', Rule::in(['auto', 'UTF-8', 'Windows-1254'])],
            'every_minutes' => ['required', 'integer', 'between:1,1440'],
        ]);
        $sync->save(app(Property::class)->id, $data + ['auto' => $request->boolean('auto')], $request->user()?->id);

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
        $data = $request->validate(['from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m', 'after_or_equal:from']],
            [], ['from' => __('pms.fidelio_sync.from'), 'to' => __('pms.fidelio_sync.to')]);
        $n = $sync->plan(app(Property::class)->id, 'profiles', $data['from'], $data['to'], $request->boolean('undated'));

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.planned', ['count' => $n]));
    }

    /** Sıradaki dilimi hemen aktarır ya da seçilen dilimi tekrar dener. */
    public function run(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $p = app(Property::class);
        $id = (int) $request->input('chunk') ?: $sync->nextChunk($p->id, 'profiles')?->id;
        if (! $id) {
            return back()->withErrors(['plan' => __('pms.fidelio_sync.nothing')]);
        }
        $chunk = $sync->run($p->id, $id, $request->user()?->id);

        return $chunk->status === 'failed'
            ? back()->withErrors(['plan' => __('pms.fidelio_sync.chunk_failed', ['error' => $chunk->error])])
            : redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.chunk_done', ['read' => $chunk->read, 'created' => $chunk->created, 'updated' => $chunk->updated, 'failed' => $chunk->failed]));
    }
}
