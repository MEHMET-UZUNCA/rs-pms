<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Ayarlar → Fidelio aktarımı: Fidelio veritabanına ODBC bağlantısı ve varlık başına parti aktarımı (yeniden eskiye): durum, ulaşılan
 * en eski tarih, sayaçlar, son parti, hız ve tahmini bitiş; başlat / duraklat / tekrar dene / en yeniden başlat / şimdi bir parti;
 * parti büyüklüğü, aralık, en eski tarih, sessiz pencere. docs/06-fidelio-gecis.md §6.6.
 */
class FidelioSyncController extends Controller
{
    public const ACTIONS = ['start', 'pause', 'resume', 'restart', 'run', 'estimate', 'catchup', 'skip_in_house'];

    public const MASTER = ['auto_on', 'auto_off', 'pause_all'];

    public function index(FidelioSyncService $sync): View
    {
        $p = app(Property::class);

        return view('setup.fidelio-sync', [
            'settings' => $sync->settings($p->id),
            'cursors' => $sync->cursors($p->id)->map(fn ($c) => (object) ['c' => $c, 'progress' => FidelioSyncService::progress($c),
                'details' => json_decode((string) $c->details, true) ?: []]),
            'imported' => ['profiles' => DB::table('pms_profiles')->where('property_id', $p->id)->where('legacy_system', 'fidelio')->count(),
                'reservations' => DB::table('pms_reservations')->where('property_id', $p->id)->where('legacy_system', 'fidelio')->count()],
            'detailCounts' => self::detailCounts($p->id),
            'odbc' => in_array('odbc', \PDO::getAvailableDrivers(), true),
            'shadow' => MigrationSettings::for($p->id)->shadow(),
            // Tekil anahtar göçünde ayrılan tekrar profiller (silinmedi, birleştirilmedi): personel birleştirene dek uyarı
            'duplicates' => collect(json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'legacy_duplicate_profiles')->value('value'), true)['duplicates'] ?? [])
                ->filter(fn ($d) => (int) $d['property_id'] === $p->id && DB::table('pms_profiles')->whereIn('id', $d['detached'])->whereNull('merged_into_id')->exists())->values()->all(),
        ]);
    }

    /**
     * Aktarılan profillerin alt sayıları (ekranda): bağlar, üyelik kartları, kimlik belgeleri, Fidelio konaklama özeti.
     *
     * @return array<string, int>
     */
    public static function detailCounts(int $propertyId): array
    {
        $ids = fn () => DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_system', 'fidelio')->select('id');

        return [
            'links' => DB::table('pms_profile_relations')->whereIn('profile_id', $ids())->count(),
            'cards' => DB::table('pms_profile_memberships')->whereIn('profile_id', $ids())->count(),
            'documents' => DB::table('pms_profile_identities')->whereIn('profile_id', $ids())->count(),
            'stats' => DB::table('pms_profile_stats')->whereIn('profile_id', $ids())->count(),
        ];
    }

    public function save(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $data = $request->validate([
            'dsn' => ['nullable', 'string', 'max:500'], 'username' => ['nullable', 'string', 'max:100'], 'password' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'string', 'max:30', 'regex:/^\w*$/'], 'encoding' => ['required', Rule::in(['auto', 'UTF-8', 'Windows-1254'])],
            'balance_code' => ['required', 'string', 'max:10', Rule::exists('pms_transaction_codes', 'code')->where('property_id', app(Property::class)->id)],
        ], [], ['dsn' => __('pms.fidelio_sync.dsn'), 'schema' => __('pms.fidelio_sync.schema'), 'balance_code' => __('pms.fidelio_sync.balance_code')]);
        $sync->save(app(Property::class)->id, $data + ['auto' => $request->boolean('auto'), 'with_cancelled' => $request->boolean('with_cancelled')], $request->user()?->id);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.saved'));
    }

    /** Hafif bağlantı denemesi: bağlanır, tek satır okur; sayım yapmaz (toplam yalnız *Toplamı say* ile). */
    public function test(FidelioSyncService $sync): RedirectResponse
    {
        try {
            $probe = $sync->ping(app(Property::class)->id);
        } catch (Throwable $e) {
            return back()->withErrors(['dsn' => __('pms.fidelio_sync.test_failed', ['error' => $e->getMessage()])]);
        }
        // Türkçe karakterler gidip geldi mi (NLS_LANG): bozuksa bağlantı çalışsa da uyarı
        $expected = OdbcFidelioSource::TR_PROBE;
        $got = (string) ($probe['TR'] ?? '');
        $cs = (string) ($probe['CS'] ?? '?');
        if ($got !== $expected) {
            return back()->withErrors(['dsn' => __('pms.fidelio_sync.charset_bad', ['got' => $got, 'expected' => $expected, 'cs' => $cs])]);
        }

        return back()->with('status', __('pms.fidelio_sync.test_ok').' '.__('pms.fidelio_sync.charset_ok', ['got' => $got, 'cs' => $cs]));
    }

    /** Deneme partisi: ilk 100 profil okunur, sonuç gösterilir, hiçbir şey yazılmaz (FidelioSyncService::trial). */
    public function trial(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        try {
            $result = $sync->trial(app(Property::class)->id, $request->user()?->id);
        } catch (Throwable $e) {
            return back()->withErrors(['dsn' => __('pms.fidelio_sync.test_failed', ['error' => $e->getMessage()])]);
        }
        if ($result['busy'] ?? false) {
            return back()->withErrors(['dsn' => __('pms.fidelio_sync.trial_busy')]);
        }

        return back()->with('fidelio_trial', $result);
    }

    /** Varlığın ayarları: uyarlanır parti (başlangıç, adım, alt / üst sınır, hedef süre), yavaş parti sınırı, aralık, en eski tarih, saat penceresi. */
    public function entity(Request $request, FidelioSyncService $sync, string $entity): RedirectResponse
    {
        abort_unless(in_array($entity, FidelioSyncService::ENTITIES, true), 404);
        $min = FidelioSyncService::MIN_BATCH;
        $max = FidelioSyncService::MAX_BATCH;
        $data = $request->validate([
            'min_batch' => ['required', 'integer', "between:{$min},{$max}"],
            'max_batch' => ['required', 'integer', "between:{$min},{$max}", 'gte:min_batch'],
            'start_batch' => ['required', 'integer', 'gte:min_batch', 'lte:max_batch'],
            'step' => ['required', 'integer', 'between:1,1000'],
            'target_seconds' => ['required', 'integer', 'between:2,600'],
            'slow_seconds' => ['required', 'integer', 'between:5,3600', 'gt:target_seconds'],
            'every_minutes' => ['required', 'integer', 'between:1,1440'],
            'min_every_minutes' => ['required', 'integer', 'between:1,1440', 'lte:every_minutes'],
            'stop_at' => ['nullable', 'date_format:Y-m-d'],
            'strategy' => ['required', Rule::in(FidelioSyncService::STRATEGIES)],
            'start_id' => ['nullable', 'regex:/^\d{1,18}$/'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'span' => ['required', 'integer', 'between:'.FidelioSyncService::MIN_SPAN.','.FidelioSyncService::MAX_SPAN],
            'window_days' => ['required', 'integer', 'between:'.FidelioSyncService::MIN_DAYS.','.FidelioSyncService::MAX_DAYS],
            'in_house_days' => ['nullable', 'integer', 'between:0,3650'],
            'quiet_from' => ['nullable', 'date_format:H:i', 'required_with:quiet_to'], 'quiet_to' => ['nullable', 'date_format:H:i', 'required_with:quiet_from'],
        ], [], collect(['min_batch', 'max_batch', 'start_batch', 'step', 'target_seconds', 'slow_seconds', 'every_minutes', 'min_every_minutes', 'stop_at', 'strategy', 'start_id', 'start_date', 'span', 'window_days', 'in_house_days'])
            ->mapWithKeys(fn ($f) => [$f => __('pms.fidelio_sync.'.$f)])->all() + ['quiet_from' => __('pms.fidelio_sync.quiet_window'), 'quiet_to' => __('pms.fidelio_sync.quiet_window')]);
        $sync->configure(app(Property::class)->id, $entity, $data + ['adaptive' => $request->boolean('adaptive')], $request->user()?->id);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.entity_saved', ['entity' => __('pms.fidelio_sync.entities.'.$entity)]));
    }

    /** Ana anahtarlar: otomatik aktarım aç / kapat, tümünü duraklat. */
    public function master(Request $request, FidelioSyncService $sync, string $action): RedirectResponse
    {
        $sync->master(app(Property::class)->id, $action, $request->user()?->id);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.done_'.$action));
    }

    /** Başlat / duraklat / tekrar dene / en yeniden başlat / şimdi bir parti / toplamı say. */
    public function control(Request $request, FidelioSyncService $sync, string $entity, string $action): RedirectResponse
    {
        abort_unless(in_array($entity, FidelioSyncService::ENTITIES, true), 404);
        $p = app(Property::class);
        $name = __('pms.fidelio_sync.entities.'.$entity);
        try {
            if ($action === 'estimate') {
                return back()->with('status', __('pms.fidelio_sync.estimated', ['entity' => $name, 'count' => number_format($sync->estimate($p->id, $entity), 0, ',', '.')]));
            }
            if ($action !== 'run') {
                $sync->control($p->id, $entity, $action, $request->user()?->id);

                return back()->with('status', __('pms.fidelio_sync.done_'.$action, ['entity' => $name]));
            }
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        } catch (Throwable $e) {
            return back()->withErrors(['sync' => __('pms.fidelio_sync.test_failed', ['error' => $e->getMessage()])]);
        }
        $c = $sync->runIsolated($p->id, $entity, $request->user()?->id);
        if (! $c) {
            return back()->withErrors(['sync' => __('pms.fidelio_sync.locked')]);
        }

        return $c->failures_in_row > 0
            ? back()->withErrors(['sync' => __('pms.fidelio_sync.batch_failed', ['entity' => $name, 'error' => $c->last_error])])
            : back()->with('status', __('pms.fidelio_sync.batch_done', ['entity' => $name, 'rows' => (int) $c->last_rows, 'created' => (int) $c->created,
                'updated' => (int) $c->updated, 'seconds' => round(((int) $c->last_duration_ms) / 1000, 1)]));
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
