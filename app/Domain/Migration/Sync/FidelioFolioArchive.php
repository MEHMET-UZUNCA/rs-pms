<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\LegacyFolio;
use App\Support\SafeError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Folyo arşivi imleci (docs/06 §6.11): Fidelio'nun bütün folyo hareketlerini (PRO_ISV_POSTINGS) ve gece başına gelirini
 * (PRO_ISV_RESERVATIONREVENUE) salt okunur arşiv tablolarına (LegacyFolio) yazar. RS PMS folyosuna, defterine, gün sonuna, Logo'ya karışmaz;
 * açık bakiye devri (balances) ve aktarım imleçleri ayrı kalır.
 *
 * Aşamalar sırayla: postings (POSTING_ID), revenue (RESERVATION_ID), revenue_fa (rezervasyonsuz hesap, FA_ID), revenue_none (ne
 * rezervasyonu ne hesabı olan gelir satırları, DDATE tarih pencereleri). Kimlik aşamaları en büyük kimlikten aşağı iner; tarih aşaması
 * yarından 1990'a. Yalnız SELECT, pencere süzgeci ve ROWNUM tavanı (§6.6). Pencere dolu dönerse sonraki üst sınır okunan en küçük kimliktir
 * ve genişlik görülen sıklığa iner; yarıdan az satırda genişlik ikiye katlanır (FidelioSyncService ile aynı kural).
 *
 * Bir çalıştırma süre bütçesi (BUDGET_SECONDS) dolana dek art arda pencere işler; Fidelio'ya her an tek sorgu gider (aktarım kilidi). Her
 * pencereden sonra konum yazılır. Konum pms_settings'te (KEY); ekrandan "Baştan" sürüm numarasını artırır, süren çalıştırma o sürümü görünce
 * eski konumu yazmaz. Pencere başlamadan hata sayacı artırılır (süreç çöker ya da süre sınırına takılırsa sayılır), biten pencere sıfırlar;
 * üç hatada imleç duraklar.
 *
 * Başlatma koşulu: rezervasyon aktarımı bir kez sonuna dek bitmiş olmalı (FidelioSyncService::finished).
 */
class FidelioFolioArchive
{
    public const KEY = 'fidelio_folio_archive';

    public const STATES = ['idle', 'running', 'paused', 'done'];

    public const ACTIONS = ['start', 'pause', 'resume', 'restart'];

    /** Aşama → hedef */
    public const PHASES = ['postings' => 'postings', 'revenue' => 'revenue', 'revenue_fa' => 'revenue', 'revenue_none' => 'revenue'];

    /** Tarih pencereli aşama */
    public const DATED = 'revenue_none';

    public const DEFAULT_BATCH = 1000;

    public const MIN_BATCH = 50;

    public const MAX_BATCH = 5000;

    /** İlk pencere genişliği (kimlik) ve sınırları */
    public const SPAN = 5000;

    public const MIN_SPAN = 100;

    public const MAX_SPAN = 5_000_000;

    /** Tarih aşaması: ilk pencere ve sınırları (gün), en eski gün */
    public const DAYS = 31;

    public const MAX_DAYS = 366;

    public const FLOOR_DATE = '1990-01-01';

    /** İleri tarihli satırların penceresinin üst sınırı */
    public const FUTURE_DATE = '2100-01-01';

    public const MAX_FAILURES = 3;

    /** Bir çalıştırmanın süre bütçesi (sn): bu süre dolana dek art arda pencere (istek turu 45 sn, zamanlayıcı dakikada bir). Testler 0 yapar. */
    public static float $budgetSeconds = 40.0;

    /** Zamanlayıcıdan başlarken bekleme (sn): aynı dakikada başlayan aktarım partisi ve canlı eşitleme kilidi önce alsın. Testler 0 yapar. */
    public static int $startDelaySeconds = 10;

    public function __construct(private readonly FidelioSyncService $sync) {}

