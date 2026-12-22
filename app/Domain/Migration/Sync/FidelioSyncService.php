<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\FidelioImporter;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ayarlar → Fidelio aktarımı (docs/06-fidelio-gecis.md §6.6): Fidelio veritabanından (ODBC, PROISV view'ları) küçük partilerle,
 * YENİDEN ESKİYE aktarım. Varlık başına bir imleç (pms_fidelio_sync_cursors): her parti imleçten kesin daha eski en çok N kayıt
 * (Oracle ROWNUM keyset; eşit anahtarda kimlik ayırır). Eski veritabanı yavaş ve ağır olduğu için (Varsayılan (Suite8) kararları):
 *  - parti 100 kayıt, aralık 10 dakika; zamanlayıcı her dakika bakar, aynı anda tek parti (kilit), turda tek varlık (öncelik sırası);
 *  - parti "yavaş" sınırını (60 sn) aşarsa parti küçülür (yarıya, en az 20); üst üste 3 hatada varlık duraklar ("Tekrar dene");
 *  - toplam sayısı (COUNT) her partide sorulmaz: yalnız "Bağlantıyı dene" ve "Toplamı say" ile, saklanır;
 *  - isteğe bağlı "en eski tarih" sınırı ve sessiz saat penceresi (ör. 22:00–07:00).
 * Sıra: profiller (tarihli, sonra tarihsiz) · rezervasyonlar (önce içeridekiler, sonra geliş tarihine göre yeniden eskiye; eksik profil
 * kimlikle getirilir). Aynı kayıt yeniden gelirse güncellenir, çift kayıt olmaz; RS PMS'te işlem görmüş kayıt ezilmez.
 * Açık bakiyeler geçiş gecesi tek seferde (balances).
 */
class FidelioSyncService
{
    public const KEY = 'fidelio.sync';

    /** Öncelik sırası (turda ilk uygun olan çalışır). */
    public const ENTITIES = ['profiles', 'reservations'];

    /** Varlığın ilk aşaması (imleç başlangıcı) */
    public const FIRST_PHASE = ['profiles' => 'dated', 'reservations' => 'in_house', 'postings' => 'keyed'];

    public const MAX_FAILURES = 3;

    /** Parti büyüklüğünün mutlak sınırları (ekranda varlık başına alt / üst sınır bunların içinde) */
    public const MIN_BATCH = 5;

    public const MAX_BATCH = 5000;

    /** Varlığın üst sınır varsayılanı (Varsayılan (Suite8): profil / rezervasyon 2000, kayıt arşivi 5000) */
    public const DEFAULT_MAX = ['profiles' => 2000, 'reservations' => 2000, 'postings' => 5000];

    /** Hızlı ve üst sınırdaki art arda bu kadar partiden sonra aralık bir dakika kısalır (en kısa aralığa dek) */
    public const FAST_STREAK = 3;

    /** Ekrandan ayarlanan varlık alanları */
    public const ENTITY_FIELDS = ['adaptive', 'start_batch', 'step', 'min_batch', 'max_batch', 'target_seconds', 'slow_seconds', 'every_minutes',
        'min_every_minutes', 'stop_at', 'quiet_from', 'quiet_to'];

    /** "running" bu kadar dakikadan eskiyse yarıda kalmış sayılır */
    public const STALE_MINUTES = 30;

    /** @var array<string, mixed> */
    public const DEFAULTS = ['dsn' => null, 'username' => null, 'password' => null, 'schema' => 'V8LIVE', 'encoding' => 'auto',
        'with_cancelled' => false, 'balance_code' => '879', 'auto' => false, 'balances_result' => null, 'every_minutes' => 10, 'last_run_at' => null,
        'fidelio_closed_date' => null];

    public function __construct(private readonly FidelioImporter $importer) {}

    /** @return array<string, mixed> şifre çözülmüş ayarlar */
    public function settings(int $propertyId): array
    {
        $stored = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);
        $s = array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        if ($s['password']) {
            try {
                $s['password'] = Crypt::decryptString($s['password']);
            } catch (Throwable) {
                $s['password'] = null;
            }
        }

        return $s;
    }

    /** @param array<string, mixed> $values şifre boşsa eskisi kalır */
    public function save(int $propertyId, array $values, ?int $userId): void
    {
        $old = $this->settings($propertyId);
        $new = array_replace($old, array_intersect_key($values, self::DEFAULTS));
        if (array_key_exists('password', $values) && ($values['password'] === null || $values['password'] === '')) {
            $new['password'] = $old['password'];
        }
        $changed = array_keys(array_filter($new, fn ($v, $k) => ! in_array($k, ['last_run_at', 'balances_result', 'fidelio_closed_date'], true) && ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            // Şifre denetim kaydına yazılmaz
            Audit::record('settings', $propertyId, 'updated', null, ['changed' => $changed], self::KEY, $propertyId);
        }
        if (in_array('every_minutes', $changed, true)) {   // Geçiş Merkezi aralığı: bütün varlıklara
            $this->cursors($propertyId);
            DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->update(['every_minutes' => max(1, min(1440, (int) $new['every_minutes'])), 'updated_at' => now()]);
        }
        $new['password'] = $new['password'] ? Crypt::encryptString((string) $new['password']) : null;
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($new), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    public function source(int $propertyId): FidelioSource
    {
        if (app()->bound(FidelioSource::class)) {
            return app(FidelioSource::class);
        }

        return new OdbcFidelioSource($this->settings($propertyId));
    }

    // ---------------------------------------------------------------- imleçler

    /** @return Collection<string, object> varlık => imleç (yoksa oluşturulur) */
    public function cursors(int $propertyId): Collection
    {
        $every = max(1, (int) $this->settings($propertyId)['every_minutes']);
        foreach (static::ENTITIES as $entity) {
            DB::table('pms_fidelio_sync_cursors')->insertOrIgnore(['property_id' => $propertyId, 'entity' => $entity, 'phase' => self::FIRST_PHASE[$entity],
                'every_minutes' => $every, 'max_batch' => self::DEFAULT_MAX[$entity] ?? 2000, 'created_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->whereIn('entity', static::ENTITIES)->get()
            ->keyBy('entity')->sortBy(fn ($c) => array_search($c->entity, static::ENTITIES, true));
    }

    public function cursor(int $propertyId, string $entity): object
    {
        if (! in_array($entity, static::ENTITIES, true)) {
            throw new \InvalidArgumentException('Bilinmeyen varlık: '.$entity);
        }

        return $this->cursors($propertyId)[$entity];
    }

    /**
     * Varlık ayarları. Başlangıç büyüklüğü değişirse ya da uyarlama kapanırsa şimdiki büyüklük başlangıca döner; büyüklük her zaman
     * alt / üst sınırın içinde kalır.
     *
     * @param  array<string, mixed>  $values
     */
    public function configure(int $propertyId, string $entity, array $values, ?int $userId = null): void
    {
        $c = $this->cursor($propertyId, $entity);
        $values = array_intersect_key($values, array_flip(self::ENTITY_FIELDS));
        if (array_key_exists('adaptive', $values)) {
            $values['adaptive'] = (bool) $values['adaptive'];
        }
        $changed = array_keys(array_filter($values, fn ($v, $k) => (string) (is_bool($v) ? (int) $v : $v) !== (string) ($c->{$k} ?? ''), ARRAY_FILTER_USE_BOTH));
        $min = max(self::MIN_BATCH, (int) ($values['min_batch'] ?? $c->min_batch));
        $max = max($min, min(self::MAX_BATCH, (int) ($values['max_batch'] ?? $c->max_batch)));
        $size = (int) $c->batch_size;
        if (in_array('start_batch', $changed, true) || (in_array('adaptive', $changed, true) && ! $values['adaptive'])) {
            $size = (int) ($values['start_batch'] ?? $c->start_batch);
        }
        $values['batch_size'] = max($min, min($max, $size));
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', null, ['entity' => $entity, 'changed' => $changed], self::KEY, $propertyId);
        }
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update($values + ['updated_at' => now()]);
    }

    /** Ana anahtarlar: otomatik aktarım açık / kapalı, bütün varlıkları duraklat. */
    public function master(int $propertyId, string $action, ?int $userId = null): void
    {
        match ($action) {
            'auto_on', 'auto_off' => $this->save($propertyId, ['auto' => $action === 'auto_on'], $userId),
            'pause_all' => $this->cursors($propertyId)->filter(fn ($c) => in_array($c->status, ['active', 'running', 'paused'], true))
                ->each(fn ($c) => $this->control($propertyId, $c->entity, 'pause', $userId)),
            default => throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action),
        };
    }

    /** Başlat / duraklat / sürdür (Tekrar dene) / en yeniden yeniden başlat. */
    public function control(int $propertyId, string $entity, string $action, ?int $userId = null): void
    {
        $c = $this->cursor($propertyId, $entity);
        $update = match ($action) {
            'start', 'resume' => ['status' => 'active', 'failures_in_row' => 0, 'last_error' => null],
            'pause' => ['status' => 'stopped'],
            'restart' => ['status' => $c->status === 'stopped' ? 'stopped' : 'active', 'phase' => self::FIRST_PHASE[$entity], 'last_key' => null, 'last_id' => null,
                'failures_in_row' => 0, 'last_error' => null, 'last_note' => null, 'batches' => 0, 'processed' => 0, 'created' => 0, 'updated' => 0,
                'skipped' => 0, 'failed' => 0, 'duration_ms_total' => 0, 'details' => null, 'batch_size' => max((int) $c->min_batch, min((int) $c->max_batch, (int) $c->start_batch)),
                'fast_streak' => 0, 'trend' => null],
            default => throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action),
        };
        if ($c->status === 'running' && $action !== 'pause') {
            unset($update['status']);   // süren parti bitince durumu kendisi yazar
        }
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update($update + ['updated_at' => now()]);
        Audit::record('settings', $propertyId, 'fidelio_sync_'.$action, null, ['entity' => $entity], self::KEY, $propertyId);
    }

    /** Hafif bağlantı denemesi (sayım yok). */
    public function ping(int $propertyId): void
    {
        $this->source($propertyId)->ping();
    }

    /** Toplam kayıt sayısı (ağır sorgu: yalnız ekrandaki *Toplamı say* ile). */
    public function estimate(int $propertyId, string $entity): int
    {
        $n = $this->source($propertyId)->count($entity);
        DB::table('pms_fidelio_sync_cursors')->where('id', $this->cursor($propertyId, $entity)->id)
            ->update(['estimated_total' => $n, 'estimated_at' => now(), 'updated_at' => now()]);

        return $n;
    }

    /**
     * Ekran için ilerleme: ayarlarla saatte kaç kayıt, kalan ve tahmini bitiş, ölçülen işleme hızı, ulaşılan en eski tarih.
     *
     * @return array{per_hour: float, remaining: ?int, eta_hours: ?float, measured_per_hour: ?float, oldest: ?string, window_hours: float}
     */
    public static function progress(object $c): array
    {
        $window = self::windowHours($c->quiet_from, $c->quiet_to);
        $perHour = $c->batch_size * (60 / max(1, (int) $c->every_minutes)) * ($window / 24);
        $remaining = $c->estimated_total !== null ? max(0, (int) $c->estimated_total - (int) $c->processed) : null;

        return [
            'per_hour' => round($perHour, 1), 'remaining' => $remaining, 'window_hours' => $window,
            'eta_hours' => $remaining !== null && $perHour > 0 && $c->status !== 'done' ? round($remaining / $perHour, 1) : null,
            'measured_per_hour' => $c->duration_ms_total > 0 ? round($c->processed / ($c->duration_ms_total / 3_600_000)) : null,
            'oldest' => $c->last_key ? substr((string) $c->last_key, 0, 10) : null,
        ];
    }

    /** Sessiz pencerenin günlük saat sayısı (pencere yoksa 24). */
    public static function windowHours(?string $from, ?string $to): float
    {
        if (! $from || ! $to || $from === $to) {
            return 24.0;
        }
        $m = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $len = ($m($to) - $m($from) + 1440) % 1440;

        return round($len / 60, 2);
    }

    public static function inWindow(?string $from, ?string $to, ?CarbonImmutable $at = null): bool
    {
        if (! $from || ! $to || $from === $to) {
            return true;
        }
        $now = ($at ?? CarbonImmutable::now())->format('H:i');

        return $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
    }

    // ---------------------------------------------------------------- çalıştırma

    /**
     * Zamanlayıcıdan (her dakika): Geçiş Merkezi gölge kipte ve otomatik açıkken, aralığı dolmuş ve penceresi açık ilk etkin varlığın
     * bir partisi. Aynı anda tek parti (kilit); başka parti sürüyorsa hiçbir şey yapmaz.
     */
    public function runDue(int $propertyId, ?int $userId = null): ?object
    {
        $s = $this->settings($propertyId);
        if (! MigrationSettings::for($propertyId)->shadow() || ! $s['auto']) {
            return null;
        }
        $this->releaseStale($propertyId);
        foreach ($this->cursors($propertyId) as $c) {
            $due = ! $c->last_run_at || CarbonImmutable::parse($c->last_run_at)->lte(now()->subMinutes(max(1, (int) $c->every_minutes)));
            if ($c->status === 'active' && $due && self::inWindow($c->quiet_from, $c->quiet_to)) {
                return $this->runBatch($propertyId, $c->entity, $userId);
            }
        }

        return null;
    }

    /** Takılı kalmış partiyi (çalışan süreç düştü) yarıda kalmış sayar. */
    private function releaseStale(int $propertyId): void
    {
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('status', 'running')
            ->where('running_since', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'active', 'running_since' => null, 'last_error' => 'Yarıda kaldı (zaman aşımı)', 'updated_at' => now()]);
    }

    /**
     * Bir parti (zamanlayıcı ya da ekrandan "Şimdi bir parti aktar"). Kilit alınamazsa (başka parti sürüyor) null.
     * Satırlar önce okunur, sonra yazılır: okuma yarıda koparsa hiçbir şey yazılmaz ve imleç ilerlemez.
     */
    public function runBatch(int $propertyId, string $entity, ?int $userId = null): ?object
    {
        $lock = Cache::lock('fidelio-sync:'.$propertyId, self::STALE_MINUTES * 60);
        if (! $lock->get()) {
            return null;
        }
        try {
            $c = $this->cursor($propertyId, $entity);
            if ($c->status === 'done') {
                return $c;
            }
            $before = $c->status === 'running' ? 'active' : $c->status;
            DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['status' => 'running', 'running_since' => now(), 'updated_at' => now()]);
            $started = hrtime(true);
            $update = [];
            try {
                $update = $this->batch($propertyId, $c, $userId);
                $update += ['failures_in_row' => 0, 'last_error' => null,
                    'status' => ($update['status'] ?? null) === 'done' ? 'done' : ($before === 'stopped' ? 'stopped' : 'active')];
            } catch (Throwable $e) {
                $failures = (int) $c->failures_in_row + 1;
                $update = ['failures_in_row' => $failures, 'last_error' => Str::limit($e->getMessage(), 490, ''),
                    'status' => $failures >= self::MAX_FAILURES ? 'paused' : ($before === 'stopped' ? 'stopped' : 'active')];
                Log::warning('Fidelio aktarımı: '.$entity.' partisi hata verdi ('.$failures.'/'.self::MAX_FAILURES.'): '.$e->getMessage());
            }
            $ms = (int) round((hrtime(true) - $started) / 1_000_000);
            $update += ['last_duration_ms' => $ms, 'duration_ms_total' => (int) $c->duration_ms_total + $ms, 'last_run_at' => now(), 'running_since' => null, 'updated_at' => now()];
            $update += $this->resize($c, $ms, ! isset($update['failures_in_row']) || $update['failures_in_row'] === 0, (int) ($update['last_rows'] ?? 0));
            // Parti sürerken duraklatıldıysa duraklatılmış kalır
            if (($update['status'] ?? null) === 'active' && DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->value('status') === 'stopped') {
                $update['status'] = 'stopped';
            }
            DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update($update);
            $this->remember($propertyId, ['last_run_at' => now()->toDateTimeString()]);

            return DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->first();
        } finally {
            $lock->release();
        }
    }

    /**
     * Uyarlanır parti büyüklüğü (docs/06 §6.6). Varsayılan (Suite8): hızlı (hedef süreden kısa) ve dolu partiden sonra adım kadar büyür
     * (üst sınıra dek); hedefi aşınca ×0,75; yavaş parti sınırını aşınca ya da hata olunca yarıya; hiçbir zaman alt sınırın altına inmez.
     * Uyarlama kapalıyken büyüklük sabittir; yalnız yavaş parti sınırı yarıya indirir (koruma). Büyüklük üst sınırdayken art arda
     * hızlı partilerde aralık bir dakika kısalır (en kısa aralığa dek).
     *
     * @return array<string, mixed> imleç güncellemesi
     */
    private function resize(object $c, int $ms, bool $ok, int $rows): array
    {
        $n = (int) $c->batch_size;
        $min = max(self::MIN_BATCH, (int) $c->min_batch);
        $max = max($min, min(self::MAX_BATCH, (int) $c->max_batch));
        $adaptive = (bool) $c->adaptive;
        $target = (int) $c->target_seconds * 1000;
        $streak = 0;
        $every = (int) $c->every_minutes;
        $to = $n;
        if (($adaptive && ! $ok) || $ms > (int) $c->slow_seconds * 1000) {
            $to = intdiv($n, 2);
        } elseif ($adaptive && $ms > $target) {
            $to = (int) round($n * 0.75);
        } elseif ($adaptive && $ok && $ms < $target && $rows >= $n && $c->phase !== 'in_house') {
            $to = $n + max(1, (int) $c->step);
            if ($n >= $max && ($streak = (int) $c->fast_streak + 1) >= self::FAST_STREAK && $every > (int) $c->min_every_minutes) {
                $every--;
                $streak = 0;
            }
        }
        if ($to !== $n) {
            $to = max($min, min($max, $to));
        }
        $out = ['batch_size' => $to, 'fast_streak' => $streak, 'every_minutes' => max(1, $every), 'trend' => $to > $n ? 'up' : ($to < $n ? 'down' : 'same')];
        $seconds = round($ms / 1000, 1);
        $notes = [];
        if ($to !== $n) {
            $notes[] = __('pms.fidelio_sync.resized', ['from' => $n, 'to' => $to, 'seconds' => $seconds]);
            Log::notice('Fidelio aktarımı: '.$c->entity.' partisi '.$seconds.' sn; parti '.$n.' → '.$to);
        }
        if ($every !== (int) $c->every_minutes) {
            $notes[] = __('pms.fidelio_sync.interval_shortened', ['from' => $c->every_minutes, 'to' => $every]);
        }
        if ($notes) {
            $out['last_note'] = implode(' ', $notes);
        }

        return $out;
    }

    /**
     * Partiyi okur, yazar ve imleci ilerletir.
     *
     * @return array<string, mixed> imleç güncellemesi
     */
    private function batch(int $propertyId, object $c, ?int $userId): array
    {
        $source = $this->source($propertyId);
        $phase = $c->phase ?: self::FIRST_PHASE[$c->entity];
        $limit = (int) $c->batch_size;
        $stopAt = $c->stop_at ? substr((string) $c->stop_at, 0, 10) : null;
        $rows = [];
        foreach ($source->page($c->entity, $phase, $c->last_key, $c->last_id, $limit, $stopAt) as $row) {
            $rows[] = $row;
        }
        $label = 'odbc:'.$c->entity.':'.$phase.($c->last_key ? ':<'.$c->last_key : '').($c->last_id ? '#'.$c->last_id : '');

        [$stats, $details, $records, $last] = match ($c->entity) {
            'profiles' => $this->profilePage($propertyId, $source, $rows, $phase, $label, $userId),
            'reservations' => $this->reservationPage($propertyId, $rows, $phase, $label, $userId),
            default => $this->entityPage($propertyId, $c->entity, $rows, $label, $userId),
        };
        $details += array_filter(['missing_codes' => $stats['missing_codes'] ?? [], 'skipped' => $stats['skipped_reasons'] ?? []]);

        $update = ['batches' => (int) $c->batches + 1, 'processed' => (int) $c->processed + $records, 'last_rows' => $records,
            'created' => (int) $c->created + (int) ($stats['created'] ?? 0), 'updated' => (int) $c->updated + (int) ($stats['updated'] ?? 0),
            'skipped' => (int) $c->skipped + (int) ($stats['skipped'] ?? 0), 'failed' => (int) $c->failed + (int) ($stats['failed'] ?? 0),
            'last_batch_id' => $stats['batch_id'] ?? null, 'details' => $details ? json_encode($details) : null];
        // Partiden az kayıt geldiyse aşama bitti (içeridekiler de sayfalı)
        $finished = $records < $limit;
        [$key, $id] = $last;
        if ($phase === 'undated' || $key === null) {
            $key = $c->last_key;   // tarihsiz aşama kimlikle ilerler; ulaşılan en eski tarih ekranda kalır
        }
        if (! $finished) {
            $update += ['last_key' => $key, 'last_id' => $id];
        } elseif ($next = ['dated' => 'undated', 'in_house' => 'keyed'][$phase] ?? null) {
            $update += ['phase' => $next, 'last_id' => null, 'last_key' => $phase === 'dated' ? $key : null];
        } else {
            $update += ['status' => 'done', 'last_key' => $key];
        }

        return $update;
    }

    /**
     * Profil partisi + bu profillerin kimlik bildirimleri (TC kimlik no, uyruk).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int, 3: array{0: ?string, 1: ?string}}
     */
    private function profilePage(int $propertyId, FidelioSource $source, array $rows, string $phase, string $label, ?int $userId): array
    {
        // Yeniden eskiye giderken birleştirme hedefi / ana kişi çoğu kez daha eskidir: partide yoksa önce kimlikle getirilir (bağlantı kopmasın)
        $inPage = array_flip(array_map(fn ($r) => trim((string) ($r['PROFILE_ID'] ?? '')), $rows));
        $refs = [];
        foreach ($rows as $r) {
            foreach (['MERGEDTO_PROFILE_ID', 'PRIMARY_CONTACT_ID'] as $column) {
                $v = trim((string) ($r[$column] ?? ''));
                if ($v !== '' && ! isset($inPage[$v])) {
                    $refs[] = ['ID' => $v];
                }
            }
        }
        $fetched = $refs ? $this->fetchMissingProfiles($propertyId, $source, $refs, ['ID'], $label, $userId) : 0;
        $stats = $this->importer->importFrom('profiles', $propertyId, $rows, $label, [], $userId);
        $details = array_filter(['profiles_fetched' => $fetched]) + $this->identities($propertyId, $source, array_column($rows, 'PROFILE_ID'), $label, $userId);
        $last = end($rows) ?: [];
        $key = $phase === 'dated' && $last ? FidelioImporter::dateTime((string) ($last['CREATIONDATE'] ?? '')) : null;

        return [$stats, $details, count($rows), [$key, $last ? (string) $last['PROFILE_ID'] : null]];
    }

    /**
     * Rezervasyon partisi (gece başına satır): rezervasyon sayısı ve en eski (geliş, kimlik) imleci.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int, 3: array{0: ?string, 1: ?string}}
     */
    private function reservationPage(int $propertyId, array $rows, string $phase, string $label, ?int $userId): array
    {
        $keys = [];
        foreach ($rows as $r) {
            $id = trim((string) ($r['RESERVATION_ID'] ?? ''));
            if ($id !== '') {
                $keys[$id] = FidelioImporter::dateTime((string) ($r['ARRIVALDATE'] ?? '')) ?? '0000-00-00 00:00:00';
            }
        }
        if (! $keys) {
            return [['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0], [], 0, [null, null]];
        }
        [$stats, $details] = $this->importRows($propertyId, $rows, $label, $userId);
        if ($phase === 'in_house') {   // içeridekiler kimlik sırasıyla sayfalanır: imleç en küçük kimlik
            $ids = array_map('intval', array_keys($keys));

            return [$stats, $details, count($keys), [null, (string) min($ids)]];
        }
        uksort($keys, fn ($a, $b) => [$keys[$a], strlen($a), $a] <=> [$keys[$b], strlen($b), $b]);
        $oldest = array_key_first($keys);

        return [$stats, $details, count($keys), [$keys[$oldest], (string) $oldest]];
    }

    /**
     * Sonraki varlıklar (kayıt arşivi) için yer: alt sınıf ya da sonraki sürüm.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int, 3: array{0: ?string, 1: ?string}}
     */
    protected function entityPage(int $propertyId, string $entity, array $rows, string $label, ?int $userId): array
    {
        throw new \InvalidArgumentException('Bilinmeyen varlık: '.$entity);
    }

    /**
     * PRO_GIYKIMBIL'den TC kimlik no ve uyruk. View yoksa ya da okunamazsa aktarım durmaz, dilim ayrıntısına not düşülür.
     *
     * @param  list<mixed>  $ids
     * @return array<string, mixed>
     */
    private function identities(int $propertyId, FidelioSource $source, array $ids, string $label, ?int $userId): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $ids), 'ctype_digit')));
        if (! $ids) {
            return [];
        }
        try {
            $s = $this->importer->importFrom('identities', $propertyId, $source->rowsByIds('identities', $ids), $label.':identities', [], $userId);

            return array_filter(['tc_added' => $s['tc_added'], 'nationality_set' => $s['nationality_set']]);
        } catch (Throwable $e) {
            return ['identities_error' => Str::limit($e->getMessage(), 200, '')];
        }
    }

    /**
     * Kesim günü: Fidelio'nun açık iş günü (son kapanan gün + 1); okunamazsa RS PMS iş günü. Okunan gün ayarlarda gösterilmek üzere saklanır.
     */
    private function cutoff(int $propertyId, FidelioSource $source): string
    {
        try {
            $closed = $source->closedDate();
        } catch (Throwable) {
            $closed = null;
        }
        if ($closed) {
            $this->remember($propertyId, ['fidelio_closed_date' => $closed]);

            return CarbonImmutable::parse($closed)->addDay()->toDateString();
        }

        return substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);
    }

    /**
     * Rezervasyon satırlarını yazar: eksik profiller (misafir, şirket, acenta) kimlikle getirilir → rezervasyonlar → ek misafirler
     * (eksik profilleriyle) → kimlik bildirimleri. Dilim aktarımı ve canlı eşitleme (Geçiş Merkezi) kullanır.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} sonuç ve ayrıntı
     */
    public function importRows(int $propertyId, array $rows, string $label, ?int $userId, ?string $cutoff = null, array $keep = []): array
    {
        $source = $this->source($propertyId);
        $settings = $this->settings($propertyId);
        $cutoff ??= $this->cutoff($propertyId, $source);
        $details = ['profiles_fetched' => $this->fetchMissingProfiles($propertyId, $source, $rows, ['PROFILE_ID', 'COMPANYNAME_ID', 'AGENTNAME_ID'], $label, $userId)];
        $stats = $this->importer->importFrom('reservations', $propertyId, $rows, $label, ['from' => $cutoff, 'with_cancelled' => (bool) $settings['with_cancelled'], 'keep' => $keep ?: null], $userId);
        $details['nights'] = $stats['nights'] ?? 0;

        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r['RESERVATION_ID'] ?? '')), $rows))));
        $guests = [];
        foreach ($ids ? $source->rowsByIds('guests', $ids) : [] as $row) {
            $guests[] = $row;
        }
        if ($guests) {
            $details['profiles_fetched'] += $this->fetchMissingProfiles($propertyId, $source, $guests, ['MULTIGUEST_PROFILE_ID'], $label, $userId);
            $g = $this->importer->importFrom('guests', $propertyId, $guests, $label.':guests', [], $userId);
            $details['guests'] = $g['created'];
        }
        $profileIds = [];
        foreach (array_merge($rows, $guests) as $r) {
            $profileIds[] = $r['PROFILE_ID'] ?? null;
            $profileIds[] = $r['MULTIGUEST_PROFILE_ID'] ?? null;
        }
        $details += $this->identities($propertyId, $source, $profileIds, $label, $userId);
        $details['cutoff'] = $cutoff;

        return [$stats, array_filter($details)];
    }

    /**
     * Satırlarda geçen ama RS PMS'e henüz gelmemiş profilleri (profil dilimi bittikten sonra açılanlar) kimlikle getirir.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    private function fetchMissingProfiles(int $propertyId, FidelioSource $source, array $rows, array $columns, string $label, ?int $userId): int
    {
        $wanted = [];
        foreach ($rows as $r) {
            foreach ($columns as $c) {
                $v = trim((string) ($r[$c] ?? ''));
                if ($v !== '' && ctype_digit($v)) {
                    $wanted[$v] = true;
                }
            }
        }
        if (! $wanted) {
            return 0;
        }
        $have = DB::table('pms_profiles')->where('legacy_system', FidelioImporter::SYSTEM)->whereIn('legacy_id', array_map('strval', array_keys($wanted)))->pluck('legacy_id')->flip();
        $missing = array_values(array_diff(array_map('strval', array_keys($wanted)), array_map('strval', array_keys($have->all()))));
        if (! $missing) {
            return 0;
        }
        $stats = $this->importer->importFrom('profiles', $propertyId, $source->rowsByIds('profiles', $missing), $label.':profiles', [], $userId);

        return (int) $stats['created'];
    }

    /**
     * Geçiş gecesi: RS PMS'e aktarılmış içerideki rezervasyonların Fidelio açık bakiyeleri (pencere başına tek devir kaydı, 6.4).
     * Aynı pencere ikinci kez yazılmaz.
     *
     * @return array<string, mixed>
     */
    public function balances(int $propertyId, ?int $userId = null): array
    {
        $ids = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->where('status', 'in_house')
            ->pluck('legacy_id')->map(fn ($id) => preg_replace('/-\d+$/', '', (string) $id))->unique()->values()->all();
        if (! $ids) {
            throw new \RuntimeException(__('pms.fidelio_sync.err_no_in_house'));
        }
        $s = $this->settings($propertyId);
        $stats = $this->importer->importFrom('balances', $propertyId, $this->source($propertyId)->rowsByIds('balances', $ids), 'odbc:balances',
            ['balance_code' => (string) $s['balance_code']], $userId);
        $result = array_intersect_key($stats, array_flip(['read', 'windows', 'posted', 'failed', 'fidelio_balance', 'imported_balance'])) + ['at' => now()->toDateTimeString()];
        $value = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);
        $value['balances_result'] = $result;
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);

        return $result + ['errors' => $stats['errors'] ?? []];
    }

    /** @param array<string, mixed> $values çalışma bilgisi (şifreye dokunmadan) */
    private function remember(int $propertyId, array $values): void
    {
        $row = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY);
        $value = array_replace((array) json_decode((string) (clone $row)->value('value'), true), $values);
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }
}
