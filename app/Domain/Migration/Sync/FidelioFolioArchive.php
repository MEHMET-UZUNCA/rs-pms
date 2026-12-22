<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\LegacyFolio;
use App\Support\SafeError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Folyo arşivi imleci (docs/06 §6.11): Fidelio'nun bütün folyo hareketlerini (PRO_ISV_POSTINGS) ve gece başına gelirini
 * (PRO_ISV_RESERVATIONREVENUE) salt okunur arşiv tablolarına (LegacyFolio) yazar. RS PMS folyosuna, defterine, gün sonuna, Logo'ya karışmaz;
 * açık bakiye devri (balances) ve aktarım imleçleri ayrı kalır.
 *
 * Aşamalar sırayla: postings (POSTING_ID), revenue (RESERVATION_ID), revenue_fa (rezervasyonsuz hesap, FA_ID). Her aşama kimlik
 * pencereleriyle en büyükten küçüğe iner (yalnız SELECT, ROWNUM tavanlı; §6.6 sınır koruması). Pencere dolu dönerse bir sonraki üst sınır
 * okunan en küçük kimliktir (pencerenin kalanı yeniden okunur), değilse pencerenin altı; boş pencerede genişlik ikiye katlanır, dolu
 * pencerede yarıya iner. Konum pms_settings'te (KEY). Parti hata verirse konum ilerlemez; üç hatada duraklar.
 *
 * Başlatma koşulları: rezervasyon aktarımı bitmiş olmalı (rezervasyon imleci "done"); hazırlanan varlık (FidelioSyncService::PREPARING,
 * 'postings') panelden ve zamanlayıcıdan başlatılamaz. Aktarım partisiyle aynı kilit: ikisi aynı anda Fidelio'yu okumaz.
 */
class FidelioFolioArchive
{
    public const KEY = 'fidelio_folio_archive';

    public const STATES = ['idle', 'running', 'paused', 'done'];

    public const ACTIONS = ['start', 'pause', 'resume', 'restart'];

    /** Aşama → [kaynak varlığı, hedef] */
    public const PHASES = ['postings' => 'postings', 'revenue' => 'revenue', 'revenue_fa' => 'revenue'];

    /** Hazırlık denetiminde kullanılan varlık adı (FidelioSyncService::PREPARING) */
    public const ENTITY = 'postings';

    public const DEFAULT_BATCH = 1000;

    public const MIN_BATCH = 50;

    public const MAX_BATCH = 5000;

    /** İlk pencere genişliği (kimlik) ve sınırları */
    public const SPAN = 5000;

    public const MIN_SPAN = 100;

    public const MAX_SPAN = 1_000_000;

    public const MAX_FAILURES = 3;

    public function __construct(private readonly FidelioSyncService $sync) {}

    /** @return array<string, mixed> */
    public function state(int $propertyId): array
    {
        $raw = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');
        $empty = array_fill_keys(array_keys(self::PHASES), null);

        return array_merge(['status' => 'idle', 'phase' => 'postings', 'batch' => self::DEFAULT_BATCH, 'max' => $empty, 'upper' => $empty,
            'span' => array_fill_keys(array_keys(self::PHASES), self::SPAN), 'postings' => 0, 'revenue' => 0, 'skipped' => 0, 'failures' => 0,
            'last_error' => null, 'last_rows' => 0, 'last_run_at' => null, 'notes' => [], 'started_at' => null, 'finished_at' => null],
            (array) json_decode((string) $raw, true));
    }

    /** @param array<string, mixed> $values */
    private function put(int $propertyId, array $values, ?int $userId = null): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Başlatılabilir mi: null ya da engelin çeviri anahtarı. */
    public function blocker(int $propertyId): ?string
    {
        if ($this->preparing()) {
            return 'pms.fidelio_folio.blocked_preparing';
        }
        $status = DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('entity', 'reservations')->value('status');

        return $status === 'done' ? null : 'pms.fidelio_folio.blocked_reservations';
    }

    /** Hazırlanan varlık (ikinci yayın): başlatılamaz, zamanlayıcı çalıştırmaz. Testler alt sınıfta açar. */
    protected function preparing(): bool
    {
        return in_array(self::ENTITY, FidelioSyncService::PREPARING, true);
    }