    /** @return array<string, mixed> */
    public function state(int $propertyId): array
    {
        return self::decode(DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'));
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $raw): array
    {
        return array_merge(self::fresh(), ['status' => 'idle', 'batch' => self::DEFAULT_BATCH, 'postings' => 0, 'revenue' => 0, 'skipped' => 0, 'removed' => 0,
            'failures' => 0, 'last_error' => null, 'last_rows' => 0, 'last_run_at' => null, 'pending_since' => null, 'notes' => [],
            'started_at' => null, 'finished_at' => null, 'version' => 0, 'run' => 0, 'run_rows' => 0, 'run_seconds' => 0, 'note_phases' => [], 'blocked' => null], (array) json_decode((string) $raw, true));
    }

    /** @return array<string, mixed> yeni turun boş notları, hatası ve tur sayaçları (yazılan / atlanan / işaretlenen satır) */
    private static function newRound(): array
    {
        return ['postings' => 0, 'revenue' => 0, 'skipped' => 0, 'removed' => 0, 'last_error' => null, 'notes' => [], 'note_phases' => []];
    }

    /**
     * Not view başına bir kez (aynı view'ı okuyan gelir aşamaları tek satır) ve aşamasını adıyla söyler (QA ap): ":phases" listesi.
     *
     * @param  array<string, mixed>  $s
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     */
    private static function note(array $s, string $id, string $key, array $params, string $phase): array
    {
        $phases = (array) ($s['note_phases'][$id] ?? []);
        if (! in_array($phase, $phases, true)) {
            $phases[] = $phase;
        }
        $s['note_phases'][$id] = $phases;
        $s['notes'][$id] = MigrationNote::make($key, $params + ['phases' => array_map(fn ($p) => '@pms.fidelio_folio.phases.'.$p, $phases)]);

        return $s;
    }

    /** Kimlikle okunan aşamalar: pencere = sayfa sorgusu + 100 kimlikte bir satır sorgusu; yavaş view'da süre kimlik sayısıyla büyür */
    private const CAPPED = ['postings' => true, 'revenue' => true, 'revenue_fa' => true];

    /**
     * Aşamanın pencere büyüklüğü: ekrandaki parti, süre bütçesine sığmadıysa öğrenilen üst sınır (cap). Kayıtlı parti değişmez.
     *
     * @param  array<string, mixed>  $s
     */
    private static function limit(array $s, string $phase): int
    {
        $cap = $s['cap'][$phase] ?? null;

        return max(self::MIN_BATCH, min((int) $s['batch'], $cap !== null ? (int) $cap : PHP_INT_MAX));
    }

    /**
     * Pencerenin süresine göre aşamanın üst sınırı (yavaş view; otel ölçümü PRO_ISV_RESERVATIONREVENUE sorgu başına ~53 sn): bütçeyi
     * (FidelioSyncService::READ_BUDGET_SECONDS) aşan pencereden sonra orantılı küçülür, bütçenin yarısında biten pencereden sonra ikiye
     * katlanarak ekrandaki partiye döner. Pencere kesin süre sınırında öldürülüp aynı büyüklükle yeniden denenmez.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private static function fit(array $s, string $phase, int $limit, float $ms): array
    {
        if (! isset(self::CAPPED[$phase])) {
            return $s;
        }
        $budget = FidelioSyncService::READ_BUDGET_SECONDS * 1000;
        $cap = $s['cap'][$phase] ?? null;
        if ($ms > $budget) {
            // 100 kimlikten (bir sorgu) aşağı inmez: yavaş view'da sorgu süresi 62–100 kimlikte aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti; 100'ün altına küçülmek süre kazandırmaz
            $floor = max(self::MIN_BATCH, min((int) $s['batch'], OdbcFidelioSource::IDS_PER_QUERY));
            $s['cap'][$phase] = max($floor, min($limit - 1, (int) floor($limit * $budget / $ms)));
            Log::notice('Fidelio folyo arşivi: '.$phase.' penceresi '.round($ms / 1000).' sn; pencere '.$limit.' → '.$s['cap'][$phase]);
        } elseif ($cap !== null && $ms * 2 < $budget) {
            $s['cap'][$phase] = min((int) $s['batch'], (int) $cap * 2) >= (int) $s['batch'] ? null : (int) $cap * 2;
        }

        return $s;
    }

    /** @return array<string, mixed> en baştan konum */
    private static function fresh(): array
    {
        $empty = array_fill_keys(array_keys(self::PHASES), null);

        return ['phase' => 'postings', 'max' => $empty, 'upper' => $empty, 'span' => array_fill_keys(array_keys(self::PHASES), self::SPAN),
            'to' => null, 'days' => self::DAYS];
    }

    /** @param array<string, mixed> $values */
    private function put(int $propertyId, array $values, ?int $userId = null): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * Durumu satır kilidiyle okuyup değiştirir (ekran ile süren çalıştırma birbirinin yazdığını ezmesin).
     *
     * @param  \Closure(array<string, mixed>): ?array<string, mixed>  $change  null: yazma
     * @return array<string, mixed>
     */
    private function mutate(int $propertyId, \Closure $change, ?int $userId = null): array
    {
        return DB::transaction(function () use ($propertyId, $change, $userId) {
            $s = self::decode(DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->lockForUpdate()->value('value'));
            $new = $change($s);
            if ($new === null) {
                return $s;
            }
            $this->put($propertyId, $new, $userId);

            return $new;
        });
    }

    /** Başlatılabilir mi: null ya da engelin çeviri anahtarı. */
    public function blocker(int $propertyId): ?string
    {
        // Bittikten sonra "Yenileri al" ile yeni kayıtları alırken arşiv sürer
        return FidelioSyncService::finished($propertyId, 'reservations') ? null : 'pms.fidelio_folio.blocked_reservations';
    }

    /**
     * Arşivde satır sayısı, aşama ilerlemesi (kimlik aşamasında en büyük kimlikten bugünkü üst sınıra, tarih aşamasında yarından 1990'a) ve
     * 1 milyon satır için en kısa süre tahmini (dakikada en çok bütçe ÷ pencere süresi kadar pencere; Fidelio'nun hızına bağlı).
     */
    public function progress(int $propertyId): array
    {
        $s = $this->state($propertyId);
        $percent = [];
        foreach (array_keys(self::PHASES) as $phase) {
            if ($phase === self::DATED) {
                $span = max(1, now()->addDay()->diffInDays(self::FLOOR_DATE, true));
                $percent[$phase] = $s['to'] === null ? ($s['phase'] === 'done' ? 100.0 : 0.0)
                    : round(100 * min(1, now()->addDay()->diffInDays($s['to'], true) / $span), 1);

                continue;
            }
            $max = (int) ($s['max'][$phase] ?? 0);
            $upper = $s['upper'][$phase];
            $percent[$phase] = $max <= 0 ? ($upper === 0 ? 100.0 : 0.0) : round(100 * ($max + 1 - max(0, (int) ($upper ?? $max + 1))) / ($max + 1), 1);
        }
        $live = fn (string $t) => DB::table($t)->where('property_id', $propertyId)->whereNull('removed_at');

        return ['postings' => $live(LegacyFolio::POSTINGS)->count(), 'revenue' => $live(LegacyFolio::REVENUE)->count(), 'percent' => $percent,
            'removed' => DB::table(LegacyFolio::POSTINGS)->where('property_id', $propertyId)->whereNotNull('removed_at')->count()
                + DB::table(LegacyFolio::REVENUE)->where('property_id', $propertyId)->whereNotNull('removed_at')->count()];
    }

    /** Yüzde ekranın dilinde: Türkçede ondalık virgül ("12,5"), tam sayıda ondalık yok (QA aq) */
    public static function percent(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return app()->getLocale() === 'tr' ? str_replace('.', ',', $text) : $text;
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

        return $this->mutate($propertyId, function (array $s) use ($action, $batch) {
            $s = match ($action) {
                'start', 'resume' => ['status' => 'running', 'failures' => 0, 'pending_since' => null, 'finished_at' => null, 'blocked' => null,
                    'started_at' => $s['started_at'] ?? now()->toDateTimeString()] + $s,
                'pause' => ['status' => $s['status'] === 'running' ? 'paused' : $s['status']] + $s,
                'restart' => self::fresh() + self::newRound() + ['status' => 'running', 'failures' => 0, 'pending_since' => null,
                    'started_at' => now()->toDateTimeString(), 'finished_at' => null, 'blocked' => null, 'version' => (int) $s['version'] + 1] + $s,
            };
            if ($action === 'start' && $s['phase'] === 'done') {   // bittikten sonra: yeniden gezer (geçiş gecesi son tur), satırlar güncellenir
                // Önceki turun notları, hatası ve sayaçları bu turu anlatmaz: silinir (QA ap / aq)
                $s = self::fresh() + self::newRound() + ['version' => (int) $s['version'] + 1] + $s;
            }
            if ($batch !== null) {
                $s['batch'] = max(self::MIN_BATCH, min(self::MAX_BATCH, $batch));
            }

            return $s;
        }, $userId);
    }

    /**
     * Bir çalıştırma: süre bütçesi dolana dek pencere pencere (en az bir). Kilit alınamazsa null; imleç çalışmıyorsa ya da başlatma koşulu
     * kalktıysa (ör. rezervasyon imleci baştan alındı) bir şey okumaz. $owner: istek sürecinde üst sürecin kilit anahtarı.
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
            $began = microtime(true);
            $rows = $windows = 0;
            $s = $this->state($propertyId);
            // Aktarım partisi, canlı eşitleme ya da ekran isteği bekliyorsa yol verilir (kilit bırakılır; arşiv sonraki dakikada sürer)
            while ($s['status'] === 'running' && ! $this->othersWaiting($propertyId)) {
                $s = $this->window($propertyId, $userId);
                $rows += (int) $s['last_rows'];
                $windows++;
                if ((int) $s['failures'] !== 0 || microtime(true) - $began >= self::$budgetSeconds) {
                    break;
                }
            }
            $seconds = round(microtime(true) - $began, 1);

            // Pencere okunduysa (satırsız da olsa) son çalıştırma satırı bu çalıştırmayı gösterir; önceki turun hızı kalmaz (QA ap).
            // Hiç okumadan yol verdiyse sayı 0'dır, önceki turunki değil (QA av); saklı son çalıştırma satırı değişmez.
            return $windows > 0 ? $this->mutate($propertyId, fn (array $now) => ['run_rows' => $rows, 'run_seconds' => $seconds] + $now, $userId)
                : ['run_rows' => 0, 'run_seconds' => $seconds, 'yielded' => $s['status'] === 'running'] + $s;
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /** Sırası gelmiş aktarım imleci ya da sırada bekleyen başka istek (canlı eşitleme, ekran) var mı. */
    protected function othersWaiting(int $propertyId): bool
    {
        return DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('status', 'queued')->where('kind', '<>', 'folio')->exists()
            || $this->sync->dueCursor($propertyId) !== null;
    }

    /** @return array<string, mixed> bir pencereden sonraki durum */
    private function window(int $propertyId, ?int $userId): array
    {
        $blocker = $this->blocker($propertyId);
        // Pencere başlamadan: hata sayacı önden artar (süreç ölürse sayılmış kalır); önceki pencere bitmemişse yarıda kaldı notu
        $s = $this->mutate($propertyId, function (array $s) use ($blocker) {
            if ($s['status'] !== 'running') {
                return null;
            }
            if ($blocker !== null) {   // hata değil: neden kartta engel satırında bir kez, istek "Hata" olmaz (QA ap / ar)
                return ['status' => 'paused', 'blocked' => $blocker] + $s;
            }
            if ($s['pending_since'] !== null) {
                $s['last_error'] = MigrationNote::make('pms.fidelio_folio.interrupted', ['at' => (string) $s['pending_since']]);
                if (isset(self::CAPPED[(string) $s['phase']])) {   // yarıda kaldı (çoğu kez kesin süre sınırı): bu aşamanın penceresi yarıya
                    $s['cap'][(string) $s['phase']] = max(self::MIN_BATCH, intdiv(self::limit($s, (string) $s['phase']), 2));
                }
            }
            if ((int) $s['failures'] >= self::MAX_FAILURES) {
                return ['status' => 'paused', 'pending_since' => null] + $s;
            }

            return ['failures' => (int) $s['failures'] + 1, 'pending_since' => now()->toDateTimeString(), 'run' => (int) $s['run'] + 1] + $s;
        }, $userId);
        if ($s['status'] !== 'running') {
            return $s;
        }
        $version = (int) $s['version'];
        $phase = (string) $s['phase'];
        $limit = self::limit($s, $phase);
        $began = FidelioSyncService::clockMs();
        try {
            $s = $this->step($propertyId, $s);
            $s = ['failures' => 0, 'last_error' => null] + $s;
            $s = self::fit($s, $phase, $limit, FidelioSyncService::clockMs() - $began);
        } catch (Throwable $e) {
            $s = ['last_error' => Str::limit(SafeError::of($e), 490, ''), 'last_rows' => 0,
                'status' => (int) $s['failures'] >= self::MAX_FAILURES ? 'paused' : 'running'] + $s;
            Log::warning('Fidelio folyo arşivi penceresi hata verdi ('.$s['failures'].'/'.self::MAX_FAILURES.'): '.SafeError::of($e));
        }
        $s['last_run_at'] = now()->toDateTimeString();
        $s['pending_since'] = null;

        return $this->mutate($propertyId, function (array $now) use ($s, $version) {
            if ((int) $now['version'] !== $version) {   // pencere sürerken "Baştan": yeni konum kalır
                return ['pending_since' => null, 'failures' => 0] + $now;
            }
            $s['batch'] = $now['batch'];   // ekrandan / komuttan değişen parti büyüklüğü
            if ($now['status'] === 'paused') {   // pencere sürerken duraklatıldı
                $s['status'] = 'paused';
            }

            return $s;
        }, $userId);
    }

    /**
     * Bir pencere: önce okuma (hiçbir yazma işlemi açık değilken), sonra kısa işlemlerle yazma, en son konum. View yoksa (ORA-00942) aşama
     * atlanır ve nota yazılır; diğer hata pencereyi durdurur (konum ilerlemez, yazılan satırlar tekil olduğu için yeniden okuma zararsız).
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
        $batch = $phase === self::DATED ? (int) $s['batch'] : self::limit($s, $phase);   // kimlik aşamalarında süre bütçesine sığan pencere
        $s['last_rows'] = 0;
        try {
            if ($phase === self::DATED) {
                return $this->dated($propertyId, $s, $source, $batch);
            }
            if ($s['upper'][$phase] === null) {   // aşamanın başı: en büyük kimlik bir kez
                $max = $source->maxId($phase);
                $s['max'][$phase] = $max === null ? 0 : (int) $max;
                $s['upper'][$phase] = $max === null ? 0 : (int) $max + 1;
                $starting = true;
            }
            $upper = (int) $s['upper'][$phase];
            $span = max(self::MIN_SPAN, min(self::MAX_SPAN, (int) ($s['span'][$phase] ?? self::SPAN)));
            $rows = $upper > 0 ? iterator_to_array($source->page($phase, ['strategy' => 'id', 'upper' => $upper, 'span' => $span, 'floor' => 0], $batch), false) : [];
            $windowRows = $upper > 0 ? $source->windowRows() : 0;
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'ORA-00942')) {
                throw $e;
            }
            $s = self::note($s, 'view_missing:'.self::PHASES[$phase], 'pms.fidelio_folio.view_missing', ['view' => LegacyFolio::VIEWS[self::PHASES[$phase]]], $phase);

            return $this->next($s, $phase);
        }
        $column = $phase === 'postings' ? null : ($phase === 'revenue' ? 'reservation_id' : 'fa_id');
        $scope = fn (int $low, int $high) => $column === null ? [$low, $high]
            : fn ($q) => $q->where($column, '>=', $low)->where($column, '<', $high)->when($phase === 'revenue_fa', fn ($q) => LegacyFolio::noOwner($q, 'reservation_id'));
        if (isset($starting) && $upper > 0) {   // en büyük kimliğin üstü: Fidelio'da artık yok
            $s = $this->write($propertyId, $s, self::PHASES[$phase], [], $scope($upper, PHP_INT_MAX), true);
        } elseif (isset($starting)) {   // view boş döndü (yetki / şema sorunu olabilir): arşiv işaretlenmez, aşama notla geçilir
            $s = self::note($s, 'view_empty:'.self::PHASES[$phase], 'pms.fidelio_folio.view_empty', ['view' => LegacyFolio::VIEWS[self::PHASES[$phase]]], $phase);
        }
        if ($upper <= 0) {
            return $this->next($s, $phase);
        }
        $full = $windowRows >= $batch;
        $idColumn = OdbcFidelioSource::WINDOW[$phase][3];
        $min = $rows ? min(array_map(fn ($r) => (int) $r[$idColumn], $rows)) : null;
        $low = $full ? (int) $min : max(1, $upper - $span);   // okunan aralık [low, upper): kimliklerin bütün satırları okundu
        $s = $this->write($propertyId, $s, self::PHASES[$phase], $rows, $scope($low, $upper));

        if ($full) {   // pencerenin kalanı: okunan en küçük kimliğin altı; genişlik görülen sıklığa iner
            $s['upper'][$phase] = min($upper - 1, (int) $min);
            $s['span'][$phase] = max(self::MIN_SPAN, min($span, 2 * ($upper - (int) $min)));
        } else {
            $s['upper'][$phase] = max(0, $upper - $span);
            $s['span'][$phase] = $windowRows < $batch / 2 ? min(self::MAX_SPAN, $span * 2) : $span;
        }

        return (int) $s['upper'][$phase] <= 1 ? $this->next($s, $phase) : $s;
    }

    /**
     * Tarih aşaması (rezervasyonu ve hesabı olmayan gelir satırları): [to − days, to) penceresi bütünüyle okunur. Pencere tavana değerse
     * yazılmaz, gün sayısı yarıya iner ve aynı yerden yeniden okunur; tek günde parti tavanı aşılırsa en büyük partiyle okunur. 1990'a
     * inince son pencere daha eski ve tarihi boş satırları okur.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function dated(int $propertyId, array $s, FidelioSource $source, int $batch): array
    {
        $none = fn ($q) => LegacyFolio::noOwner(LegacyFolio::noOwner($q, 'reservation_id'), 'fa_id');
        $tomorrow = now()->addDay()->toDateString();
        if ($s['to'] === null) {   // ilk pencere: ileri tarihli satırlar (yarından sonrası, tek pencere)
            $rows = $this->readAll($source, ['strategy' => 'date', 'from' => $tomorrow, 'to' => self::FUTURE_DATE], $batch, $tomorrow.' sonrasında');
            $s = $this->write($propertyId, $s, 'revenue', $rows, fn ($q) => $none($q)->where('ddate', '>=', $tomorrow));

            return ['to' => $tomorrow] + $s;
        }
        $to = (string) $s['to'];
        $rest = $to <= self::FLOOR_DATE;
        $days = max(1, min(self::MAX_DAYS, (int) $s['days']));
        $from = $rest ? self::FLOOR_DATE : max(self::FLOOR_DATE, now()->parse($to)->subDays($days)->toDateString());
        $window = ['strategy' => 'date', 'from' => $from, 'to' => $to] + ($rest ? ['rest' => true] : []);
        if ($days > 1 && ! $rest) {
            $rows = iterator_to_array($source->page(self::DATED, $window, $batch), false);
            if ($source->windowRows() >= $batch) {   // tavana değdi: yazılmaz, gün sayısı yarıya
                return ['days' => max(1, intdiv($days, 2)), 'last_rows' => 0] + $s;
            }
        } else {
            $rows = $this->readAll($source, $window, $batch, $rest ? $to.' öncesinde' : $from.' gününde');
        }
        $s = $this->write($propertyId, $s, 'revenue', $rows, $rest
            ? fn ($q) => $none($q)->where(fn ($q) => $q->where('ddate', '<', $to)->orWhereNull('ddate'))
            : fn ($q) => $none($q)->where('ddate', '>=', $from)->where('ddate', '<', $to));
        if ($rest) {
            return $this->next(['to' => null, 'days' => self::DAYS] + $s, self::DATED);
        }
        $s['to'] = $from;
        $s['days'] = $source->windowRows() < $batch / 2 ? min(self::MAX_DAYS, $days * 2) : $days;

        return $s;
    }

    /**
     * Pencerenin bütün satırları: parti tavanına değerse en büyük partiyle yeniden okunur, o da dolarsa hata (veri kesilmez, üç denemede duraklar).
     *
     * @param  array<string, mixed>  $window
     * @return list<array<string, mixed>>
     */
    private function readAll(FidelioSource $source, array $window, int $batch, string $where): array
    {
        $rows = iterator_to_array($source->page(self::DATED, $window, $batch), false);
        if ($source->windowRows() >= $batch && $batch < self::MAX_BATCH) {
            $rows = iterator_to_array($source->page(self::DATED, $window, self::MAX_BATCH), false);
        }
        if ($source->windowRows() >= self::MAX_BATCH) {
            throw new RuntimeException('PRO_ISV_RESERVATIONREVENUE: '.$where.' '.self::MAX_BATCH.'\'den çok sahipsiz gelir satırı');
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  list<array<string, mixed>>  $rows
     * @param  array{0: int, 1: int}|\Closure  $read  bütünüyle okunan aralık: hareketlerde kimlik aralığı, gelirde süzgeç (gelmeyen satır
     *                                                "Fidelio'da artık yok" işaretlenir, silinmez)
     * @return array<string, mixed>
     */
    private function write(int $propertyId, array $s, string $target, array $rows, array|\Closure $read, bool $markEmpty = false): array
    {
        $run = (int) $s['run'];
        if ($rows === [] && ! $markEmpty) {   // önceden dolu aralık bütünüyle boş döndü: geçici okuma sorunu olabilir, işaretlenmez, not yazılır
            $table = $target === 'postings' ? LegacyFolio::POSTINGS : LegacyFolio::REVENUE;
            $live = DB::table($table)->where('property_id', $propertyId)->whereNull('removed_at')
                ->where(is_array($read) ? fn ($q) => $q->where('posting_id', '>=', $read[0])->where('posting_id', '<', $read[1]) : $read)->count();
            if ($live > 0) {
                $s = self::note($s, $target.'_empty', 'pms.fidelio_folio.window_empty', ['view' => LegacyFolio::VIEWS[$target], 'rows' => $live], (string) $s['phase']);
            }
            $s['last_rows'] = 0;

            return $s;
        }
        $r = DB::transaction(fn () => $target === 'postings' ? LegacyFolio::storePostings($propertyId, $rows, $read, $run)
            : LegacyFolio::storeRevenue($propertyId, $rows, $read, $run));
        if ($r['extra']) {   // view'a eklenmiş kolon: değeri extra'da, panelde not
            $s = self::note($s, $target.'_extra', 'pms.fidelio_folio.new_columns', ['view' => LegacyFolio::VIEWS[$target],
                'columns' => implode(', ', array_slice($r['extra'], 0, 10))], (string) $s['phase']);
        }
        $s[$target] = (int) $s[$target] + $r['written'];
        $s['skipped'] = (int) $s['skipped'] + $r['skipped'];
        $s['removed'] = (int) ($s['removed'] ?? 0) + $r['removed'];
        $s['last_rows'] = count($rows);

        return $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function next(array $s, string $phase): array
    {
        if ($phase !== self::DATED) {
            $s['upper'][$phase] = 0;
        }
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
