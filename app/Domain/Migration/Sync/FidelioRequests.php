<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Support\SafeError;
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
    public const KINDS = ['batch', 'trial', 'test', 'estimate', 'balances', 'live', 'components', 'daily', 'complete', 'folio'];

    /** Zamanlayıcı turunda istek işlemeye ayrılan süre (sn): sonrakiler bir sonraki dakikaya kalır */
    public const TURN_SECONDS = 45;

    public function __construct(private readonly FidelioSyncService $sync) {}

    /** Sırada bu kadar bekleyen istek çalıştırılmaz, "süresi doldu" olur (dakika; zamanlayıcı yokken birikenler sonradan koşmasın) */
    public const EXPIRE_MINUTES = 60;

    /** Açık isteğin tekil anahtarı (tür ve varlık başına bir açık istek) */
    public static function openKey(int $propertyId, string $kind, ?string $entity): string
    {
        return $propertyId.':'.$kind.':'.($entity ?? '-');
    }

    /**
     * İsteği sıraya koyar; aynı tür (ve varlık) zaten sıradaysa ya da çalışıyorsa onu döndürür (duplicate = true). Tekilliği benzersiz
     * anahtar sağlar (open_key): eşzamanlı tıklamalar yarışsa da ikinci açık satır olmaz (inceleme A6).
     */
    public function queue(int $propertyId, string $kind, ?string $entity, ?int $userId): object
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Bilinmeyen istek: '.$kind);
        }
        if ($kind === 'balances') {
            app(FidelioBalancesGate::class)->assertOpen($propertyId);   // geçiş gecesi değilse sıraya bile girmez
        }
        $key = self::openKey($propertyId, $kind, $entity);
        $added = DB::table('pms_fidelio_sync_requests')->insertOrIgnore(['property_id' => $propertyId, 'kind' => $kind, 'entity' => $entity,
            'user_id' => $userId, 'status' => 'queued', 'open_key' => $key, 'created_at' => now()]);

        return (object) ((array) DB::table('pms_fidelio_sync_requests')->where('open_key', $key)->first() + ['duplicate' => $added === 0]);
    }

    /** İsteği kapatır: sonuç yazılır, açık anahtar boşalır (aynı tür yeniden istenebilir). @param array<string, mixed> $values */
    private function finish(int $id, array $values): void
    {
        DB::table('pms_fidelio_sync_requests')->where('id', $id)->update($values + ['open_key' => null, 'finished_at' => now()]);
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
            ->update(['status' => 'failed', 'error' => MigrationNote::make('pms.fidelio_sync.request_lost'), 'open_key' => null, 'finished_at' => now()]);
        // Süresi dolan (zamanlayıcı yokken birikmiş) istek çalışmaz (inceleme A7)
        DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('status', 'queued')
            ->where('created_at', '<', now()->subMinutes(self::EXPIRE_MINUTES))
            ->update(['status' => 'expired', 'error' => MigrationNote::make('pms.fidelio_sync.request_expired', ['minutes' => self::EXPIRE_MINUTES]), 'open_key' => null, 'finished_at' => now()]);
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
        if ($r->status === 'queued') {   // yeni ya da sırada bekleyen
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
                    : ($code === null ? MigrationNote::make('pms.fidelio_sync.hard_limit', ['seconds' => FidelioSyncService::HARD_SECONDS]) : MigrationNote::make('pms.fidelio_sync.child_failed', ['code' => $code]));
                $this->finish((int) $r->id, ['status' => 'failed', 'error' => Str::limit($error, 490, '')]);
            } elseif ($now->status === 'running') {   // çocuk sonuç yazmadan çıktı
                $this->finish((int) $r->id, ['status' => 'failed', 'error' => MigrationNote::make('pms.fidelio_sync.request_lost')]);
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
                'test' => app(ConnectionCheck::class)->test($p),   // bağlantı denemesi (sürüm, Türkçe harf, 1000 profil süresi)
                'components' => app(ConnectionCheck::class)->components($p),   // Geçiş Merkezi: kurulacak bileşenler (CLI'de denetlenir)
                'estimate' => ['count' => $this->sync->estimate($p, (string) $r->entity)],
                'balances' => $this->balances($p, $user),
                'live' => $this->live($p, $user, $owner),
                'daily' => app(\App\Domain\Migration\Daily\FidelioDailyService::class)->run($p, $r->entity),   // entity: aralık ya da boş (docs/06 §6.9)
                'complete' => $this->complete($p, $user, $owner),   // tamamlama imleci: bir parti (docs/06 §6.10)
                'folio' => $this->folio($p, $user, $owner),         // folyo arşivi imleci: bir pencere (docs/06 §6.11)
            };
            // Hata anahtarının varlığı yeter: metni boş olsa da istek "bitti" sayılmaz, genel metin yazılır
            $failed = array_key_exists('error', $result) || isset($result['busy']);
            $error = trim((string) ($result['error'] ?? (isset($result['busy']) ? MigrationNote::make('pms.fidelio_sync.locked') : '')));
            if ($failed && $error === '') {
                $error = MigrationNote::make('pms.fidelio_sync.unknown_error', ['type' => $r->kind]);
            }
            $this->finish($id, ['status' => $failed ? 'failed' : 'done',
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'error' => $failed ? Str::limit($error, 490, '') : null]);
        } catch (Throwable $e) {
            $safe = SafeError::of($e);   // kişisel veri yok (inceleme A4)
            Log::warning('Fidelio isteği '.$r->kind.' hata verdi: '.$safe);
            $this->finish($id, ['status' => 'failed', 'error' => Str::limit($safe, 490, '')]);
        }

        return 0;
    }

    /** @return array<string, mixed> sırada beklerken koşul değişmiş olabilir (işaret geri alındı, rezervasyon aktarımı yeniden başladı) */
    private function balances(int $propertyId, ?int $userId): array
    {
        app(FidelioBalancesGate::class)->assertOpen($propertyId);

        return $this->sync->balances($propertyId, $userId);
    }

    /** @return array<string, mixed> */
    private function batch(int $propertyId, string $entity, ?int $userId, string $owner): array
    {
        $this->sync->requireOrder($propertyId, $entity);   // sırada beklerken önceki varlık yeniden başlatılmış olabilir
        $c = $this->sync->runBatch($propertyId, $entity, $userId, $owner);
        if (! $c) {
            return ['busy' => 1];
        }

        return ['rows' => (int) $c->last_rows, 'created' => (int) $c->created, 'updated' => (int) $c->updated, 'seconds' => round(((int) $c->last_duration_ms) / 1000, 1)]
            + ((int) $c->failures_in_row > 0 ? ['error' => (string) $c->last_error] : []);
    }

    /** @return array<string, mixed> */
    private function complete(int $propertyId, ?int $userId, string $owner): array
    {
        $s = app(FidelioCompletion::class)->runBatch($propertyId, $userId, $owner);
        if ($s === null) {
            return ['busy' => 1];
        }

        return ['rows' => (int) $s['last_rows'], 'processed' => (int) $s['processed'], 'filled' => (int) $s['filled'], 'phase' => (string) $s['phase'], 'status' => $s['status']]
            + ((int) $s['failures'] > 0 ? ['error' => (string) $s['last_error']] : []);
    }

    /** @return array<string, mixed> */
    private function folio(int $propertyId, ?int $userId, string $owner): array
    {
        $s = app(FidelioFolioArchive::class)->runBatch($propertyId, $userId, $owner);
        if ($s === null) {
            return ['busy' => 1];
        }

        return ['rows' => (int) ($s['run_rows'] ?? $s['last_rows']), 'postings' => (int) $s['postings'], 'revenue' => (int) $s['revenue'], 'phase' => (string) $s['phase'], 'status' => $s['status']]
            + (! empty($s['yielded']) ? ['yielded' => true] : [])
            + ((int) $s['failures'] > 0 || $s['status'] === 'paused' && $s['last_error'] ? ['error' => (string) $s['last_error']] : []);
    }

    /** @return array<string, mixed> */
    private function live(int $propertyId, ?int $userId, string $owner): array
    {
        if (! MigrationSettings::for($propertyId)->shadow()) {
            return ['error' => MigrationNote::make('pms.migration.err_mode')];
        }

        return app(LiveSyncService::class)->run($propertyId, $userId, $owner);
    }
}
