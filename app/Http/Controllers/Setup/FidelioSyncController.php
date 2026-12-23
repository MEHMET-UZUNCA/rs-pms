<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NotedException;
use App\Domain\Migration\Sync\FidelioBalancesGate;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Fidelio aktarımı: Fidelio veritabanına ODBC bağlantısı ve varlık başına parti aktarımı (yeniden eskiye): durum, ulaşılan
 * en eski tarih, sayaçlar, son parti, hız ve tahmini bitiş; başlat / duraklat / tekrar dene / en yeniden başlat / şimdi bir parti;
 * parti büyüklüğü, aralık, en eski tarih, sessiz pencere. docs/06-fidelio-gecis.md §6.6.
 */
class FidelioSyncController extends Controller
{
    public const ACTIONS = ['start', 'pause', 'resume', 'restart', 'run', 'estimate', 'catchup', 'skip_in_house'];

    public const MASTER = ['auto_on', 'auto_off', 'pause_all'];

    public function index(FidelioSyncService $sync, FidelioRequests $requests): View
    {
        $p = app(Property::class);
        $settings = $sync->settings($p->id);
        $trial = $requests->lastFinished($p->id, 'trial');

        return view('setup.fidelio-sync', [
            'settings' => $settings,
            // İstekler (sırada / çalışıyor / sonuç) ve zamanlayıcı nabzı: yoksa istekler sırada bekler
            'requests' => $requests->recent($p->id),
            'missingCodes' => \App\Domain\Migration\LegacyMissingCodes::pending($p->id),
            'trial' => $trial && $trial->status === 'done' ? (array) json_decode((string) $trial->result, true) : null,
            'heartbeat' => $settings['heartbeat_at'] && Carbon::parse($settings['heartbeat_at'])->gt(now()->subMinutes(FidelioSyncService::HEARTBEAT_MINUTES)),
            'cursors' => $sync->cursors($p->id)->map(fn ($c) => (object) ['c' => $c, 'progress' => FidelioSyncService::progress($c), 'batches' => $sync->recentBatches($p->id, $c->entity),
                'details' => json_decode((string) $c->details, true) ?: [], 'blocked' => $sync->blockedBy($p->id, $c->entity) !== null]),
            'imported' => ['profiles' => DB::table('pms_profiles')->where('property_id', $p->id)->where('legacy_system', 'fidelio')->count(),
                'reservations' => DB::table('pms_reservations')->where('property_id', $p->id)->where('legacy_system', 'fidelio')->count()],
            'detailCounts' => self::detailCounts($p->id),
            'completion' => app(FidelioCompletion::class)->state($p->id),
            'completionProgress' => app(FidelioCompletion::class)->progress($p->id),
            'folio' => app(FidelioFolioArchive::class)->state($p->id),
            'folioProgress' => app(FidelioFolioArchive::class)->progress($p->id),
            'folioBlocker' => app(FidelioFolioArchive::class)->blocker($p->id),
            'balancesBlocker' => app(FidelioBalancesGate::class)->message($p->id),   // yalnız geçiş gecesi açık (docs/28 §28.8)
            // ODBC seçiliyse CLI'nin son bileşen denetimine göre (web sürecinin PHP'sine bakılmaz)
            'odbc' => ($settings['driver'] ?? 'jdbc') !== 'odbc' || (app(\App\Domain\Migration\Sync\Connection\ConnectionCheck::class)->lastRows($p->id)['odbc']['state'] ?? 'ok') !== 'missing',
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
            // Bağlantı alanları Bağlantı sekmesinde (FidelioConnectionController); burada gönderilirse yine kaydedilir
            'dsn' => ['sometimes', 'nullable', 'string', 'max:500'], 'username' => ['sometimes', 'nullable', 'string', 'max:100'], 'password' => ['nullable', 'string', 'max:200'],
            'schema' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\w*$/'], 'encoding' => ['sometimes', 'required', Rule::in(['auto', 'UTF-8', 'Windows-1254'])],
            'balance_code' => ['required', 'string', 'max:10', Rule::exists('pms_transaction_codes', 'code')->where('property_id', app(Property::class)->id)],
        ], [], ['dsn' => __('pms.fidelio_sync.dsn'), 'schema' => __('pms.fidelio_sync.schema'), 'balance_code' => __('pms.fidelio_sync.balance_code')]);
        $sync->save(app(Property::class)->id, $data + ['auto' => $request->boolean('auto'), 'with_cancelled' => $request->boolean('with_cancelled')], $request->user()?->id);

        return redirect()->route('setup.fidelio-sync')->with('status', __('pms.fidelio_sync.saved'));
    }

    /** Bağlantı denemesi (Türkçe karakter gidiş-dönüşü dahil): sıraya girer, zamanlayıcı ayrı süreçte çalıştırır (Y2). */
    public function test(Request $request, FidelioRequests $requests): RedirectResponse
    {
        return $this->queued($requests->queue(app(Property::class)->id, 'test', null, $request->user()?->id));
    }

    /** Deneme partisi: en yeni 100 profil okunur, sonuç gösterilir, hiçbir şey yazılmaz (FidelioSyncService::trial); sıraya girer. */
    public function trial(Request $request, FidelioRequests $requests): RedirectResponse
    {
        return $this->queued($requests->queue(app(Property::class)->id, 'trial', null, $request->user()?->id));
    }

    /** Web isteği Fidelio okumaz, süreç başlatmaz: istek kaydı bırakır (docs/06 §6.6). */
    private function queued(object $r): RedirectResponse
    {
        return back()->with('status', __($r->duplicate ? 'pms.fidelio_sync.already_queued' : 'pms.fidelio_sync.queued'));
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
        if (in_array($action, ['estimate', 'run'], true)) {   // Fidelio'yu okur: sıraya girer
            if ($action === 'run' && $sync->blockedBy($p->id, $entity) !== null) {
                return back()->withErrors(['sync' => __('pms.fidelio_sync.order_'.$entity)]);
            }

            return $this->queued(app(FidelioRequests::class)->queue($p->id, $action === 'run' ? 'batch' : 'estimate', $entity, $request->user()?->id));
        }
        try {
            $sync->control($p->id, $entity, $action, $request->user()?->id);

            return back()->with('status', __('pms.fidelio_sync.done_'.$action, ['entity' => $name]));
        } catch (\InvalidArgumentException|NotedException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }
    }

    /** Tamamlama imleci: başlat / duraklat / sürdür / baştan (partileri zamanlayıcı çalıştırır). */
    public function completion(Request $request, FidelioCompletion $completion, string $action): RedirectResponse
    {
        $completion->control(app(Property::class)->id, $action, $request->user()?->id);

        return back()->with('status', __('pms.fidelio_completion.done_'.$action));
    }

    /** Folyo arşivi imleci: başlat / duraklat / sürdür / baştan (pencereleri zamanlayıcı çalıştırır; docs/06 §6.11). */
    public function folio(Request $request, FidelioFolioArchive $archive, string $action): RedirectResponse
    {
        try {
            $archive->control(app(Property::class)->id, $action, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['folio' => $e->getMessage()]);
        }

        return back()->with('status', __('pms.fidelio_folio.done_'.$action));
    }

    /** Geçiş gecesi: içerideki misafirlerin Fidelio açık bakiyeleri. */
    public function balances(Request $request, FidelioRequests $requests, FidelioBalancesGate $gate): RedirectResponse
    {
        if ($why = $gate->message(app(Property::class)->id)) {
            return back()->withErrors(['sync' => $why]);
        }

        return $this->queued($requests->queue(app(Property::class)->id, 'balances', null, $request->user()?->id));
    }
}