    /** Arşivde satır sayısı ve aşama ilerlemesi (yüzde: aşamanın en büyük kimliğinden bugünkü üst sınıra) */
    public function progress(int $propertyId): array
    {
        $s = $this->state($propertyId);
        $percent = [];
        foreach (array_keys(self::PHASES) as $phase) {
            $max = (int) ($s['max'][$phase] ?? 0);
            $upper = $s['upper'][$phase];
            $percent[$phase] = $max <= 0 ? ($upper === 0 ? 100.0 : 0.0) : round(100 * ($max + 1 - max(0, (int) ($upper ?? $max + 1))) / ($max + 1), 1);
        }

        return ['postings' => DB::table(LegacyFolio::POSTINGS)->where('property_id', $propertyId)->count(),
            'revenue' => DB::table(LegacyFolio::REVENUE)->where('property_id', $propertyId)->count(), 'percent' => $percent];
    }

    /** start / resume (kaldığı yerden), pause, restart (en baştan; yazılan satırlar kalır, yeniden okunur ve güncellenir). */
    public function control(int $propertyId, string $action, ?int $userId = null, ?int $batch = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action);
        }
        if ($action !== 'pause' && ($blocker = $this->blocker($propertyId)) !== null) {
            throw new \InvalidArgumentException(__($blocker));
        }
        $s = $this->state($propertyId);
        $empty = array_fill_keys(array_keys(self::PHASES), null);
        $s = match ($action) {
            'start', 'resume' => ['status' => 'running', 'failures' => 0, 'finished_at' => null, 'started_at' => $s['started_at'] ?? now()->toDateTimeString()] + $s,
            'pause' => ['status' => $s['status'] === 'running' ? 'paused' : $s['status']] + $s,
            'restart' => ['status' => 'running', 'phase' => 'postings', 'max' => $empty, 'upper' => $empty, 'span' => array_fill_keys(array_keys(self::PHASES), self::SPAN),
                'postings' => 0, 'revenue' => 0, 'skipped' => 0, 'failures' => 0, 'last_error' => null, 'notes' => [],
                'started_at' => now()->toDateTimeString(), 'finished_at' => null] + $s,
        };
        if ($action === 'start' && ($s['phase'] ?? null) === 'done') {   // bittikten sonra: yeniden gezer (geçiş gecesi son tur), satırlar güncellenir
            $s = ['phase' => 'postings', 'max' => $empty, 'upper' => $empty, 'span' => array_fill_keys(array_keys(self::PHASES), self::SPAN)] + $s;
        }
        if ($batch !== null) {
            $s['batch'] = max(self::MIN_BATCH, min(self::MAX_BATCH, $batch));
        }
        $this->put($propertyId, $s, $userId);

        return $s;
    }

    /**
     * Bir parti (bir pencere). Kilit alınamazsa null; imleç çalışmıyorsa ya da başlatma koşulu kalktıysa (ör. rezervasyon imleci baştan
     * alındı) bir şey okumaz. $owner: istek sürecinde üst sürecin kilit anahtarı.
     *
     * @return array<string, mixed>|null
     */
    public function runBatch(int $propertyId, ?int $userId = null, ?string $owner = null): ?array
    {
        $lock = $owner !== null ? Cache::restoreLock(FidelioSyncService::lockKey($propertyId), $owner)
            : Cache::lock(FidelioSyncService::lockKey($propertyId), FidelioSyncService::LOCK_SECONDS);
        if ($owner !== null ? ! $lock->isOwnedByCurrentProcess() : ! $lock->get()) {
            return null;
        }
        try {
            $s = $this->state($propertyId);
            if ($s['status'] !== 'running') {
                return $s;
            }
            if (($blocker = $this->blocker($propertyId)) !== null) {
                $s = ['status' => 'paused', 'last_error' => MigrationNote::make($blocker)] + $s;
                $this->put($propertyId, $s, $userId);

                return $s;
            }
            try {
                $s = $this->step($propertyId, $s);
                $s = ['failures' => 0, 'last_error' => null] + $s;
            } catch (Throwable $e) {
                $failures = (int) $s['failures'] + 1;
                $s = ['failures' => $failures, 'last_error' => Str::limit(SafeError::of($e), 490, ''), 'last_rows' => 0,
                    'status' => $failures >= self::MAX_FAILURES ? 'paused' : 'running'] + $s;
                Log::warning('Fidelio folyo arşivi partisi hata verdi ('.$failures.'/'.self::MAX_FAILURES.'): '.SafeError::of($e));
            }
            $s['last_run_at'] = now()->toDateTimeString();
            if ($this->state($propertyId)['status'] === 'paused') {   // parti sürerken duraklatıldı
                $s['status'] = 'paused';
            }
            $this->put($propertyId, $s, $userId);

            return $s;
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /**
     * Bir pencere: önce okuma (hiçbir yazma işlemi açık değilken), sonra kısa işlemlerle yazma, en son konum. View yoksa (ORA-00942) aşama
     * atlanır ve nota yazılır; diğer hata partiyi durdurur (konum ilerlemez, yazılan satırlar tekil olduğu için yeniden okuma zararsız).
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function step(int $propertyId, array $s): array
    {
        $phase = (string) $s['phase'];
        if (! isset(self::PHASES[$phase])) {
            return ['status' => 'done', 'phase' => 'done', 'last_rows' => 0, 'finished_at' => now()->toDateTimeString()] + $s;
        }
        $source = $this->sync->source($propertyId);
        try {
            if ($s['upper'][$phase] === null) {   // aşamanın başı: en büyük kimlik bir kez
                $max = $source->maxId($phase);
                $s['max'][$phase] = $max === null ? 0 : (int) $max;
                $s['upper'][$phase] = $max === null ? 0 : (int) $max + 1;
            }
            $upper = (int) $s['upper'][$phase];
            $span = max(self::MIN_SPAN, min(self::MAX_SPAN, (int) ($s['span'][$phase] ?? self::SPAN)));
            $rows = $upper > 0 ? iterator_to_array($source->page($phase, ['strategy' => 'id', 'upper' => $upper, 'span' => $span, 'floor' => 0], (int) $s['batch']), false) : [];
            $full = $upper > 0 && $source->windowRows() >= (int) $s['batch'];
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'ORA-00942')) {
                throw $e;
            }
            $s['notes'][$phase] = MigrationNote::make('pms.fidelio_folio.view_missing', ['view' => LegacyFolio::VIEWS[self::PHASES[$phase]]]);

            return $this->next($s, $phase);
        }

        $written = ['written' => 0, 'skipped' => 0, 'extra' => []];
        $target = self::PHASES[$phase];
        foreach (array_chunk($rows, LegacyFolio::CHUNK * 5) as $chunk) {
            $r = DB::transaction(fn () => $target === 'postings' ? LegacyFolio::storePostings($propertyId, $chunk) : LegacyFolio::storeRevenue($propertyId, $chunk));
            $written['written'] += $r['written'];
            $written['skipped'] += $r['skipped'];
            $written['extra'] = array_values(array_unique([...$written['extra'], ...$r['extra']]));
        }
        if ($written['extra']) {   // view'a eklenmiş kolon: değeri extra'da, panelde not (§6.8 veri farkı gibi)
            $s['notes'][$target.'_extra'] = MigrationNote::make('pms.fidelio_folio.new_columns', ['view' => LegacyFolio::VIEWS[$target],
                'columns' => implode(', ', array_slice($written['extra'], 0, 10))]);
        }
        $s[$target] = (int) $s[$target] + $written['written'];
        $s['skipped'] = (int) $s['skipped'] + $written['skipped'];
        $s['last_rows'] = count($rows);

        if ($upper <= 0) {
            return $this->next($s, $phase);
        }
        $idColumn = OdbcFidelioSource::WINDOW[$phase][3];
        if ($full) {   // pencerenin kalanı: okunan en küçük kimliğin altı
            $min = min(array_map(fn ($r) => (int) $r[$idColumn], $rows));
            $s['upper'][$phase] = min($upper - 1, $min);
            $s['span'][$phase] = max(self::MIN_SPAN, intdiv($span, 2));
        } else {
            $s['upper'][$phase] = max(0, $upper - $span);
            $s['span'][$phase] = $rows === [] ? min(self::MAX_SPAN, $span * 2) : $span;
        }

        return (int) $s['upper'][$phase] <= 0 ? $this->next($s, $phase) : $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function next(array $s, string $phase): array
    {
        $s['upper'][$phase] = 0;
        $phases = array_keys(self::PHASES);
        $i = array_search($phase, $phases, true);
        $s['phase'] = $phases[$i + 1] ?? 'done';
        if ($s['phase'] === 'done') {
            $s['status'] = 'done';
            $s['finished_at'] = now()->toDateTimeString();
        }

        return $s;
    }
}
