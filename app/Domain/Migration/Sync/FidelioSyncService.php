<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NotedException;
use App\Domain\Migration\FidelioImporter;
use App\Support\Audit\Audit;
use App\Support\SafeError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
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

    /** Eşitlik sırası (runDue en uzun bekleyeni çalıştırır; eşit beklemede ilk). */
    public const ENTITIES = ['profiles', 'reservations'];

    /** Pencere stratejileri: kimlik aralığı (varsayılan; canlıda 200 kimlik 0,8 sn) ve tarih penceresi */
    public const STRATEGIES = ['id', 'date'];

    /** Varlığın kimlik ve tarih kolonu (pencere ve imleç) */
    public const COLUMNS = ['profiles' => ['PROFILE_ID', 'CREATIONDATE'], 'reservations' => ['RESERVATION_ID', 'ARRIVALDATE'], 'postings' => ['POSTING_ID', 'POSTING_DATE']];

    /** Kimlik penceresi genişliği sınırları; tarih penceresi gün sınırları; tarih penceresinin indiği en eski gün */
    public const MIN_SPAN = 50;

    public const MAX_SPAN = 100000;

    public const MIN_DAYS = 1;

    public const MAX_DAYS = 366;

    public const FLOOR_DATE = '1990-01-01';

    public const MAX_FAILURES = 3;

    /** Parti büyüklüğünün mutlak sınırları (ekranda varlık başına alt / üst sınır bunların içinde) */
    public const MIN_BATCH = 5;

    public const MAX_BATCH = 5000;

    /** Varlığın üst sınır varsayılanı (Varsayılan (Suite8): profil / rezervasyon 2000, kayıt arşivi 5000) */
    public const DEFAULT_MAX = ['profiles' => 2000, 'reservations' => 2000, 'postings' => 5000];

    /**
     * Varlığa özgü yeni imleç varsayılanları (otelin kararı): profil 1000'er, kendiliğinden büyümez (üst sınır 1000), aralığı kısalmaz
     * (en kısa aralık 5); Fidelio yavaşlarsa küçülür, sonra 1000'e geri büyür. Rezervasyon ve folyo 500'den, üst sınır 1000. Aralık tek yerden: Geçiş
     * Merkezi'ndeki aktarım aralığı (ayarlar every_minutes, varsayılan 5) bütün imleçlere yazılır.
     */
    public const ENTITY_DEFAULTS = ['profiles' => ['start_batch' => 1000, 'batch_size' => 1000, 'max_batch' => 1000, 'min_every_minutes' => 5],
        'reservations' => ['start_batch' => 500, 'batch_size' => 500, 'max_batch' => 1000], 'postings' => ['start_batch' => 500, 'batch_size' => 500, 'max_batch' => 1000]];

    /** Yeni imleçte ve parti büyüklüğü değişince kimlik penceresi en az bu kadar × parti (boşuna küçük pencere okunmaz) */
    public const SPAN_PER_BATCH = 2;

    /**
     * Aktarım sırası: varlık => önce en az bir kez bitmesi gereken varlık. Profil bitmeden rezervasyon başlatılamaz, zamanlayıcı da
     * çalıştırmaz (requireOrder, blockedBy). Rezervasyondan sonrakiler imleç değildir, finished() kuralını kendi kapılarında sorar: açık bakiye
     * (FidelioBalancesGate), folyo arşivi (FidelioFolioArchive::blocker), tamamlama (FidelioCompletion::reservationsFinished).
     */
    public const AFTER = ['reservations' => 'profiles'];

    /** Son partiler listesinde varlık başına tutulan satır */
    public const BATCH_LOG_KEEP = 500;

    /** Hızlı ve üst sınırdaki art arda bu kadar partiden sonra aralık bir dakika kısalır (en kısa aralığa dek) */
    public const FAST_STREAK = 3;

    /** Ekrandan ayarlanan varlık alanları */
    public const ENTITY_FIELDS = ['adaptive', 'start_batch', 'step', 'min_batch', 'max_batch', 'target_seconds', 'slow_seconds', 'every_minutes',
        'min_every_minutes', 'stop_at', 'quiet_from', 'quiet_to', 'strategy', 'start_id', 'start_date', 'span', 'window_days', 'in_house_days'];

    /** Varlığın ilk aşaması: rezervasyonda önce içerideki misafirler; sonra stratejinin aşaması (kimlik: id, tarih: dated) */
    public static function firstPhase(string $entity, string $strategy = 'id'): string
    {
        return $entity === 'reservations' ? 'in_house' : ($strategy === 'date' ? 'dated' : 'id');
    }

    /** Tarih stratejisinde ilk pencerenin (hariç) üst sınırı: elle girilmediyse yarın; rezervasyonda gelecek gelişler için 3 yıl sonrası */
    public static function defaultStartDate(string $entity): string
    {
        return ($entity === 'reservations' ? now()->addYears(3) : now()->addDay())->toDateString();
    }

    /** "running" bu kadar dakikadan eskiyse yarıda kalmış sayılır */
    public const STALE_MINUTES = 30;

    /** @var array<string, mixed> */
    public const DEFAULTS = ['dsn' => null, 'username' => null, 'password' => null, 'schema' => 'PROISV', 'encoding' => 'auto',
        // Bağlantı (Ayarlar → Fidelio aktarımı → Bağlantı): JDBC köprüsü varsayılan, ODBC seçenek (dsn / encoding yalnız ODBC'de)
        'driver' => 'jdbc', 'host' => null, 'port' => 1521, 'service' => null, 'service_form' => 'auto',
        'with_cancelled' => false, 'balance_code' => '879', 'auto' => false, 'balances_result' => null, 'every_minutes' => 5, 'last_run_at' => null,
        'fidelio_closed_date' => null, 'missing_views' => [], 'heartbeat_at' => null, 'lock_busy_since' => null, 'lock_busy_entity' => null];

    /** Sırası gelmiş parti kilidi bu kadar dakikadır dolu buluyorsa kart "sırada" der (bir dakikalık bekleme olağan: arşiv, eşitleme) */
    public const LOCK_BUSY_NOTICE_MINUTES = 3;

    /** Zamanlayıcı nabzı bundan eskiyse ekran uyarır (istekler sırada bekler) */
    public const HEARTBEAT_MINUTES = 3;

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
        $changed = array_keys(array_filter($new, fn ($v, $k) => ! in_array($k, ['last_run_at', 'balances_result', 'fidelio_closed_date', 'heartbeat_at'], true) && ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            // Şifre denetim kaydına yazılmaz
            Audit::record('settings', $propertyId, 'updated', null, ['changed' => $changed], self::KEY, $propertyId);
        }
        if (in_array('every_minutes', $changed, true)) {   // Geçiş Merkezi aralığı: bütün varlıklara
            $this->cursors($propertyId);
            $every = max(1, min(1440, (int) $new['every_minutes']));
            DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->update(['every_minutes' => $every, 'updated_at' => now()]);
            DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('min_every_minutes', '>', $every)->update(['min_every_minutes' => $every]);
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
            $own = self::ENTITY_DEFAULTS[$entity] ?? [];
            $start = (int) ($own['start_batch'] ?? 100);
            DB::table('pms_fidelio_sync_cursors')->insertOrIgnore(array_replace(['property_id' => $propertyId, 'entity' => $entity, 'phase' => self::firstPhase($entity),
                'every_minutes' => $every, 'max_batch' => self::DEFAULT_MAX[$entity] ?? 2000, 'start_batch' => $start, 'batch_size' => $start,
                'span' => max(200, self::SPAN_PER_BATCH * $start), 'created_at' => now(), 'updated_at' => now()], $own,
                ['min_every_minutes' => min($every, (int) ($own['min_every_minutes'] ?? 2))]));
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
        if (array_key_exists('in_house_days', $values) && $values['in_house_days'] === null) {
            unset($values['in_house_days']);   // yalnız rezervasyon formunda var
        }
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
        // Pencere partiye uyar (en az 2 × parti); elle verilen genişlik korunur
        $auto = (int) $c->span === max(200, self::SPAN_PER_BATCH * (int) $c->start_batch);   // şimdiki genişlik kendiliğinden verilmişti
        if (array_intersect(['start_batch', 'max_batch'], $changed) && ! in_array('span', $changed, true) && $auto) {
            $values['span'] = max((int) ($values['span'] ?? $c->span), self::SPAN_PER_BATCH * max((int) ($values['start_batch'] ?? $c->start_batch), $values['batch_size']));
        }
        // Strateji değişirse konum baştan; başlangıç kimliği / tarihi değişirse pencere oradan
        if (in_array('strategy', $changed, true)) {
            $values += ['phase' => self::firstPhase($entity, (string) $values['strategy']), 'last_key' => null, 'last_id' => null, 'window_to' => null];
        }
        if (in_array('start_id', $changed, true) && in_array($c->phase, ['id', 'undated'], true)) {
            $values += ['last_id' => null];
        }
        if (in_array('in_house_days', $changed, true) && $c->phase === 'in_house') {
            $values += ['in_house_ids' => null, 'last_id' => null];   // liste yeni aralıkla yeniden okunur
        }
        if (in_array('start_date', $changed, true) && $c->phase === 'dated') {
            $values += ['window_to' => null, 'last_key' => null, 'last_id' => null];
        }
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', null, ['entity' => $entity, 'changed' => $changed], self::KEY, $propertyId);
        }
        if (array_intersect(array_keys($values), self::POSITION)) {   // konum değişti: süren parti imleci ezmez
            $values['version'] = (int) $c->version + 1;
        }
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update($values + ['updated_at' => now()]);
    }

    /**
     * Varlık bir kez sonuna dek aktarıldı mı: durumu "bitti" ya da sonradan başlatılmış *Yenileri al* turunda (floor_id yalnız bitmiş
     * varlıkta dolar, yeniden başlatma siler). Açık bakiye kapısı, folyo arşivi ve tamamlama rezervasyon için aynı kuralı sorar.
     */
    public static function finished(int $propertyId, string $entity): bool
    {
        $c = DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('entity', $entity)->first(['status', 'floor_id']);

        return $c !== null && ($c->status === 'done' || $c->floor_id !== null);
    }

    /**
     * Varlık en az bir kez sonuna dek aktarıldı mı: sonradan en yeniden başlatılsa da evet (first_done_at), çünkü kayıtlar RS PMS'tedir.
     * Eski bir denemeden kalan işaret tek başına yetmez: aktarılmış kayıt da aranır (sıfırlama imleci de siler, docs/15 §15.14 a).
     */
    public static function everFinished(int $propertyId, string $entity): bool
    {
        return self::finished($propertyId, $entity)
            || (DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('entity', $entity)->whereNotNull('first_done_at')->exists()
                && DB::table('pms_'.$entity)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->exists());
    }

    /** Varlığın beklediği önceki varlık; beklemiyorsa null. Önceki varlığın bir kez bitmesi yeter. */
    public function blockedBy(int $propertyId, string $entity): ?string
    {
        $before = self::AFTER[$entity] ?? null;

        return $before === null || self::everFinished($propertyId, $before) ? null : $before;
    }

    /** Sırası gelmemiş varlık çalıştırılmaz. */
    public function requireOrder(int $propertyId, string $entity): void
    {
        if ($this->blockedBy($propertyId, $entity) !== null) {
            throw new NotedException('pms.fidelio_sync.order_'.$entity);
        }
    }

    /** İşlem varlığı çalıştırır mı (durdurulmuş varlıkta "en yeniden" yalnız konumu sıfırlar, başlatmaz). */
    private static function starts(string $action, object $c): bool
    {
        return in_array($action, ['start', 'resume', 'catchup'], true) || ($action === 'restart' && $c->status !== 'stopped');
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
        if (self::starts($action, $c)) {
            $this->requireOrder($propertyId, $entity);
        }
        $update = match ($action) {
            'start', 'resume' => ['status' => 'active', 'failures_in_row' => 0, 'last_error' => null],
            'pause' => ['status' => 'stopped'],
            // İçerideki misafir geçişini atla (yavaşsa): kimlik / tarih pencereleri bu rezervasyonları da getirir
            'skip_in_house' => $c->phase === 'in_house'
                ? ['phase' => self::firstPhase('profiles', (string) $c->strategy), 'last_id' => null, 'last_key' => null, 'in_house_ids' => null]
                : throw new \InvalidArgumentException(__('pms.fidelio_sync.err_skip_in_house')),
            // Yenileri al: önceki başlangıçtan büyük (aktarım sürerken açılmış) kayıtlar; en büyük kimlik yeniden okunur
            'catchup' => $c->status === 'done' && $c->strategy === 'id' && $c->start_id !== null   // yalnız bitmiş varlıkta (ekranla aynı kural)
                ? ['status' => 'active', 'phase' => 'id', 'floor_id' => $c->start_id, 'start_id' => null, 'last_id' => null, 'failures_in_row' => 0, 'last_error' => null]
                : throw new \InvalidArgumentException(__('pms.fidelio_sync.err_catchup')),
            // En yeniden: elle verilmiş başlangıç kimliği / tarihi de silinir, en büyük kimlik (en yeni tarih) yeniden okunur
            'restart' => ['status' => $c->status === 'stopped' ? 'stopped' : 'active', 'phase' => self::firstPhase($entity, (string) $c->strategy), 'last_key' => null, 'last_id' => null,
                'start_id' => null, 'start_date' => null,
                'window_to' => null, 'floor_id' => null, 'windows' => 0, 'window_ms_total' => 0, 'in_house_ids' => null,
                'failures_in_row' => 0, 'last_error' => null, 'last_note' => null, 'batches' => 0, 'processed' => 0, 'created' => 0, 'updated' => 0,
                'skipped' => 0, 'failed' => 0, 'duration_ms_total' => 0, 'details' => null, 'batch_size' => max((int) $c->min_batch, min((int) $c->max_batch, (int) $c->start_batch)),
                'fast_streak' => 0, 'trend' => null, 'stats_cutoff' => null, 'pending' => null],   // yeni aktarım: konaklama geçmişi kesimi yeniden okunur
            default => throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action),
        };
        if ($c->status === 'running' && $action !== 'pause') {
            unset($update['status']);   // süren parti bitince durumu kendisi yazar
        }
        if (array_intersect(array_keys($update), self::POSITION)) {
            $update['version'] = DB::raw('version + 1');   // süren parti imleci ezmez
        }
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update($update + ['updated_at' => now()]);
        Audit::record('settings', $propertyId, 'fidelio_sync_'.$action, null, ['entity' => $entity], self::KEY, $propertyId);
    }

    /** Hafif bağlantı denemesi (sayım yok). */
    public function ping(int $propertyId): array
    {
        return $this->source($propertyId)->ping();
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
        $fromIds = false;
        // Sayım yoksa kimlik penceresinde kalan kimliklerden tahmin: taranan aralıktaki doluluk oranıyla (sayım sorgusu yok)
        if ($remaining === null && $c->start_id !== null && in_array($c->phase, ['id', 'undated'], true) && $c->status !== 'done') {
            $floor = $c->floor_id !== null ? (int) $c->floor_id : 0;
            $upper = $c->last_id !== null ? (int) $c->last_id : (int) $c->start_id + 1;
            $scanned = (int) $c->start_id + 1 - $upper;
            $density = $scanned > 0 && (int) $c->processed > 0 ? min(1.0, (int) $c->processed / $scanned) : 1.0;
            $remaining = (int) round(max(0, $upper - 1 - $floor) * $density);
            $fromIds = true;
        }

        $began = $c->last_run_at ? CarbonImmutable::parse($c->last_run_at)->subMilliseconds((int) $c->last_duration_ms) : null;

        return [
            'percent' => $remaining !== null && (int) $c->processed + $remaining > 0 ? round(100 * (int) $c->processed / ((int) $c->processed + $remaining), 1) : ($c->status === 'done' ? 100.0 : null),
            // Sıradaki parti: başlangıçtan aralık sonra (zamanlayıcı dakikada bir bakar); durmuş / bitmiş varlıkta yok
            'next_at' => in_array($c->status, ['active', 'running'], true)
                ? ($began ? $began->addMinutes(max(1, (int) $c->every_minutes))->max(now()) : now()) : null,
            'per_hour' => round($perHour, 1), 'remaining' => $remaining, 'window_hours' => $window, 'from_ids' => $fromIds,
            // En düşük Fidelio no'su bilinmiyorsa (alt sınır yok) kimlikten tahmin 0'a kadar sayar: üst sınırdır. En düşük no okunmaz
            // (view'da MIN tam tarama olur, canlı aktarımın yükü artardı); kart "en çok" der, kesin sayı Toplamı say ile
            'upper_bound' => $fromIds && $c->floor_id === null,
            'eta_hours' => $remaining !== null && $perHour > 0 && $c->status !== 'done' ? round($remaining / $perHour, 1) : null,
            'measured_per_hour' => $c->duration_ms_total > 0 ? round($c->processed / ($c->duration_ms_total / 3_600_000)) : null,
            'window_ms_avg' => (int) $c->windows > 0 ? (int) round((int) $c->window_ms_total / (int) $c->windows) : null,
            'oldest' => $c->last_key ? substr((string) $c->last_key, 0, 10) : ($c->phase === 'dated' && $c->window_to ? substr((string) $c->window_to, 0, 10) : null),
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
     * Zamanlayıcıdan (her dakika): Geçiş Merkezi gölge kipte ve otomatik açıkken, aralığı dolmuş ve penceresi açık etkin varlıklardan
     * **en uzun süredir bekleyenin** bir partisi. Aynı anda tek parti (kilit); başka parti sürüyorsa hiçbir şey yapmaz.
     *
     * Adil sıra: vadesi gelen ilk varlık hep profil olsaydı, profil partisi aralığından uzun sürdüğünde (5 dk'da 1000 profil) her dakika
     * yine profil vadeli olur, rezervasyon ve folyo aç kalırdı. Bekleme = şimdi − (son partinin başı + aralık); hiç çalışmamış varlık en
     * çok beklemiş sayılır; eşitlikte ENTITIES sırası (profil önce). Önceki varlığı bitmemiş varlık çalışmaz (AFTER). Profil bittikten sonra
     * Fidelio'da açılmış profil, rezervasyonuyla birlikte kimliğiyle okunur (readMissingProfiles).
     */
    public function runDue(int $propertyId, ?int $userId = null): ?object
    {
        if (! MigrationSettings::for($propertyId)->shadow() || ! $this->settings($propertyId)['auto']) {
            return null;
        }
        $this->releaseStale($propertyId);
        $best = $this->dueCursor($propertyId);
        if (! $best) {
            return null;
        }
        $c = $this->runIsolated($propertyId, $best->entity, $userId);
        // Geçiş provası: kilit doluysa (başka parti, eşitleme, arşiv ya da ölen sürecin kilidi) kart takılmış gibi görünmesin; ne zamandan
        // beri beklediği kaydedilir, parti çalışınca silinir
        $busy = $this->settings($propertyId)['lock_busy_since'];
        if ($c === null && $busy === null) {
            $this->remember($propertyId, ['lock_busy_since' => now()->toDateTimeString(), 'lock_busy_entity' => $best->entity]);
        } elseif ($c !== null && $busy !== null) {
            $this->remember($propertyId, ['lock_busy_since' => null, 'lock_busy_entity' => null]);
        }

        return $c;
    }

    /** Sırası gelmiş imleç (en uzun bekleyen) ya da null. Folyo arşivi bununla aktarım partisine yol verir. */
    public function dueCursor(int $propertyId): ?object
    {
        $s = $this->settings($propertyId);
        if (! MigrationSettings::for($propertyId)->shadow() || ! $s['auto']) {
            return null;
        }
        $best = null;
        $bestWait = null;
        foreach ($this->cursors($propertyId)->values() as $c) {
            // Aralık partinin başından sayılır: aralıktan uzun süren parti bitince sıradaki dakikada başlar (sürerken kilit ikincisini engeller)
            $began = $c->last_run_at ? CarbonImmutable::parse($c->last_run_at)->subMilliseconds((int) $c->last_duration_ms) : null;
            $dueAt = $began?->addMinutes(max(1, (int) $c->every_minutes))->subSeconds(20);
            $due = $dueAt === null || $dueAt->lte(now());
            if ($c->status !== 'active' || ! $due || ! self::inWindow($c->quiet_from, $c->quiet_to) || $this->blockedBy($propertyId, $c->entity) !== null) {
                continue;
            }
            $wait = $dueAt === null ? PHP_INT_MAX : (int) $dueAt->diffInSeconds(now(), true);
            if ($bestWait === null || $wait > $bestWait) {   // eşitlikte önceki (ENTITIES sırası) kalır
                [$best, $bestWait] = [$c, $wait];
            }
        }

        return $best;
    }

    /** Takılı kalmış partiyi (çalışan süreç düştü) yarıda kalmış sayar. */
    private function releaseStale(int $propertyId): void
    {
        $stale = DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('status', 'running')
            ->where('running_since', '<', now()->subMinutes(self::STALE_MINUTES))->get();
        foreach ($stale as $c) {   // af: yarıda kalan parti "Son partiler"de "yarım kaldı" olarak, gerçekten yazdığıyla
            $w = $this->attemptWritten($propertyId, $c, null);
            DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->where('status', 'running')
                ->update(['status' => 'active', 'running_since' => null, 'last_error' => MigrationNote::make('pms.fidelio_sync.stale_released', ['minutes' => self::STALE_MINUTES]), 'last_rows' => $w['created'], 'updated_at' => now()]);
            $this->range = $w['range'];
            $this->readMs = 0;
            $this->logBatch($propertyId, $c, CarbonImmutable::parse($c->running_since), ['last_error' => MigrationNote::make('pms.fidelio_sync.stale_released', ['minutes' => self::STALE_MINUTES])],
                (int) CarbonImmutable::parse($c->running_since)->diffInMilliseconds(now(), true), false, $w, 'aborted');
        }
    }

    /**
     * af: hata veren ya da yarıda kalan denemenin gerçekten yaptığı (beginWrite izinden): okunan kimlik sayısı, bu denemede açılan kayıt
     * sayısı (iz yazıldığında RS PMS'te olmayıp şimdi olanlar) ve kimlik aralığı. Yazmaya başlamadan biten denemede sıfır. Güncellenen
     * kayıtlar ayırt edilemez (önceden de vardı); sayılmaz.
     *
     * @return array{read: int, created: int, range: array{0: ?string, 1: ?string}}
     */
    private function attemptWritten(int $propertyId, object $c, ?string $pendingBefore): array
    {
        $none = ['read' => 0, 'created' => 0, 'range' => [null, null]];
        $now = DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->value('pending');
        if ($now === null || $now === $pendingBefore) {
            return $none;
        }
        $p = (array) json_decode((string) $now, true);
        $ids = array_values(array_map('strval', (array) ($p['ids'] ?? [])));
        if (! $ids) {
            return $none;
        }
        $created = count(array_diff($this->existingLegacy($propertyId, $c->entity, $ids), array_map('strval', (array) ($p['before'] ?? []))));
        $numbers = array_map('intval', array_filter($ids, 'ctype_digit'));

        return ['read' => count($ids), 'created' => $created, 'range' => $numbers ? [(string) min($numbers), (string) max($numbers)] : [null, null]];
    }

    /** Bu kolonlardan biri ekrandan değişirse imleç sürümü artar (konum / sayaç) */
    private const POSITION = ['phase', 'last_key', 'last_id', 'window_to', 'floor_id', 'start_id', 'in_house_ids', 'strategy', 'processed'];

    /** Parti aktarımı ve canlı eşitleme (Geçiş Merkezi) aynı kilidi kullanır: aynı tesiste ikisi aynı anda yazmaz. */
    public static function lockKey(int $propertyId): string
    {
        return 'fidelio-sync:'.$propertyId;
    }

    /** Deneme partisinin okuması: kesim günü ve eksik view notu kaydedilmez */
    private bool $dryRead = false;

    /** Deneme partisinde okunan profil sayısı */
    public const TRIAL_ROWS = 100;

    /**
     * Deneme partisi: en yeni TRIAL_ROWS profili okur ve gerçek partinin yolundan (profil, kimlik, bağ, kart, istatistik) aktarır, sonra
     * tüm işlemi geri alır. Hiçbir şey yazılmaz (imleç, veri farkı, aktarım kaydı dahil). Sonuç: okunan, yeni, güncellenen, korunan
     * (RS PMS'te değişmiş: profil ya da alt kaydı), kesilen, hatalı ve ilk hatalar. Aktarım ya da canlı eşitleme sürerken çalışmaz.
     *
     * @return array<string, mixed>
     */
    public function trial(int $propertyId, ?int $userId = null, ?string $owner = null): array
    {
        $lock = $owner !== null ? Cache::restoreLock(self::lockKey($propertyId), $owner) : Cache::lock(self::lockKey($propertyId), self::LOCK_SECONDS);
        if ($owner !== null ? ! $lock->isOwnedByCurrentProcess() : ! $lock->get()) {
            return ['busy' => true];
        }
        try {
            $source = $this->source($propertyId);
            $c = $this->cursor($propertyId, 'profiles');
            $rows = [];
            $start = $source->maxId('profiles');
            $upper = $start === null ? null : (string) ((int) $start + 1);
            $span = max(self::MIN_SPAN, (int) $c->span);
            for ($i = 0; $upper !== null && (int) $upper > 0 && count($rows) < self::TRIAL_ROWS && $i < 20; $i++) {   // en çok 20 pencere
                foreach ($source->page('profiles', ['strategy' => 'id', 'upper' => $upper, 'span' => $span], self::TRIAL_ROWS - count($rows)) as $row) {
                    $rows[] = $row;
                }
                $upper = (string) ((int) $upper - $span);
                $span = min(self::MAX_SPAN, $span * 2);
            }
            $started = hrtime(true);
            $out = ['read' => count($rows), 'created' => 0, 'updated' => 0, 'protected' => 0, 'truncated' => 0, 'failed' => 0, 'errors' => []];
            $this->dryRead = true;   // deneme: okuma da iz bırakmaz (kesim günü, eksik view notu)
            try {
                $plan = $this->readProfilePage($propertyId, $source, $rows);   // Oracle okuması işlem dışında
            } finally {
                $this->dryRead = false;
            }
            DB::beginTransaction();
            try {
                [$stats, $details] = $this->writePlan($propertyId, $plan, 'trial:profiles', $userId);
                $out = ['read' => count($rows), 'created' => (int) $stats['created'], 'updated' => (int) $stats['updated'],
                    'protected' => (int) ($stats['protected'] ?? 0) + (int) ($stats['skipped_reasons']['changed_in_rs_pms'] ?? 0),
                    'truncated' => (int) ($stats['truncated'] ?? 0), 'failed' => (int) $stats['failed'],
                    'skipped' => (int) $stats['skipped'] - (int) ($stats['skipped_reasons']['changed_in_rs_pms'] ?? 0),
                    'errors' => array_slice($stats['errors'] ?? [], 0, 5), 'details' => array_filter($details)];
            } catch (Throwable $e) {
                $out['failed'] = count($rows);
                $out['errors'] = [Str::limit(SafeError::of($e), 300)];
            } finally {
                DB::rollBack();   // deneme: hiçbir şey kalmaz
            }

            return $out + ['ms' => (int) round((hrtime(true) - $started) / 1_000_000), 'at' => now()->toDateTimeString()];
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /** Bir partinin kesin süre sınırı (sn): ayrı süreç bu sürede bitmezse durdurulur. pdo_odbc sorgu zaman aşımını uygulamaz (docs/06). */
    public const HARD_SECONDS = 900;

    /**
     * Yavaş view okuma bütçesi (sn): partinin başından bu süre dolduktan sonra yeni bir konaklama özeti sorgusu (PRO_ISV_RESERVATIONREVENUE,
     * otelde sorgu başına ~53 sn, 62–100 kimlikte aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti) başlatılmaz; parti okunan yerde güvenle bölünür (kalan rezervasyonlar sonraki partide, imleç onların
     * önünde kalır). Kesin sınırın yarısı: yazmaya ve öteki okumalara pay kalır, parti kesin sınırda öldürülüp yeniden denenmez.
     */
    public const READ_BUDGET_SECONDS = 450;

    /** Testte gerçek beklemeden süre: milisaniye döndüren saat (null: hrtime) */
    public static ?\Closure $clock = null;

    public static function clockMs(): float
    {
        return self::$clock !== null ? (float) (self::$clock)() : hrtime(true) / 1_000_000;
    }

    /** Kilit süresi her zaman kesin sınırdan uzun: çocuk süreç yaşadıkça kilit düşmez (Y5) */
    public const LOCK_SECONDS = self::HARD_SECONDS + 300;

    /** Testte süreç yerine çağrılan (komut, süre) → çıkış kodu, zaman aşımında null */
    public static ?\Closure $runner = null;

    /** Partiyi ayrı süreçte çalıştır (testte kapalı; elle açılabilir) */
    public static ?bool $isolate = null;

    /**
     * Partiyi kendi PHP sürecinde, kesin süre sınırıyla çalıştırır (zamanlayıcı, ekrandaki "Şimdi bir parti aktar", --next). Kilit bu
     * süreçte alınır ve çocuk süreç yaşadıkça tutulur: kilit süresi kesin sınırdan uzundur, çocuk kilidi sahip anahtarıyla devralır
     * (kendisi almaz, bırakmaz). Sınır aşılırsa süreç durdurulur, açık işlem veritabanınca geri alınır, imlece hata yazılır.
     */
    public function runIsolated(int $propertyId, string $entity, ?int $userId = null): ?object
    {
        if (! (self::$isolate ?? ! app()->runningUnitTests())) {
            return $this->runBatch($propertyId, $entity, $userId);
        }
        $lock = Cache::lock(self::lockKey($propertyId), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }
        try {
            $pending = $this->cursor($propertyId, $entity)->pending;   // af: çocuk ölürse bu denemenin yazdığı izden bulunur
            $code = $this->child(['pms:fidelio-batch', (string) $propertyId, $entity, '--owner='.$lock->owner()] + ($userId ? [4 => '--user='.$userId] : []));
            if ($code !== 0) {
                $this->childFailed($propertyId, $entity, $code, $pending);
            }

            return $this->cursor($propertyId, $entity);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ayrı sürecin başarısız bitişi (Y4): kesin sınır (null), çökme ya da sinyal (sıfırdan farklı her kod) partinin hatası sayılır:
     * sayaç artar, parti yarıya iner, üçüncüde duraklar, metin ekrana yazılır; imleç "çalışıyor"da kalmaz, konumu ilerlemez.
     */
    public function childFailed(int $propertyId, string $entity, ?int $code, ?string $pendingBefore = null): string
    {
        $message = $code === null ? MigrationNote::make('pms.fidelio_sync.hard_limit', ['seconds' => self::HARD_SECONDS]) : MigrationNote::make('pms.fidelio_sync.child_failed', ['code' => $code]);
        $c = $this->cursor($propertyId, $entity);
        $failures = (int) $c->failures_in_row + 1;
        $before = $c->status === 'running' ? 'active' : $c->status;
        // af: kesin sınır ya da sinyal (öldürüldü: 128 + sinyal) yarım kaldı, başka çıkış kodu hata; kayıt sayısı gerçekten yazılan
        $w = $this->attemptWritten($propertyId, $c, $pendingBefore);
        $startedAt = $c->running_since ? CarbonImmutable::parse($c->running_since) : CarbonImmutable::now();
        $ms = (int) $startedAt->diffInMilliseconds(now(), true);
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['failures_in_row' => $failures, 'running_since' => null, 'last_run_at' => now(),
            'status' => $failures >= self::MAX_FAILURES ? 'paused' : (in_array($before, ['stopped', 'done'], true) ? $before : 'active'),
            'batch_size' => max(max(self::MIN_BATCH, (int) $c->min_batch), min((int) $c->batch_size, intdiv((int) $c->batch_size, 2))),
            'last_error' => $message, 'last_rows' => $w['created'], 'last_duration_ms' => $ms, 'updated_at' => now()]);
        [$this->range, $this->readMs] = [$w['range'], 0];
        $this->logBatch($propertyId, $c, $startedAt, ['last_error' => $message], $ms, false, $w, $code === null || $code >= 128 ? 'aborted' : 'failed');
        Log::warning('Fidelio aktarımı: '.$entity.' partisinin süreci başarısız bitti: '.MigrationNote::render($message));

        return $message;
    }

    /** Ayrı süreçte artisan komutu, kesin sınırla. @param list<string> $args @return ?int çıkış kodu; süre aşıldıysa null */
    public function child(array $args): ?int
    {
        return $this->spawn(array_merge([self::phpBinary(), base_path('artisan')], array_values($args)), self::HARD_SECONDS);
    }

    /** Çocuk sürecin PHP'si: yapılandırmadan (config/services.php fidelio_sync.php_binary), yoksa PhpExecutableFinder, yoksa bu süreçinki. */
    public static function phpBinary(): string
    {
        $configured = (string) config('services.fidelio_sync.php_binary');

        return $configured !== '' ? $configured : ((new PhpExecutableFinder)->find(false) ?: PHP_BINARY);
    }

    /** Zamanlayıcı nabzı (her dakika, CLI) */
    public function beat(int $propertyId): void
    {
        $this->remember($propertyId, ['heartbeat_at' => now()->toDateTimeString()]);
    }

    /**
     * @param  list<string>  $cmd
     * @return ?int çıkış kodu; süre aşıldıysa null (süreç durduruldu); sinyalle öldüyse 128 + sinyal (kill -9 → 137, inceleme A3)
     */
    protected function spawn(array $cmd, int $seconds): ?int
    {
        if (self::$runner) {
            return (self::$runner)($cmd, $seconds);
        }
        $process = new Process($cmd, base_path(), null, null, $seconds);
        try {
            return $process->run();
        } catch (ProcessTimedOutException) {
            return null;   // run() süreci durdurdu (SIGTERM, sonra SIGKILL)
        } catch (ProcessSignaledException $e) {
            return 128 + $e->getSignal();   // dışarıdan öldürüldü (OOM, kill -9): hata, imleç ve istek hemen kapanır
        }
    }

    /**
     * Bir parti (zamanlayıcı ya da ekrandan "Şimdi bir parti aktar"). Kilit alınamazsa (başka parti sürüyor) null.
     * Satırlar önce okunur, sonra yazılır: okuma yarıda koparsa hiçbir şey yazılmaz ve imleç ilerlemez.
     * $owner: ayrı süreçte, üst sürecin aldığı kilidin sahip anahtarı (kilit devralınır, bırakılmaz).
     */
    public function runBatch(int $propertyId, string $entity, ?int $userId = null, ?string $owner = null): ?object
    {
        $lock = $owner !== null ? Cache::restoreLock(self::lockKey($propertyId), $owner) : Cache::lock(self::lockKey($propertyId), self::STALE_MINUTES * 60);
        if ($owner !== null ? ! $lock->isOwnedByCurrentProcess() : ! $lock->get()) {
            return null;   // kilit yok ya da başkasının
        }
        try {
            $c = $this->cursor($propertyId, $entity);
            if ($c->status === 'done') {
                return $c;
            }
            $before = $c->status === 'running' ? 'active' : $c->status;
            DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['status' => 'running', 'running_since' => now(), 'updated_at' => now()]);
            $started = hrtime(true);
            $startedAt = now();
            $update = [];
            $written = null;
            [$this->readMs, $this->range] = [0, [null, null]];
            try {
                $update = $this->batch($propertyId, $c, $userId);
                $update += ['failures_in_row' => 0, 'last_error' => null,
                    'status' => ($update['status'] ?? null) === 'done' ? 'done' : ($before === 'stopped' ? 'stopped' : 'active')];
            } catch (Throwable $e) {
                $failures = (int) $c->failures_in_row + 1;
                $this->writing = null;
                $written = $this->attemptWritten($propertyId, $c, $c->pending);   // af: kartta önceki partinin sayısı kalmasın; yazılan kadar
                $this->range = $this->range[0] !== null ? $this->range : $written['range'];
                $update = ['failures_in_row' => $failures, 'last_error' => Str::limit(SafeError::of($e), 490, ''), 'last_rows' => $written['created'],
                    'status' => $failures >= self::MAX_FAILURES ? 'paused' : ($before === 'stopped' ? 'stopped' : 'active')];
                Log::warning('Fidelio aktarımı: '.$entity.' partisi hata verdi ('.$failures.'/'.self::MAX_FAILURES.'): '.SafeError::of($e));
            }
            if (($update['status'] ?? null) === 'done') {
                $update['first_done_at'] = $c->first_done_at ?? now();
            }
            $ms = (int) round((hrtime(true) - $started) / 1_000_000);
            $update += ['last_duration_ms' => $ms, 'duration_ms_total' => (int) $c->duration_ms_total + $ms, 'last_run_at' => now(), 'running_since' => null, 'updated_at' => now()];
            $ok = ! isset($update['failures_in_row']) || $update['failures_in_row'] === 0;
            $update += $this->resize($c, $ms, $ok, (int) ($update['last_rows'] ?? 0), (int) ($update['failures_in_row'] ?? 0), $this->readMs);
            // Parti sürerken duraklatıldıysa duraklatılmış kalır
            if (($update['status'] ?? null) === 'active' && DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->value('status') === 'stopped') {
                $update['status'] = 'stopped';
            }
            // Yalnız okunan sürüm duruyorsa: parti sürerken en yeniden başlatma / başlangıç / strateji değiştiyse o kazanır, parti imleci ezmez
            if (DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->where('version', (int) $c->version)->update($update) === 0) {
                $now = DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->first();
                DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['running_since' => null, 'last_run_at' => now(), 'updated_at' => now(),
                    'status' => $now->status === 'running' ? ($before === 'stopped' ? 'stopped' : 'active') : $now->status,
                    'last_note' => MigrationNote::make('pms.fidelio_sync.discarded')]);
                $ok = null;
            }
            $this->logBatch($propertyId, $c, $startedAt, $update, $ms, $ok, $written);
            $this->remember($propertyId, ['last_run_at' => now()->toDateTimeString()]);

            return DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->first();
        } finally {
            if ($owner === null) {
                $lock->release();   // devralınan kilidi üst süreç bırakır
            }
        }
    }

    /**
     * Uyarlanır parti büyüklüğü (docs/06 §6.6). Varsayılan (Suite8): hızlı (hedef süreden kısa) ve dolu partiden sonra adım kadar büyür,
     * okuma hedefin yarısından kısaysa ikiye katlanır (üst sınıra dek; küçülmüş parti başlangıç büyüklüğüne dek de ikiye katlanır); hedefi aşınca ×0,75; yavaş parti sınırını aşınca ya da hata olunca yarıya; hiçbir zaman alt sınırın altına inmez.
     * Uyarlama kapalıyken büyüklük sabittir: başarılı parti süre yüzünden küçülmez (yavaş parti sınırı yalnız uyarlamada); yalnız tekrarlayan
     * hata (ikinci hatada) yarıya indirir (koruma). Büyüklük üst sınırdayken art arda
     * hızlı partilerde aralık bir dakika kısalır (en kısa aralığa dek).
     *
     * @return array<string, mixed> imleç güncellemesi
     */
    private function resize(object $c, int $ms, bool $ok, int $rows, int $failures = 0, ?int $readMs = null): array
    {
        $read = $readMs ?? $ms;   // hedef Fidelio okumasıyla karşılaştırılır (yazma süresi Fidelio'ya yük değil); yavaş parti sınırı toplamla
        $n = (int) $c->batch_size;
        $min = max(self::MIN_BATCH, (int) $c->min_batch);
        $max = max($min, min(self::MAX_BATCH, (int) $c->max_batch));
        $adaptive = (bool) $c->adaptive;
        $target = (int) $c->target_seconds * 1000;
        $streak = 0;
        $every = (int) $c->every_minutes;
        $to = $n;
        // Hata: ilk seferde aynı büyüklükle yeniden denenir, tekrarında yarıya (satır tavanı / zaman aşımı küçük partide geçer)
        if ((! $ok && $failures >= 2) || ($adaptive && $ms > (int) $c->slow_seconds * 1000)) {
            $to = intdiv($n, 2);
        } elseif ($adaptive && $read > $target) {
            $to = (int) round($n * 0.75);
        } elseif ($adaptive && $ok && $read < $target && $rows >= $n && $c->phase !== 'in_house') {
            // Küçülmüş parti başlangıç büyüklüğüne ikiye katlanarak döner (geçici yavaşlık günlerce sürmesin). Başlangıçtan tavana: okuma
            // hedefin yarısından kısaysa ikiye katlanır (iki katı da hedefe sığar; 500 → 1000 bir partide, 50 adım değil), değilse adım adım
            $start = min($max, (int) $c->start_batch);
            $to = $n < $start ? min($start, $n * 2) : ($read * 2 < $target ? $n * 2 : $n + max(1, (int) $c->step));
            if ($n >= $max && ($streak = (int) $c->fast_streak + 1) >= self::FAST_STREAK && $every > (int) $c->min_every_minutes) {
                $every--;
                $streak = 0;
            }
        }
        if ($to !== $n) {
            $to = $to < $n ? min($n, max($min, $to)) : max($min, min($max, $to));   // küçülme hiçbir zaman büyütmez (alt sınırın altındaki elle parti)
        }
        $out = ['batch_size' => $to, 'fast_streak' => $streak, 'every_minutes' => max(1, $every), 'trend' => $to > $n ? 'up' : ($to < $n ? 'down' : 'same')];
        $seconds = round($ms / 1000, 1);
        $notes = [];
        if ($to !== $n) {
            $notes[] = MigrationNote::make('pms.fidelio_sync.resized', ['from' => $n, 'to' => $to, 'seconds' => $seconds, 'read' => round($read / 1000, 1)]);
            Log::notice('Fidelio aktarımı: '.$c->entity.' partisi '.$seconds.' sn; parti '.$n.' → '.$to);
        }
        if ($every !== (int) $c->every_minutes) {
            $notes[] = MigrationNote::make('pms.fidelio_sync.interval_shortened', ['from' => $c->every_minutes, 'to' => $every]);
        }
        if ($notes) {
            $out['last_note'] = implode(' ', $notes);
        }

        return $out;
    }

    /** Bu partide Fidelio (Oracle) okumalarına geçen süre (ms): küçülme kararı buna bakar */
    private int $readMs = 0;

    /** @var array{0: ?string, 1: ?string} bu partinin kimlik aralığı (en küçük, en büyük) */
    private array $range = [null, null];

    /** Oracle okumasını ölçer (okuma süresi toplamına ekler). @template T @param \Closure(): T $read @return T */
    private function reading(\Closure $read): mixed
    {
        $started = hrtime(true);
        try {
            return $read();
        } finally {
            $this->readMs += (int) round((hrtime(true) - $started) / 1_000_000);
        }
    }

    /**
     * Son partiler listesi: parti başına bir satır (saat, kimlik aralığı, sayılar, Fidelio okuma ve toplam süre, sonuç). Varlık başına son
     * BATCH_LOG_KEEP satır tutulur.
     *
     * af: hata veren / yarıda kalan partinin satırında okunan ve yeni, o denemenin gerçekten yaptığıdır ($written, attemptWritten);
     * sonuç "failed" (hata) ya da "aborted" (yarım kaldı: öldürüldü, kesin sınır, takılı kaldı).
     *
     * @param  array<string, mixed>  $update
     * @param  ?array{read: int, created: int, range: array{0: ?string, 1: ?string}}  $written
     */
    private function logBatch(int $propertyId, object $c, \DateTimeInterface $startedAt, array $update, int $ms, ?bool $ok, ?array $written = null, ?string $result = null): void
    {
        $id = DB::table('pms_fidelio_sync_batches')->insertGetId(['property_id' => $propertyId, 'entity' => $c->entity, 'phase' => $c->phase,
            'started_at' => $startedAt, 'finished_at' => now(), 'id_from' => $this->range[0], 'id_to' => $this->range[1], 'batch_size' => (int) $c->batch_size,
            'rows_read' => $written !== null ? $written['read'] : (int) ($update['last_rows'] ?? 0),
            'created' => $written !== null ? $written['created'] : max(0, (int) ($update['created'] ?? $c->created) - (int) $c->created),
            'updated' => $written !== null ? 0 : max(0, (int) ($update['updated'] ?? $c->updated) - (int) $c->updated),
            'failed' => max(0, (int) ($update['failed'] ?? $c->failed) - (int) $c->failed), 'read_ms' => $this->readMs, 'total_ms' => $ms,
            'result' => $result ?? ($ok === null ? 'discarded' : ($ok ? 'ok' : 'failed')),
            'note' => $ok === false ? Str::limit((string) ($update['last_error'] ?? ''), 490, '') : (isset($update['last_note']) ? Str::limit((string) $update['last_note'], 490, '') : null)]);
        $keepFrom = DB::table('pms_fidelio_sync_batches')->where('property_id', $propertyId)->where('entity', $c->entity)
            ->orderByDesc('id')->skip(self::BATCH_LOG_KEEP)->value('id');
        if ($keepFrom !== null) {
            DB::table('pms_fidelio_sync_batches')->where('property_id', $propertyId)->where('entity', $c->entity)->where('id', '<=', $keepFrom)->delete();
        }
    }

    /** @return Collection<int, object> varlığın son partileri (yeniden eskiye) */
    public function recentBatches(int $propertyId, string $entity, int $limit = 20): Collection
    {
        return DB::table('pms_fidelio_sync_batches')->where('property_id', $propertyId)->where('entity', $entity)->orderByDesc('id')->limit($limit)->get();
    }

    /** @var array{ids: list<string>, carry: list<string>}|null bu partinin yazma izi (beginWrite / endWrite) */
    private ?array $writing = null;

    /**
     * Yazmadan önce (Oracle okumaları bitti): partinin ana kimlikleri ve bunlardan RS PMS'te zaten olanlar imlece yazılır (inceleme A8).
     * Önceki deneme yarıda kaldıysa, o denemenin açtığı kayıtlar (şimdi var, o gün yoktu) "taşınan" olarak saklanır: bu parti onları
     * "güncellenen" değil "yeni" sayar. Çocuk süreç öldürülse de iz imleçte kalır.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function beginWrite(int $propertyId, object $c, array $rows): void
    {
        $prev = $c->pending ? (array) json_decode((string) $c->pending, true) : [];
        $carry = array_values(array_unique(array_merge((array) ($prev['carry'] ?? []),
            array_diff($this->existingLegacy($propertyId, $c->entity, (array) ($prev['ids'] ?? [])), (array) ($prev['before'] ?? [])))));
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r[$c->entity === 'profiles' ? 'PROFILE_ID' : 'RESERVATION_ID'] ?? '')), $rows))));
        $this->writing = ['ids' => $ids, 'carry' => $carry];
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['pending' => json_encode(['ids' => $ids,
            'before' => $this->existingLegacy($propertyId, $c->entity, $ids), 'carry' => $carry])]);
    }

    /**
     * Yazma bitti: önceki yarım denemenin açtığı bu partideki kayıtlar yeni sayılır (güncellenen sayacından düşer); iz temizlenir.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function endWrite(object $c, array $rows, array $stats): array
    {
        $w = $this->writing ?? ['ids' => [], 'carry' => []];
        $this->writing = null;
        $moved = array_intersect($w['carry'], $w['ids']);
        $n = min(count($moved), (int) ($stats['updated'] ?? 0));
        $stats['created'] = (int) ($stats['created'] ?? 0) + $n;
        $stats['updated'] = (int) ($stats['updated'] ?? 0) - $n;
        $rest = array_values(array_diff($w['carry'], $moved));
        DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['pending' => $rest ? json_encode(['ids' => [], 'before' => [], 'carry' => $rest]) : null]);

        return $stats;
    }

    /** @param list<string> $ids @return list<string> RS PMS'te bu Fidelio kimlikleriyle olanlar */
    private function existingLegacy(int $propertyId, string $entity, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $table = $entity === 'profiles' ? 'pms_profiles' : 'pms_reservations';
        $out = [];
        foreach (array_chunk($ids, 500) as $part) {
            array_push($out, ...DB::table($table)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
                ->whereIn('legacy_id', array_map('strval', $part))->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());
        }

        return array_values(array_unique($out));
    }

    /**
     * Partiyi okur, yazar ve imleci ilerletir.
     *
     * @return array<string, mixed> imleç güncellemesi
     */
    private function batch(int $propertyId, object $c, ?int $userId): array
    {
        $source = $this->source($propertyId);
        $strategy = in_array($c->strategy, self::STRATEGIES, true) ? $c->strategy : 'id';
        $phase = $c->phase ?: self::firstPhase($c->entity, $strategy);
        $limit = (int) $c->batch_size;
        $stopAt = $c->stop_at ? substr((string) $c->stop_at, 0, 10) : null;
        $update = [];

        // Pencere
        $span = max(self::MIN_SPAN, (int) $c->span);
        $days = max(self::MIN_DAYS, (int) $c->window_days);
        if ($phase === 'in_house') {
            return $this->inHouseBatch($propertyId, $c, $source, $userId);
        }
        if ($phase === 'dated') {
            $to = $c->window_to ? substr((string) $c->window_to, 0, 10) : ($c->start_date ? substr((string) $c->start_date, 0, 10) : self::defaultStartDate($c->entity));
            $from = max(CarbonImmutable::parse($to)->subDays($days)->toDateString(), $stopAt ?? self::FLOOR_DATE, self::FLOOR_DATE);
            $window = ['strategy' => 'date', 'from' => $from, 'to' => $to, 'key' => $c->last_key, 'id' => $c->last_id];
            $update['window_to'] = $to;
        } else {   // id / undated: kimlik aralığı
            $upper = $c->last_id;
            if ($upper === null) {
                $start = $c->start_id ?? $source->maxId($c->entity);
                if ($start === null) {
                    return ['status' => 'done', 'last_rows' => 0, 'batches' => (int) $c->batches + 1];   // view boş
                }
                $update['start_id'] = $start;
                $upper = (string) ((int) $start + 1);
            }
            $window = ['strategy' => 'id', 'upper' => $upper, 'span' => $span, 'floor' => $c->floor_id, 'null_dates' => $phase === 'undated', 'stop_at' => $stopAt];
        }

        $started = hrtime(true);
        $clock = self::clockMs();
        $rows = [];
        foreach ($source->page($c->entity, $window, $limit) as $row) {
            $rows[] = $row;
        }
        $windowMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $this->readMs += $windowMs;
        // Yavaş view bütçesi: konaklama özeti okunan yerde parti bölünür (kalan rezervasyonlar sonraki partide)
        [$rows, $late, $cut] = $c->entity === 'reservations' ? $this->budgetLateStays($propertyId, $source, $rows, $this->cursorOrder($rows, $phase), $clock) : [$rows, null, false];
        $this->range = $this->idRange($c->entity, $rows);
        $label = 'odbc:'.$c->entity.':'.$phase.':'.json_encode(array_filter($window, fn ($v) => $v !== null && $v !== false));

        $this->beginWrite($propertyId, $c, $rows);
        // Önce bütün Oracle okumaları (ana, alt, istatistik; hiçbir yazma işlemi açık değilken), sonra kısa yazma işlemleri (inceleme Y1).
        // Bir alt okuma (kimlik, bağ, kart, ek misafir, istatistik) ya da satır tavanı hata verirse hiçbir şey yazılmaz, imleç ilerlemez;
        // parti yeniden denenir (ikinci hatada yarıya, üçüncüde duraklar). Yalnız view yokluğu (ORA-00942) geçilir.
        [$stats, $details] = match ($c->entity) {
            'profiles' => $this->writePlan($propertyId, $this->reading(fn () => $this->readProfilePage($propertyId, $source, $rows)), $label, $userId),
            'reservations' => $this->importRows($propertyId, $rows, $label, $userId, $late['cutoff'] ?? null, [], $late['stays'] ?? null),
            default => $this->entityPage($propertyId, $c->entity, $rows, $label, $userId),
        };
        $details = array_filter($details) + array_filter(['missing_codes' => $stats['missing_codes'] ?? [], 'skipped' => $stats['skipped_reasons'] ?? [],
            'double_booked' => $stats['double_booked'] ?? 0]);   // aynı oda / aynı gece iki konaklayan: uyarı, liste mutabakatta
        $stats = $this->endWrite($c, $rows, $stats);
        $meta = $this->meta($c->entity, $rows);
        $records = $meta['records'];
        $update += ['batches' => (int) $c->batches + 1, 'processed' => (int) $c->processed + $records, 'last_rows' => $records,
            'created' => (int) $c->created + (int) ($stats['created'] ?? 0), 'updated' => (int) $c->updated + (int) ($stats['updated'] ?? 0),
            'skipped' => (int) $c->skipped + (int) ($stats['skipped'] ?? 0), 'failed' => (int) $c->failed + (int) ($stats['failed'] ?? 0),
            'last_batch_id' => $stats['batch_id'] ?? null, 'details' => $details ? json_encode($details) : null,
            'last_window_ms' => $windowMs, 'window_ms_total' => (int) $c->window_ms_total + $windowMs, 'windows' => (int) $c->windows + 1];
        // Ulaşılan en eski tarih (ekran)
        if ($meta['oldest'] !== null && ($c->last_key === null || $phase === 'dated' || $meta['oldest'] < $c->last_key)) {
            $update['last_key'] = $meta['oldest'];
        }

        // satırla (ayrık kimlikle değil): tavana değen pencere hep dolu sayılır; bütçeyle bölünen parti de dolu (imleç okunan en eskide)
        $full = $cut || $source->windowRows() >= $limit;
        $slowWindow = $windowMs > (int) $c->target_seconds * 1000;
        $next = $phase === 'dated' && $c->entity === 'profiles' ? 'undated' : null;

        if ($phase === 'dated') {
            if ($full) {
                $update['last_key'] = $meta['last_key'];
                $update['last_id'] = $meta['last_id'];
                // Dolu: gün sayısı görülen sıklığa iner (pencere üstünden okunan en eski kayda kadarın iki katı: parti büyüyebilsin;
                // pencere başı imlecin gerisine düşmez)
                if ($meta['last_key'] !== null) {
                    $seen = (int) ceil((strtotime($window['to'].' 00:00:00') - strtotime((string) $meta['last_key'])) / 86400);
                    $update['window_days'] = max(self::MIN_DAYS, min($days, 2 * $seen));
                }
            } else {
                $from = $window['from'];
                $update = ['window_to' => $from, 'last_id' => null, 'window_days' => $slowWindow ? max(self::MIN_DAYS, intdiv($days, 2))
                    : ($records < $limit / 2 ? min(self::MAX_DAYS, $days * 2) : $days)] + $update;
                $update['last_key'] = $meta['oldest'] ?? $from.' 00:00:00';
                if ($from <= self::FLOOR_DATE || ($stopAt !== null && $from <= $stopAt)) {
                    $update = $next ? ['phase' => $next, 'last_id' => null] + $update : ['status' => 'done'] + $update;
                    $update['last_id'] = null;
                }
            }
        } else {
            $lower = (int) $window['upper'] - $span;
            $floor = $c->floor_id !== null ? (int) $c->floor_id + 1 : 1;
            $nextUpper = $full ? (int) $meta['min_id'] : max($lower, $floor);
            $update['last_id'] = (string) $nextUpper;
            // Dolu: genişlik görülen sıklığa iner (bu partinin kapladığı kimlik aralığının iki katı: parti büyüyebilsin); seyrek: ikiye
            // katlanır; yavaş: yarıya
            $seen = $full && $meta['min_id'] !== null ? 2 * ((int) $window['upper'] - (int) $meta['min_id']) : $span;
            $update['span'] = $slowWindow ? max(self::MIN_SPAN, min(intdiv($span, 2), max(self::MIN_SPAN, $seen)))
                : ($full ? max(self::MIN_SPAN, min($span, $seen)) : ($records < $limit / 2 ? min(self::MAX_SPAN, $span * 2) : $span));
            if ($nextUpper <= $floor) {
                $update['status'] = 'done';
            }
        }

        return $update;
    }

    /**
     * İçerideki misafirler (rezervasyonun ilk geçişi). Kimlik listesi ilk partide bir kez okunur (durum süzgeci + geliş aralığı,
     * docs/06 §6.6) ve imleçte tutulur; partiler listeden yürür, Fidelio'da durum taraması yinelenmez. Liste okuma süresi pencere süresi
     * olarak ekrandadır; yönetici bu geçişi atlayabilir (kimlik pencereleri hepsini yine getirir).
     *
     * @return array<string, mixed>
     */
    private function inHouseBatch(int $propertyId, object $c, FidelioSource $source, ?int $userId): array
    {
        $limit = (int) $c->batch_size;
        $update = [];
        $ids = $c->in_house_ids !== null ? (array) json_decode((string) $c->in_house_ids, true) : null;
        $windowMs = 0;
        if ($ids === null) {
            $started = hrtime(true);
            $ids = $source->inHouseIds((int) $c->in_house_days, $this->inHouseReference($propertyId, $source));
            $windowMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $this->readMs += $windowMs;
            $update += ['in_house_ids' => json_encode(array_values($ids)), 'last_window_ms' => $windowMs,
                'window_ms_total' => (int) $c->window_ms_total + $windowMs, 'windows' => (int) $c->windows + 1];
        }
        $rest = array_values(array_filter($ids, fn ($id) => $c->last_id === null || (int) $id < (int) $c->last_id));
        $take = array_slice($rest, 0, $limit);
        $rows = [];
        $clock = self::clockMs();
        $this->reading(function () use ($take, $source, &$rows) {
            foreach ($take ? $source->rowsByIds('reservations', $take) : [] as $row) {
                $rows[] = $row;
            }
        });
        [$rows, $late, $cut] = $this->budgetLateStays($propertyId, $source, $rows, array_map('strval', $take), $clock);
        if ($cut) {   // kalan liste sonraki partide: yalnız konaklama özeti okunanlar yazılır
            $kept = array_flip(array_map(fn ($r) => trim((string) ($r['RESERVATION_ID'] ?? '')), $rows));
            $take = array_values(array_filter($take, fn ($id) => isset($kept[(string) $id])));
        }
        $this->range = $this->idRange('reservations', $rows);
        $label = 'odbc:reservations:in_house:'.count($take).'/'.count($ids);
        $this->beginWrite($propertyId, $c, $rows);
        [$stats, $details] = $this->importRows($propertyId, $rows, $label, $userId, $late['cutoff'] ?? null, [], $late['stays'] ?? null);   // okuma, sonra kısa yazma işlemleri
        $stats = $this->endWrite($c, $rows, $stats);
        $details = array_filter($details) + array_filter(['missing_codes' => $stats['missing_codes'] ?? [], 'skipped' => $stats['skipped_reasons'] ?? [],
            'double_booked' => $stats['double_booked'] ?? 0]);   // aynı oda / aynı gece iki konaklayan: uyarı, liste mutabakatta
        $records = count($take);
        $update += ['batches' => (int) $c->batches + 1, 'processed' => (int) $c->processed + $records, 'last_rows' => $records,
            'created' => (int) $c->created + (int) ($stats['created'] ?? 0), 'updated' => (int) $c->updated + (int) ($stats['updated'] ?? 0),
            'skipped' => (int) $c->skipped + (int) ($stats['skipped'] ?? 0), 'failed' => (int) $c->failed + (int) ($stats['failed'] ?? 0),
            'last_batch_id' => $stats['batch_id'] ?? null, 'details' => $details ? json_encode($details) : null];

        return $cut || count($rest) > $limit
            ? ['last_id' => (string) end($take)] + $update
            : ['phase' => self::firstPhase('profiles', (string) $c->strategy), 'last_id' => null, 'last_key' => null, 'in_house_ids' => null] + $update;
    }

    /** @param list<array<string, mixed>> $rows @return array{0: ?string, 1: ?string} */
    private function idRange(string $entity, array $rows): array
    {
        $ids = array_filter(array_map(fn ($r) => $r[self::COLUMNS[$entity][0]] ?? null, $rows), fn ($v) => $v !== null && $v !== '');
        if (! $ids) {
            return [null, null];
        }
        usort($ids, fn ($a, $b) => (int) $a <=> (int) $b);

        return [(string) reset($ids), (string) end($ids)];
    }

    /**
     * Partinin özeti: kayıt sayısı (rezervasyonda rezervasyon), en küçük kimlik, en eski tarih ve (tarih, kimlik) sırasında en eski kayıt.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{records: int, min_id: ?string, oldest: ?string, last_key: ?string, last_id: ?string}
     */
    private function meta(string $entity, array $rows): array
    {
        [$idColumn, $keyColumn] = self::COLUMNS[$entity];
        $keys = [];
        foreach ($rows as $r) {
            $id = trim((string) ($r[$idColumn] ?? ''));
            if ($id !== '') {
                $keys[$id] = FidelioImporter::dateTime((string) ($r[$keyColumn] ?? ''));
            }
        }
        if (! $keys) {
            return ['records' => 0, 'min_id' => null, 'oldest' => null, 'last_key' => null, 'last_id' => null];
        }
        $dated = array_filter($keys);
        uksort($dated, fn ($a, $b) => [$dated[$a], (int) $a] <=> [$dated[$b], (int) $b]);
        $lastId = array_key_first($dated);

        return ['records' => count($keys), 'min_id' => (string) min(array_map('intval', array_keys($keys))), 'oldest' => $dated ? min($dated) : null,
            'last_key' => $lastId !== null ? $dated[$lastId] : null, 'last_id' => $lastId !== null ? (string) $lastId : null];
    }

    /** Yazma işleminde bir seferde yazılan kayıt (rezervasyonda rezervasyon) sayısı: kilitler kısa tutulur (inceleme Y1). */
    public const WRITE_CHUNK = 25;

    /**
     * Profil partisinin okuması (Oracle; hiçbir yazma işlemi açık değilken): partide olmayan birleştirme hedefi / ana kişi, kimlik bildirimi,
     * bağlar (ve bağlı profiller), kartlar ve konaklama özeti. Sonra writePlan kısa işlemlerle yazar.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{steps: list<array{0: string, 1: string, 2: list<array<string, mixed>>, 3?: array<string, mixed>}>, notes: array<string, mixed>}
     */
    private function readProfilePage(int $propertyId, FidelioSource $source, array $rows): array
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
        $refRows = $refs ? $this->readMissingProfiles($source, $refs, ['ID']) : [];
        $steps = [['refs', 'profiles', $refRows], ['main', 'profiles', self::targetsFirst($rows)]];
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), array_column($rows, 'PROFILE_ID')), 'ctype_digit')));
        $notes = [];
        if ($ids) {
            $planned = array_flip(array_merge(array_keys($inPage), array_map(fn ($r) => trim((string) ($r['PROFILE_ID'] ?? '')), $refRows)));
            $this->readPart($propertyId, 'identities', $notes, function () use (&$steps, $source, $ids) {
                $steps[] = ['identities', 'identities', iterator_to_array($source->rowsByIds('identities', $ids), false)];
            });
            $this->readPart($propertyId, 'links', $notes, function () use (&$steps, $source, $ids, $planned) {
                $links = iterator_to_array($source->rowsByIds('links', $ids), false);
                $steps[] = ['link_profiles', 'profiles', $links ? $this->readMissingProfiles($source, $links, ['LINKED_PROFILE_ID'], $planned) : []];
                $steps[] = ['links', 'links', $links];
            });
            $this->readPart($propertyId, 'cards', $notes, function () use (&$steps, $source, $ids) {
                $steps[] = ['cards', 'cards', iterator_to_array($source->rowsByIds('cards', $ids), false)];
            });
            $this->readPart($propertyId, 'stats', $notes, function () use (&$steps, $source, $ids, $propertyId) {
                $cutoff = $this->statsCutoff($propertyId, $source);
                $steps[] = ['stats', 'stats', $source->profileStats($ids, $cutoff, $this->staysInPms($propertyId, $ids, $cutoff))];
            });
        }

        return ['steps' => $steps, 'notes' => $notes];
    }

    /** Alt okuma: yalnız view yokluğu (ORA-00942) geçilir ve nota yazılır; diğer hata partiyi durdurur (hiçbir şey yazılmadan). */
    private function readPart(int $propertyId, string $part, array &$notes, \Closure $read): void
    {
        try {
            $read();
        } catch (Throwable $e) {
            $notes += $this->missingView($propertyId, $part, $e);
        }
    }

    /**
     * Partide başka satırın birleştirme hedefi / ana kişisi olan profiller önce yazılır: dilimlere bölünse de bağ aynı turda kurulur.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function targetsFirst(array $rows): array
    {
        $targets = [];
        foreach ($rows as $r) {
            foreach (['MERGEDTO_PROFILE_ID', 'PRIMARY_CONTACT_ID'] as $column) {
                $v = trim((string) ($r[$column] ?? ''));
                if ($v !== '' && $v !== trim((string) ($r['PROFILE_ID'] ?? ''))) {
                    $targets[$v] = true;
                }
            }
        }
        $first = $rest = [];
        foreach ($rows as $r) {
            isset($targets[trim((string) ($r['PROFILE_ID'] ?? ''))]) ? $first[] = $r : $rest[] = $r;
        }

        return array_merge($first, $rest);
    }

    /**
     * Okunan planı yazar: her adım WRITE_CHUNK kayıtlık kısa işlemlerle (importFrom), Oracle'a dokunmadan. Bir dilim hata verirse
     * önceki dilimler kalır ama imleç ilerlemez; yeniden çalıştırma aynı kayıtları günceller (çift kayıt yok).
     *
     * @param  array{steps: list<array{0: string, 1: string, 2: list<array<string, mixed>>, 3?: array<string, mixed>}>, notes: array<string, mixed>}  $plan
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} ana adımın sonucu ve ayrıntı
     */
    private function writePlan(int $propertyId, array $plan, string $label, ?int $userId): array
    {
        $r = [];
        foreach ($plan['steps'] as $step) {
            [$part, $entity, $rows] = $step;
            if (! $rows && $part !== 'main') {
                continue;
            }
            $r[$part] = $this->write($entity, $propertyId, $rows, $part === 'main' ? $label : $label.':'.$part, $step[3] ?? [], $userId);
        }
        $main = $r['main'] ?? [];
        $details = $plan['notes'] + array_filter([
            'profiles_fetched' => (int) ($r['refs']['created'] ?? 0) + (int) ($r['link_profiles']['created'] ?? 0) + (int) ($r['guest_profiles']['created'] ?? 0),
            'tc_added' => $r['identities']['tc_added'] ?? 0, 'nationality_set' => $r['identities']['nationality_set'] ?? 0,
            'links_added' => $r['links']['added'] ?? 0, 'link_types' => $r['links']['types'] ?? [],
            'cards_added' => $r['cards']['added'] ?? 0, 'cards_taken' => $r['cards']['taken'] ?? 0,
            'cards_truncated' => array_sum((array) ($r['cards']['truncated'] ?? [])),
            'stats_profiles' => $r['stats']['profiles'] ?? 0, 'guests' => $r['guests']['created'] ?? 0,
        ]);
        if (isset($r['link_profiles']['created']) && $r['link_profiles']['created']) {
            $details['link_profiles_fetched'] = (int) $r['link_profiles']['created'];
        }

        return [$main, $details];
    }

    /**
     * Bir varlığın satırlarını WRITE_CHUNK kayıtlık dilimlerle yazar (kayıt: rezervasyon, ek misafirde rezervasyon, profilde profil).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $options
     * @return array<string, mixed> dilimlerin toplamı (batch_ids: bütün aktarım kayıtları)
     */
    private function write(string $entity, int $propertyId, array $rows, string $label, array $options, ?int $userId): array
    {
        $key = ['reservations' => 'RESERVATION_ID', 'guests' => 'RESERVATION_ID', 'balances' => 'POSTING_RES_ID', 'links' => 'PROFILE_ID',
            'cards' => 'PROFILE_ID', 'identities' => 'PROFILE_ID', 'stats' => 'PROFILE_ID'][$entity] ?? null;
        $groups = [];
        foreach ($rows as $i => $row) {
            $groups[$key !== null && isset($row[$key]) ? 'k'.trim((string) $row[$key]) : 'r'.$i][] = $row;
        }
        $total = null;
        foreach (array_chunk(array_values($groups), self::WRITE_CHUNK) ?: [[]] as $chunk) {
            $s = $this->importer->importFrom($entity, $propertyId, $chunk ? array_merge(...$chunk) : [], $label, $options, $userId);
            $total = self::addStats($total, $s);
        }

        return $total ?? [];
    }

    /**
     * Dilim sonuçlarını toplar: sayılar toplanır, listeler birleşir, sözlükler içten toplanır; batch_id sonuncusu, batch_ids hepsi.
     *
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function addStats(?array $a, array $b, bool $top = true): array
    {
        if ($a === null) {
            return $top ? $b + ['batch_ids' => isset($b['batch_id']) ? [$b['batch_id']] : []] : $b;
        }
        foreach ($b as $k => $v) {
            if ($top && $k === 'batch_id') {
                $a['batch_id'] = $v;
                $a['batch_ids'][] = $v;
            } elseif (! array_key_exists($k, $a)) {
                $a[$k] = $v;
            } elseif ((is_int($v) || is_float($v)) && (is_int($a[$k]) || is_float($a[$k]))) {
                $a[$k] = is_float($v) || is_float($a[$k]) ? round($a[$k] + $v, 2) : $a[$k] + $v;
            } elseif (is_array($v) && is_array($a[$k])) {
                $a[$k] = array_is_list($v) && array_is_list($a[$k]) ? array_values(array_unique(array_merge($a[$k], $v), SORT_REGULAR)) : self::addStats($a[$k], $v, false);
            } else {
                $a[$k] = $v;
            }
        }

        return $a;
    }

    /**
     * Sonraki varlıklar (kayıt arşivi) için yer: alt sınıf ya da sonraki sürüm.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function entityPage(int $propertyId, string $entity, array $rows, string $label, ?int $userId): array
    {
        throw new \InvalidArgumentException('Bilinmeyen varlık: '.$entity);
    }

    /**
     * Alt okuma hatası: yalnız view yokluğu (ORA-00942, kurulumda verilmemiş izin / eski sürüm) geçilir; ekranda kalıcı uyarı olur
     * (ayarlarda "missing_views"). Diğer her hata partiyi geri alır (imleç ilerlemez, yeniden denenir).
     *
     * @return array<string, string>
     */
    private function missingView(int $propertyId, string $part, Throwable $e): array
    {
        if (! str_contains($e->getMessage(), 'ORA-00942')) {
            throw $e;
        }
        $views = (array) $this->settings($propertyId)['missing_views'];
        if (! isset($views[$part]) && ! $this->dryRead) {
            $views[$part] = now()->toDateTimeString();
            $this->remember($propertyId, ['missing_views' => $views]);
        }

        return [$part.'_error' => Str::limit(SafeError::of($e), 200, '')];
    }

    /**
     * Konaklama geçmişi kesim günü: aktarım başına bir kez okunur ve profiller imlecinde durur (Fidelio gün sonu yapsa da aktarım boyunca
     * kaymaz; *En yeniden başla* yeniden okutur).
     */
    private function statsCutoff(int $propertyId, FidelioSource $source): string
    {
        $c = $this->cursor($propertyId, 'profiles');
        if ($c->stats_cutoff) {
            return substr((string) $c->stats_cutoff, 0, 10);
        }
        $cutoff = $this->cutoff($propertyId, $source);
        if (! $this->dryRead) {
            DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['stats_cutoff' => $cutoff]);
        }

        return $cutoff;
    }

    /**
     * Bu profillerin RS PMS'te olan Fidelio rezervasyonları (kesimden önce gelmiş): Fidelio özetinden düşülür, istatistikte iki kez sayılmaz.
     * Çok odalı kardeşler ("X-2") Fidelio'daki X'tir. Birleştirilmiş profilin rezervasyonları kalan profildedir: kalan profiller de aranır
     * (fazlası zararsız: Fidelio'da yalnız o profile ait olanlar düşülür).
     *
     * @param  list<string>  $ids  Fidelio profil kimlikleri
     * @return list<string> RESERVATION_ID
     */
    private function staysInPms(int $propertyId, array $ids, string $cutoff): array
    {
        $profiles = DB::table('pms_profiles')->where('legacy_system', FidelioImporter::SYSTEM)->whereIn('legacy_id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
        for ($i = 0, $level = $profiles; $level && $i < 10; $i++) {
            $level = DB::table('pms_profiles')->whereIn('id', $level)->whereNotNull('merged_into_id')->pluck('merged_into_id')->map(fn ($v) => (int) $v)->all();
            $profiles = array_merge($profiles, $level);
        }

        return DB::table('pms_reservations as r')->where('r.property_id', $propertyId)->where('r.legacy_system', FidelioImporter::SYSTEM)
            ->whereIn('r.profile_id', array_unique($profiles) ?: [0])->where('r.arrival_date', '<', $cutoff)->pluck('r.legacy_id')
            ->map(fn ($v) => explode('-', (string) $v)[0])->filter(fn ($v) => ctype_digit($v))->unique()->values()->all();
    }

    /**
     * Kesim günü: Fidelio'nun açık iş günü (son kapanan gün + 1); okunamazsa RS PMS iş günü. Okunan gün ayarlarda gösterilmek üzere saklanır.
     */
    /**
     * İçerideki misafir aralığının referans günü: Fidelio'nun son kapanan günü + 1 (paralel dönemde RS iş günü geride kalır, son günlerde
     * gelenler dışarıda kalmasın). Okunamazsa RS iş günü ile otelin bugününden ileri olanı.
     */
    private function inHouseReference(int $propertyId, FidelioSource $source): string
    {
        return $this->cutoff($propertyId, $source, true);
    }

    private function cutoff(int $propertyId, FidelioSource $source, bool $latest = false): string
    {
        try {
            $closed = $source->closedDate();
        } catch (Throwable) {
            $closed = null;
        }
        if ($closed) {
            if (! $this->dryRead) {
                $this->remember($propertyId, ['fidelio_closed_date' => $closed]);
            }

            return CarbonImmutable::parse($closed)->addDay()->toDateString();
        }
        $bd = substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);

        return $latest ? max($bd, now()->toDateString()) : $bd;
    }

    /**
     * Rezervasyon satırlarını yazar: eksik profiller (misafir, şirket, acenta) kimlikle getirilir → rezervasyonlar → ek misafirler
     * (eksik profilleriyle) → kimlik bildirimleri. Dilim aktarımı ve canlı eşitleme (Geçiş Merkezi) kullanır. Önce bütün Oracle okumaları
     * (işlem dışında), sonra kısa yazma işlemleri (inceleme Y1).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  ?list<array<string, mixed>>  $lateStays  önceden (bütçeyle) okunmuş konaklama özeti; null: burada okunur
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} sonuç ve ayrıntı
     */
    public function importRows(int $propertyId, array $rows, string $label, ?int $userId, ?string $cutoff = null, array $keep = [], ?array $lateStays = null): array
    {
        $plan = $this->reading(fn () => $this->readReservations($propertyId, $this->source($propertyId), $rows, $cutoff, $keep, $lateStays));
        [$stats, $details] = $this->writePlan($propertyId, $plan, $label, $userId);
        $details['nights'] = $stats['nights'] ?? 0;
        $details['cutoff'] = $plan['cutoff'];

        return [$stats, array_filter($details)];
    }

    /**
     * Rezervasyon partisinin okuması: kesim günü, eksik profiller, ek misafirler (ve profilleri), kimlik bildirimleri.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, list<string>>  $keep
     * @return array{steps: list<array<string, mixed>>, notes: array<string, mixed>, cutoff: string}
     */
    private function readReservations(int $propertyId, FidelioSource $source, array $rows, ?string $cutoff, array $keep, ?array $lateStays = null): array
    {
        $settings = $this->settings($propertyId);
        // Profil özetiyle aynı kesim (inceleme Y8): özet kesimden önce ayrılanları sayar, rezervasyon geçişi kesimden sonrakileri getirir
        if ($cutoff === null) {
            $this->cutoff($propertyId, $source);   // Fidelio'nun son kapanan günü ekranda güncel kalsın (kesim değişmez)
            $cutoff = $this->statsCutoff($propertyId, $source);
        }
        $refRows = $this->readMissingProfiles($source, $rows, ['PROFILE_ID', 'COMPANYNAME_ID', 'AGENTNAME_ID']);
        $steps = [['refs', 'profiles', $refRows],
            ['main', 'reservations', $rows, ['from' => $cutoff, 'with_cancelled' => (bool) $settings['with_cancelled'], 'keep' => $keep ?: null]]];
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r['RESERVATION_ID'] ?? '')), $rows))));
        $guests = $ids ? iterator_to_array($source->rowsByIds('guests', $ids), false) : [];
        $planned = array_flip(array_map(fn ($r) => trim((string) ($r['PROFILE_ID'] ?? '')), $refRows));
        $steps[] = ['guest_profiles', 'profiles', $guests ? $this->readMissingProfiles($source, $guests, ['MULTIGUEST_PROFILE_ID'], $planned) : []];
        $steps[] = ['guests', 'guests', $guests];
        $profileIds = [];
        foreach (array_merge($rows, $guests) as $r) {
            $profileIds[] = trim((string) ($r['PROFILE_ID'] ?? ''));
            $profileIds[] = trim((string) ($r['MULTIGUEST_PROFILE_ID'] ?? ''));
        }
        $profileIds = array_values(array_unique(array_filter($profileIds, 'ctype_digit')));
        $notes = [];
        if ($profileIds) {
            $this->readPart($propertyId, 'identities', $notes, function () use (&$steps, $source, $profileIds) {
                $steps[] = ['identities', 'identities', iterator_to_array($source->rowsByIds('identities', $profileIds), false)];
            });
        }
        // Kesimden sonra Fidelio'da çıkış yapmış, RS PMS'e gelmemiş konaklamalar: profil özetine eklenir (kaybolmaz, çift sayılmaz)
        if ($lateStays !== null) {   // partinin başında bütçeyle okundu (budgetLateStays)
            $steps[] = ['late', 'late_stays', $lateStays];
        } elseif ($late = $this->lateStayIds($propertyId, $rows, $cutoff)) {
            $this->readPart($propertyId, 'stats', $notes, function () use (&$steps, $source, $late) {
                $steps[] = ['late', 'late_stays', $source->stayStats($late)];
            });
        }

        return ['steps' => $steps, 'notes' => $notes, 'cutoff' => $cutoff];
    }

    /**
     * Rezervasyon partisinin konaklama özeti (PRO_ISV_RESERVATIONREVENUE, yavaş view) partinin başında, imleç sırasıyla 100'er kimlikle okunur.
     * Bütçe (READ_BUDGET_SECONDS, partinin başından) bir sonraki sorguya yetmeyecekse durulur ve parti okunan yerde bölünür: okunmamış ilk
     * konaklamanın rezervasyonu ve imleçte ondan sonrakiler bu partiden çıkar (sonraki partide okunur; imleç yalnız yazılanların ardına
     * ilerler, veri eksilmez). İlk sorgu her zaman okunur (parti ilerler). View yoksa (ORA-00942) eski yol (readReservations notu).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $order  rezervasyon kimlikleri imleç sırasıyla
     * @return array{0: list<array<string, mixed>>, 1: ?array{cutoff: string, stays: list<array<string, mixed>>}, 2: bool}
     */
    private function budgetLateStays(int $propertyId, FidelioSource $source, array $rows, array $order, float $clock): array
    {
        if (! $rows) {
            return [$rows, null, false];
        }
        $cutoff = $this->reading(function () use ($propertyId, $source) {
            $this->cutoff($propertyId, $source);   // Fidelio'nun son kapanan günü ekranda güncel kalsın (kesim değişmez)

            return $this->statsCutoff($propertyId, $source);
        });
        $position = array_flip($order);
        $late = $this->lateStayIds($propertyId, $rows, $cutoff);
        if ($late === []) {
            return [$rows, ['cutoff' => $cutoff, 'stays' => []], false];
        }
        $budget = $order !== [] && ! array_diff($late, $order);   // sıra kurulamıyorsa bölünmez, hepsi okunur
        usort($late, fn ($a, $b) => ($position[$a] ?? PHP_INT_MAX) <=> ($position[$b] ?? PHP_INT_MAX));
        $stays = [];
        $slowest = 0.0;
        $stop = null;
        foreach (array_chunk($late, OdbcFidelioSource::IDS_PER_QUERY) as $i => $part) {
            if ($budget && $i > 0 && self::clockMs() - $clock + $slowest > self::READ_BUDGET_SECONDS * 1000) {
                $stop = $part[0];
                break;
            }
            $began = self::clockMs();
            try {
                array_push($stays, ...$this->reading(fn () => $source->stayStats($part)));
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'ORA-00942')) {
                    return [$rows, ['cutoff' => $cutoff, 'stays' => null], false];   // view yok: eski yol notu yazar
                }
                throw $e;
            }
            $slowest = max($slowest, self::clockMs() - $began);
        }
        if ($stop === null) {
            return [$rows, ['cutoff' => $cutoff, 'stays' => $stays], false];
        }
        $kept = array_flip(array_slice($order, 0, $position[$stop]));
        $rows = array_values(array_filter($rows, fn ($r) => isset($kept[trim((string) ($r['RESERVATION_ID'] ?? ''))])));
        Log::notice('Fidelio aktarımı: rezervasyon partisi konaklama özeti bütçesinde bölündü ('.count($kept).' / '.count($order).' rezervasyon).');

        return [$rows, ['cutoff' => $cutoff, 'stays' => $stays], true];
    }

    /**
     * Rezervasyon kimlikleri imleç sırasıyla (sayfa sorgusunun ORDER BY'ı): kimlik aşamasında kimlik büyükten küçüğe, tarih aşamasında
     * (geliş, kimlik) yeniden eskiye. Tarihi boş satır varsa sıra kurulamaz: boş liste (parti bölünmez).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function cursorOrder(array $rows, string $phase): array
    {
        $keys = [];
        foreach ($rows as $r) {
            $id = trim((string) ($r['RESERVATION_ID'] ?? ''));
            if ($id !== '' && ctype_digit($id)) {
                $keys[$id] = FidelioImporter::dateTime((string) ($r['ARRIVALDATE'] ?? ''));
            }
        }
        if ($phase === 'dated') {
            if (in_array(null, $keys, true)) {
                return [];
            }
            uksort($keys, fn ($a, $b) => [$keys[$b], (int) $b] <=> [$keys[$a], (int) $a]);
        } else {
            uksort($keys, fn ($a, $b) => (int) $b <=> (int) $a);
        }

        return array_map('strval', array_keys($keys));
    }

    /**
     * Fidelio'da çıkış yapmış (CALCULATEDSTATUS 5, 6, 9; iptal / no-show değil), ayrılışı kesimden sonra ve RS PMS'te olmayan rezervasyonlar.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function lateStayIds(int $propertyId, array $rows, string $cutoff): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $id = trim((string) ($r['RESERVATION_ID'] ?? ''));
            $text = strtoupper((string) ($r['CALCULATEDSTATUSTEXT'] ?? ''));
            $departure = FidelioImporter::date((string) ($r['DEPARTUREDATE'] ?? ''));
            if ($id !== '' && ctype_digit($id) && in_array((int) ($r['CALCULATEDSTATUS'] ?? 0), [5, 6, 9], true) && (int) ($r['RESERVATIONSTATUS'] ?? -1) !== 3
                && ! preg_match('/NO[\s_-]?SHOW|CANCEL/', $text) && $departure !== null && $departure >= $cutoff) {
                $ids[$id] = true;
            }
        }
        if (! $ids) {
            return [];
        }
        $inPms = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->whereIn('legacy_id', array_map('strval', array_keys($ids)))->pluck('legacy_id')->map(fn ($v) => (string) $v)->all();

        return array_values(array_diff(array_map('strval', array_keys($ids)), $inPms));
    }

    /**
     * Satırlarda geçen ama RS PMS'e henüz gelmemiş (ve bu planda okunmamış) profilleri kimlikle okur (yazmaz).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $planned  bu planda zaten okunan profil kimlikleri
     * @return list<array<string, mixed>>
     */
    private function readMissingProfiles(FidelioSource $source, array $rows, array $columns, array $planned = []): array
    {
        $wanted = [];
        foreach ($rows as $r) {
            foreach ($columns as $c) {
                $v = trim((string) ($r[$c] ?? ''));
                if ($v !== '' && ctype_digit($v) && ! isset($planned[$v])) {
                    $wanted[$v] = true;
                }
            }
        }
        if (! $wanted) {
            return [];
        }
        $have = DB::table('pms_profiles')->where('legacy_system', FidelioImporter::SYSTEM)->whereIn('legacy_id', array_map('strval', array_keys($wanted)))->pluck('legacy_id')->flip();
        $missing = array_values(array_diff(array_map('strval', array_keys($wanted)), array_map('strval', array_keys($have->all()))));

        return $missing ? iterator_to_array($source->rowsByIds('profiles', $missing), false) : [];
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
            throw new NotedException('pms.fidelio_sync.err_no_in_house');
        }
        $s = $this->settings($propertyId);
        $rows = iterator_to_array($this->source($propertyId)->rowsByIds('balances', $ids), false);   // önce okuma (işlem dışında), sonra yazma
        $stats = $this->write('balances', $propertyId, $rows, 'odbc:balances', ['balance_code' => (string) $s['balance_code']], $userId);
        $result = array_intersect_key($stats, array_flip(['read', 'windows', 'posted', 'already', 'mismatch', 'failed', 'currency_skipped', 'fidelio_balance', 'imported_balance',
            'skipped_reservations', 'skipped_posted_before', 'fidelio_balance_skipped'])) + ['at' => now()->toDateTimeString(),
                'base' => (string) DB::table('pms_properties')->where('id', $propertyId)->value('base_currency')];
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
