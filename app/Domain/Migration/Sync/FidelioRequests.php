<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fidelio işlem istekleri (docs/06 §6.6, inceleme Y2 / Y4 / Y5 / eski 11). Web isteği Fidelio okumaz, süreç başlatmaz: yalnız istek kaydı
 * bırakır (queue). Dakikalık zamanlayıcı (pms:fidelio-sync, CLI) sıradaki istekleri kilit altında, her birini kendi PHP sürecinde
 * (pms:fidelio-request) kesin süre sınırıyla çalıştırır. Çocuk süreç kilidi sahip anahtarıyla devralır. Sıfırdan farklı her çıkış (çökme,
 * sinyal, süre aşımı) isteğin hatasıdır; partide imlece de hata yazılır (sayaç, yarıya, üçte duraklama).
 */
class FidelioRequests
{
    public const KINDS = ['batch', 'trial', 'test', 'estimate', 'balances', 'live', 'daily'];

    /** Zamanlayıcı turunda istek işlemeye ayrılan süre (sn): sonrakiler bir sonraki dakikaya kalır */
    public const TURN_SECONDS = 45;

    public function __construct(private readonly FidelioSyncService $sync) {}

    /** İsteği sıraya koyar; aynı tür (ve varlık) zaten sıradaysa ya da çalışıyorsa onu döndürür (duplicate = true). */
    public function queue(int $propertyId, string $kind, ?string $entity, ?int $userId): object
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Bilinmeyen istek: '.$kind);
        }
        $open = DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('kind', $kind)
            ->where(fn ($q) => $entity === null ? $q->whereNull('entity') : $q->where('entity', $entity))
            ->whereIn('status', ['queued', 'running'])->orderBy('id')->first();
        if ($open) {
            return (object) ((array) $open + ['duplicate' => true]);
        }
        $id = DB::table('pms_fidelio_sync_requests')->insertGetId(['property_id' => $propertyId, 'kind' => $kind, 'entity' => $entity,
            'user_id' => $userId, 'status' => 'queued', 'created_at' => now()]);

        return (object) ((array) DB::table('pms_fidelio_sync_requests')->find($id) + ['duplicate' => false]);
    }

    /** @return Collection<int, object> ekran için son istekler */
    public function recent(int $propertyId, int $limit = 10): Collection
    {
        return DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->orderByDesc('id')->limit($limit)->get();
    }

    /** Türün son biten isteği (ekranda sonuç) */
    public function lastFinished(int $propertyId, string $kind): ?object
    {
        return DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('kind', $kind)->whereIn('status', ['done', 'failed'])
            ->orderByDesc('id')->first();
    }

    /** Zamanlayıcıdan (CLI): yarıda kalmışları kapatır, sıradakileri tur süresince sırayla çalıştırır. @return int çalıştırılan */
    public function process(int $propertyId): int
    {
        DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('status', 'running')
            ->where('started_at', '<', now()->subSeconds(FidelioSyncService::LOCK_SECONDS))
            ->update(['status' => 'failed', 'error' => __('pms.fidelio_sync.request_lost'), 'finished_at' => now()]);
        $started = time();
        $n = 0;
        while (time() - $started < self::TURN_SECONDS) {
            $next = DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('status', 'queued')->orderBy('id')->first();
            if (! $next || ! $this->run($next)) {
                break;   // sıra boş ya da kilit başkasında (parti / eşitleme sürüyor): sonraki dakika
            }
            $n++;
        }

        return $n;
    }

    /** CLI'den hemen (sıraya koyup) çalıştır: --balances, zamanlayıcının canlı eşitlemesi. Kilit alınamazsa istek sırada kalır. */
    public function runNow(int $propertyId, string $kind, ?string $entity = null, ?int $userId = null): object
    {
        $r = $this->queue($propertyId, $kind, $entity, $userId);
        if ($r->status === 'queued') {
            $this->run(DB::table('pms_fidelio_sync_requests')->find($r->id));
        }

        return DB::table('pms_fidelio_sync_requests')->find($r->id);
    }

    /** Kilidi alır, isteği ayrı süreçte çalıştırır. Kilit alınamazsa false (istek sırada kalır). */
    private function run(object $r): bool
    {
        $lock = Cache::lock(FidelioSyncService::lockKey((int) $r->property_id), FidelioSyncService::LOCK_SECONDS);
        if (! $lock->get()) {
            return false;
        }
        try {
            if (DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->where('status', 'queued')
                ->update(['status' => 'running', 'started_at' => now()]) === 0) {
                return true;   // başka tur aldı
            }
            $code = (FidelioSyncService::$isolate ?? ! app()->runningUnitTests())
                ? $this->sync->child(['pms:fidelio-request', (string) $r->id, '--owner='.$lock->owner()])
                : $this->execute((int) $r->id, $lock->owner());
            $now = DB::table('pms_fidelio_sync_requests')->find($r->id);
            if ($code !== 0) {
                $error = $r->kind === 'batch' && $r->entity
                    ? $this->sync->childFailed((int) $r->property_id, (string) $r->entity, $code)
                    : ($code === null ? __('pms.fidelio_sync.hard_limit', ['seconds' => FidelioSyncService::HARD_SECONDS]) : __('pms.fidelio_sync.child_failed', ['code' => $code]));
                DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->update(['status' => 'failed', 'error' => Str::limit($error, 490, ''), 'finished_at' => now()]);
            } elseif ($now->status === 'running') {   // çocuk sonuç yazmadan çıktı
                DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->update(['status' => 'failed', 'error' => __('pms.fidelio_sync.request_lost'), 'finished_at' => now()]);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * İsteğin işi (ayrı süreçte; $owner üst sürecin kilidi). Sonuç ve durum isteğe yazılır; iş hatası isteğin "hata"sıdır, süreç 0 ile biter.
     *
     * @return int süreç çıkış kodu
     */
    public function execute(int $id, string $owner): int
    {
        $r = DB::table('pms_fidelio_sync_requests')->find($id);
        if (! $r) {
            return 1;
        }
        $p = (int) $r->property_id;
        $user = $r->user_id !== null ? (int) $r->user_id : null;
        try {
            $result = match ($r->kind) {
                'batch' => $this->batch($p, (string) $r->entity, $user, $owner),
                'trial' => $this->sync->trial($p, $user, $owner),
                'test' => $this->test($p),
                'estimate' => ['count' => $this->sync->estimate($p, (string) $r->entity)],
                'balances' => $this->sync->balances($p, $user),
                'live' => $this->live($p, $user, $owner),
                'daily' => app(\App\Domain\Migration\Daily\FidelioDailyService::class)->run($p, $r->entity),   // entity: aralık ya da boş (docs/06 §6.9)
            };
            $error = $result['error'] ?? (isset($result['busy']) ? __('pms.fidelio_sync.locked') : null);
            DB::table('pms_fidelio_sync_requests')->where('id', $id)->update(['status' => $error ? 'failed' : 'done',
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'error' => $error ? Str::limit((string) $error, 490, '') : null, 'finished_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('Fidelio isteği '.$r->kind.' hata verdi: '.$e->getMessage());
            DB::table('pms_fidelio_sync_requests')->where('id', $id)->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490, ''), 'finished_at' => now()]);
        }

        return 0;
    }

    /** @return array<string, mixed> */
    private function batch(int $propertyId, string $entity, ?int $userId, string $owner): array
    {
        $c = $this->sync->runBatch($propertyId, $entity, $userId, $owner);
        if (! $c) {
            return ['busy' => 1];
        }

        return ['rows' => (int) $c->last_rows, 'created' => (int) $c->created, 'updated' => (int) $c->updated, 'seconds' => round(((int) $c->last_duration_ms) / 1000, 1)]
            + ((int) $c->failures_in_row > 0 ? ['error' => (string) $c->last_error] : []);
    }

    /** Bağlantı denemesi ve Türkçe karakter gidiş-dönüşü (NLS_LANG). @return array<string, mixed> */
    private function test(int $propertyId): array
    {
        $probe = $this->sync->ping($propertyId);
        $got = (string) ($probe['TR'] ?? '');
        $cs = (string) ($probe['CS'] ?? '?');
        if ($got !== OdbcFidelioSource::TR_PROBE) {
            return ['error' => __('pms.fidelio_sync.charset_bad', ['got' => $got, 'expected' => OdbcFidelioSource::TR_PROBE, 'cs' => $cs])];
        }

        return ['message' => __('pms.fidelio_sync.test_ok').' '.__('pms.fidelio_sync.charset_ok', ['got' => $got, 'cs' => $cs])];
    }

    /** @return array<string, mixed> */
    private function live(int $propertyId, ?int $userId, string $owner): array
    {
        if (! MigrationSettings::for($propertyId)->shadow()) {
            return ['error' => __('pms.migration.err_mode')];
        }

        return app(LiveSyncService::class)->run($propertyId, $userId, $owner);
    }
}
