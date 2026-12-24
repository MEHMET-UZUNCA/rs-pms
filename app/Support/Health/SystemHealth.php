<?php

namespace App\Support\Health;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Pos\Simphony\RelayStatus;
use App\Support\BackgroundServices;
use App\Support\DbTimezone;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Canlı sistem sağlık denetimleri (docs/15 §15.12): `pms:health` ve `pms:golive-check` (docs/28) aynı satırları kullanır.
 *  - Bakım modu: açıksa HATA (site 503), son güncelleme günlüğü ve yapılacak komut.
 *  - Kuyruk: işçi başka bağlantıyı dinliyorsa (QUEUE_CONNECTION ile crontab uyuşmazlığı) HATA, nedeni ve çözümü.
 *  - Zamanlayıcı, kuyruk ve arayüz dinleyicileri (Simphony, santral, TV): Heartbeat kaydı (Ayarlar → Arka plan servisleri ile aynı sınırlar).
 *  - Simphony aktarıcısı (docs/04 §4.8; yalnız kullanılıyorsa): süreç, port, IFC8 bağlantısı, kopyalanamayan / işlenmeyen ileti (RelayStatus).
 *  - Gece kapanışı (tesis başına): takılı / yarıda kalmış / hata vermiş çalışma, ya da iş günü sabah (night_audit.health_due_hour) hâlâ açık.
 *    Paralel dönemde (RS PMS'te kapanış kapalı) geride kalan iş günü bilgi satırıdır: RS ve eski PMS'in açık günü.
 *  - Döviz kurları (tesis başına): bugünün kuru bankadan alındı mı (sabah çekiminden önce dünkü yeter); kaynak elle ise iş gününün kurları.
 *  - Disk: storage ve yedek klasörlerinde boş alan (min-free-gb altı HATA, iki katının altı UYARI).
 *  - Yedek: son veritabanı yedeği 26 saatten, son dosya yedeği 50 saatten eski değil; ikinci kopya klasörü var (config/backup.php).
 *  - Saat dilimi (HATA-142): uygulama otel saatinde, veritabanı oturumu adlı bölgede, tesis saat dilimi aynı.
 *  - Tarama klasörü (ayarı açık tesis): klasör var ve okunuyor, bir ağ paylaşımı (cifs / nfs) olarak bağlı, son tarama hatası yok.
 *  - Fidelio bağlantı sürücüsü (Fidelio kaynağı kullanılıyorsa): Java 17, Oracle sürücüsü, derlenmiş köprü (docs/06 §6.6).
 */
class SystemHealth
{
    /** Zamanlanmış işler gibi otel saati (routes/console.php). */
    public const HOTEL_TZ = 'Asia/Nicosia';

    /** Bağlı dosya sistemleri listesi (testte değiştirilir). */
    public static string $mountsFile = '/proc/mounts';

    private const NETWORK_FS = ['cifs', 'smb3', 'smbfs', 'nfs', 'nfs4', 'fuse.sshfs', '9p'];

    /** @var list<array{check: string, status: 'ok'|'warn'|'fail', detail: string}> */
    private array $results = [];

    private float $minFreeGb = 5.0;

    /** @return list<array{check: string, status: 'ok'|'warn'|'fail', detail: string}> */
    public function run(float $minFreeGb = 5.0): array
    {
        $this->results = [];
        $this->minFreeGb = $minFreeGb;
        $properties = DB::table('pms_properties')->where('is_active', true)->orderBy('id')->get(['id', 'code', 'current_business_date', 'timezone']);

        $this->maintenance();
        $this->timezone($properties);
        $this->services((int) ($properties->first()->id ?? 0));
        foreach ($properties as $p) {
            $this->nightAudit($p);
            $this->exchangeRates($p);
        }
        $this->disk();
        $this->backups();
        foreach ($properties as $p) {
            $this->scanInbox($p);
        }
        foreach ($properties as $p) {
            $this->fidelioDriver($p);
        }

        return $this->results;
    }

    /**
     * Fidelio bağlantı sürücüsü (docs/06 §6.6): Fidelio kaynağı veri aktarımı / paralel dönemdeyse ya da bağlantı girilmişse Java 17, Oracle
     * sürücüsü (doğrulanmış SHA-256) ve derlenmiş köprü (kaynakla aynı, sürücüyü yükleyebiliyor). Bağlanmaz. pms:health CLI'dir: doğrudan
     * denetlenir (Geçiş Merkezi ise CLI'nin son sonucunu gösterir).
     */
    private function fidelioDriver(object $p): void
    {
        $migration = MigrationSettings::for((int) $p->id);
        $settings = app(FidelioSyncService::class)->settings((int) $p->id);
        if ($migration->pmsSource() !== 'fidelio_suite8' || (! $migration->shadow() && ! $settings['host'] && ! $settings['dsn'])) {
            return;
        }
        $odbc = ($settings['driver'] ?? 'jdbc') === 'odbc';
        $rows = app(ConnectionCheck::class)->parts($settings);
        $parts = array_intersect_key($rows, array_flip($odbc ? ['odbc'] : ['java', 'driver', 'bridge']));
        $bad = array_filter($parts, fn ($r) => $r['state'] !== 'ok');
        $detail = (string) MigrationNote::render(implode('; ', array_map(fn ($k, $r) => $k.' '.__('pms.migration.comp.states.'.$r['state'], [], 'tr').($r['version'] ? ' ('.$r['version'].')' : '')
            .($r['state'] !== 'ok' && $r['detail'] ? ': '.$r['detail'] : ''), array_keys($parts), $parts)), 'tr');
        $stale = $bad && ! array_filter($bad, fn ($r) => $r['state'] !== 'stale');
        $this->add('Fidelio bağlantı sürücüsü ('.$p->code.')', $bad ? ($stale ? 'warn' : 'fail') : 'ok',
            $detail.($bad ? ' — '.($odbc ? 'docs/06 §6.6' : 'root: dnf install -y java-17-openjdk-devel; pms: bash scripts/fidelio-surucu.sh') : ''));
    }

    /**
     * Bakım modu açık (php artisan down): site herkese 503 verir. Canlıda güncelleme yarıda kalınca site bakımda kaldı ve 503 ile fark edildi:
     * HATA, son güncelleme günlüğü ve yapılacak komut.
     */
    private function maintenance(): void
    {
        if (! app()->isDownForMaintenance()) {
            $this->add('Bakım modu', 'ok', 'site açık');

            return;
        }
        $logs = glob(storage_path('logs/guncelleme-*.log')) ?: [];
        sort($logs);
        $log = $logs ? ' Son güncelleme günlüğü: storage/logs/'.basename((string) end($logs)).' (sonundaki "YARIDA KALDI" kutusu duran adımı ve komutu yazar).' : '';
        $this->add('Bakım modu', 'fail', 'site BAKIMDA, herkes 503 görüyor (php artisan down).'.$log
            .' Güncelleme yarıda kaldıysa: bash scripts/guncelle.sh (kaldığı yerden sürer); bilerek kapatıldıysa açmak için: php artisan up');
    }

    private function add(string $check, string $status, string $detail): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    /**
     * HATA-142: uygulama otel yerel saatinde (APP_TIMEZONE), veritabanı oturumu adlı bölgede (saat dilimi tabloları yüklü; yoksa
     * yaz / kış geçişinde TIMESTAMP bir saat kayabilir), tesis saat dilimi uygulamanınkiyle aynı farkları veriyor.
     */
    private function timezone(Collection $properties): void
    {
        $app = (string) config('app.timezone');
        $offsets = fn (string $tz) => [CarbonImmutable::parse(date('Y').'-01-15 12:00', $tz)->format('P'), CarbonImmutable::parse(date('Y').'-07-15 12:00', $tz)->format('P')];
        if (in_array(strtoupper($app), ['UTC', 'Z', '+00:00'], true)) {
            $this->add('Saat dilimi', 'fail', 'uygulama UTC çalışıyor; APP_TIMEZONE otel saatine ayarlanmalı (docs/28)');

            return;
        }
        $wrong = $properties->filter(fn ($p) => $p->timezone && $offsets((string) $p->timezone) !== $offsets($app))->pluck('code')->all();
        $state = DbTimezone::state();
        $detail = "uygulama {$app}".($state ? ', veritabanı oturumu '.$state['zone'] : '');
        if ($wrong !== []) {
            $this->add('Saat dilimi', 'warn', $detail.'; tesis saat dilimi farklı: '.implode(', ', $wrong));
        } elseif ($state && ! $state['named']) {
            $this->add('Saat dilimi', 'warn', $detail.' (sabit fark): veritabanına saat dilimi tabloları yüklenmeli, yoksa yaz / kış geçişinde saatler kayar (docs/28)');
        } else {
            $this->add('Saat dilimi', 'ok', $detail);
        }
    }

    private function services(int $propertyId): void
    {
        foreach (BackgroundServices::list($propertyId) as $s) {
            if ($s['key'] === 'simphony-relay') {
                if ($relay = RelayStatus::health(DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->orderBy('id')->first(), 'tr')) {
                    $this->add('Simphony aktarıcı', ...$relay);
                }

                continue;
            }
            [$state, $last] = BackgroundServices::state($s);
            $name = 'Servis: '.$s['key'].($s['name'] ? ' ('.$s['name'].')' : '');
            $seen = $last ? 'son sinyal '.$last->locale('tr')->diffForHumans() : 'hiç sinyal yok';
            if ($state === 'running' && str_starts_with($s['key'], 'interface-')) {
                $this->link($propertyId, substr($s['key'], 10), $name, $seen);

                continue;
            }
            if ($s['key'] === 'simphony' && $state === 'running'
                && ($error = DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->orderBy('id')->value('log_error'))) {
                $this->add($name, 'warn', "{$seen}; {$error}");   // okuyucu çalışıyor ama log klasörü boş / okunamıyor

                continue;
            }
            if ($s['key'] === 'queue' && ($mismatch = BackgroundServices::queueMismatch()) !== null) {
                // İşçi çalışıyor ama başka bağlantıyı dinliyor: "sinyal yok"tan önce nedeni ve çözümü
                $this->add($name, 'fail', "işçi '".implode(', ', $mismatch['listening'])."' dinliyor, uygulama işleri '{$mismatch['expected']}' kuyruğuna koyuyor"
                    ." (.env QUEUE_CONNECTION): işler hiç alınmaz ({$seen}). Crontab'daki satırı 'queue:work {$mismatch['expected']}' yapın (Ayarlar → Arka plan"
                    .' servisleri satırı kopyalanır), sonra: pkill -u pms -f queue:work');

                continue;
            }
            match ($state) {
                'running' => $this->add($name, 'ok', $seen),
                'stopped' => $this->add($name, 'fail', "durmuş: {$seen} (sınır {$s['limit']} dk)"
                    .($s['key'] === 'queue' ? "; crontab'da 'queue:work ".BackgroundServices::queueConnection()."' satırı var mı (Ayarlar → Arka plan servisleri)" : '')),
                default => null,   // arayüz kapalı: denetlenmez
            };
        }
    }

    /**
     * Denetim 21: dinleyici çalışıyor (istemci kipinde bağlanmayı beklerken de sinyal verir); hat açık mı ayrıca bildirilir. Hat kapalıysa
     * UYARI (santrale / TV'ye mesaj gitmiyor, kuyrukta bekliyor).
     */
    private function link(int $propertyId, string $kind, string $name, string $seen): void
    {
        $i = DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('kind', $kind)->first(['id', 'link_status', 'last_seen_at']);
        $last = $i?->last_seen_at ? 'karşı taraf en son '.CarbonImmutable::parse($i->last_seen_at)->locale('tr')->diffForHumans() : 'karşı taraf hiç görülmedi';
        $queued = $i ? DB::table('pms_pbx_messages')->where('pbx_interface_id', $i->id)->where('direction', 'out')->where('status', 'pending')->count() : 0;
        if ($i?->link_status === 'up') {
            $this->add($name, 'ok', "{$seen}; bağlantı açık");
        } else {
            $this->add($name, 'warn', "{$seen}; bağlantı yok (".($i->link_status ?? '?')."), {$last}; kuyrukta {$queued} mesaj");
        }
    }

    private function nightAudit(object $p): void
    {
        $check = "Gece kapanışı ({$p->code})";
        if ($run = NightAuditService::interrupted((int) $p->id)) {
            $this->add($check, 'fail', "iş günü ilerledi ama {$run->business_date} kapanışı yarıda kaldı (adım {$run->current_step}); Night Audit ekranından sürdürün");

            return;
        }
        $bd = CarbonImmutable::parse($p->current_business_date)->toDateString();
        $run = DB::table('pms_night_audit_runs')->where('property_id', $p->id)->where('business_date', $bd)->first();
        if ($run && $run->status === 'running') {
            $why = NightAuditGate::staleReason($run);
            $why ? $this->add($check, 'fail', "{$bd} kapanışı takılı ({$why}, adım {$run->current_step}); Night Audit ekranından devralın")
                : $this->add($check, 'ok', "{$bd} kapanışı çalışıyor (adım {$run->current_step})");

            return;
        }
        if ($run && $run->status === 'failed') {
            $this->add($check, 'fail', "{$bd} kapanışı hata verdi (adım {$run->current_step}): ".mb_substr((string) $run->notes, 0, 120));

            return;
        }
        // Paralel dönem (docs/28 §28.3): eski PMS asıl sistem, RS PMS'te kapanış kapalı; geride kalan iş günü hata değil bilgidir
        $migration = MigrationSettings::for((int) $p->id);
        if ($migration->shadow() && ! $migration->nightAuditAllowed()) {
            $legacy = MigrationCenter::legacyOpenDay((int) $p->id);
            $this->add($check, 'ok', "paralel dönem: RS {$bd}, Fidelio açık günü ".($legacy ?? 'bilinmiyor').'; RS PMS\'te gece kapanışı kapalı, iş günü geçişte pms:set-business-date ile eşitlenir');

            return;
        }
        $now = CarbonImmutable::now(self::HOTEL_TZ);
        $due = min(23, max(0, (int) GlobalSettings::value((int) $p->id, 'night_audit', 'health_due_hour')));
        $last = DB::table('pms_night_audit_runs')->where('property_id', $p->id)->where('status', 'completed')->orderByDesc('business_date')
            ->first(['business_date', 'finished_at']);
        $lastText = $last ? 'son kapanış '.CarbonImmutable::parse($last->business_date)->toDateString() : 'hiç kapanış yok';
        $overdue = $bd < $now->subDay()->toDateString() || ($bd < $now->toDateString() && $now->hour >= $due);
        $overdue ? $this->add($check, 'fail', "iş günü {$bd} hâlâ açık (otel saati {$now->format('d.m H:i')}, beklenen {$due}:00'a kadar); {$lastText}")
            : $this->add($check, 'ok', "iş günü {$bd}; {$lastText}");
    }

    private function exchangeRates(object $p): void
    {
        $check = "Döviz kurları ({$p->code})";
        $bd = CarbonImmutable::parse($p->current_business_date)->toDateString();
        $source = ExchangeRateService::source((int) $p->id);
        $rules = DB::table('pms_exchange_rate_rules')->where('property_id', $p->id)->when($source !== 'manual', fn ($q) => $q->where('is_auto', true))->orderBy('currency_code')->pluck('currency_code');
        if ($rules->isEmpty()) {
            return;
        }
        $own = fn () => DB::table('pms_exchange_rates')->where('property_id', $p->id)->where('rate_type', 'day')->where('source', '<>', 'fidelio')->whereIn('currency_code', $rules);
        $missing = $rules->diff($own()->where('business_date', $bd)->pluck('currency_code'));
        $stale = $missing->intersect($own()->where('business_date', '<', $bd)->pluck('currency_code'));   // önceden kuru vardı, bugün yok
        $note = ($stale->isNotEmpty() ? "; {$bd} için eksik: ".$stale->implode(', ') : '').($missing->diff($stale)->isNotEmpty() ? '; kuru hiç gelmeyen: '.$missing->diff($stale)->implode(', ') : '');
        if ($source === 'manual') {
            $this->add($check, $stale->isEmpty() && $missing->count() < $rules->count() ? 'ok' : 'warn', "kaynak elle{$note}");

            return;
        }
        $last = ExchangeRateService::lastFetch((int) $p->id);
        $at = $last['at'];
        if ($last['overdue']) {
            $this->add($check, 'fail', 'bugünün kuru alınamadı ('.$source.'); son çekim '.($at ? $at->format('d.m.Y H:i') : 'hiç yok').'; php artisan pms:fetch-exchange-rates ile deneyin (son kur geçerli kalır) ya da Ayarlar → Döviz kurları\'ndan elle girin');

            return;
        }
        $this->add($check, $stale->isEmpty() && ($last['count'] > 0 || $missing->count() < $rules->count()) ? 'ok' : 'warn', "son çekim {$at->format('d.m.Y H:i')} ({$source}, {$last['count']} döviz){$note}");
    }

    private function disk(): void
    {
        $minGb = max(0.1, $this->minFreeGb);
        $paths = ['storage' => storage_path()];
        $backup = (string) config('backup.path');
        if ($backup !== '' && ! str_starts_with(rtrim($backup, '/').'/', rtrim(storage_path(), '/').'/')) {   // varsayılan storage/app/backups zaten storage diskinde
            $paths['yedek'] = $backup;
        }
        if ($copy = config('backup.copy_path')) {
            $paths['yedek kopyası'] = $copy;
        }
        $seen = [];
        foreach ($paths as $label => $path) {
            $free = is_dir($path) ? @disk_free_space($path) : false;
            $total = is_dir($path) ? @disk_total_space($path) : false;
            if ($free === false || ! $total) {
                $this->add("Disk: {$label}", 'fail', "{$path} okunamıyor / yok");

                continue;
            }
            $dev = @stat($path)['dev'] ?? $path;
            if (isset($seen[$dev])) {
                continue;   // aynı disk bir kez
            }
            $seen[$dev] = true;
            $gb = $free / 1024 ** 3;
            $detail = sprintf('%s: %.1f GB boş (%%%d)', $path, $gb, (int) round($free / $total * 100));
            $this->add("Disk: {$label}", $gb < $minGb ? 'fail' : ($gb < 2 * $minGb ? 'warn' : 'ok'), $detail);
        }
    }

    private function backups(): void
    {
        $dir = rtrim((string) (config('backup.path') ?: storage_path('app/backups')), '/');
        $newest = function (string $dir, string $pattern): ?int {
            $times = array_map('filemtime', glob("{$dir}/{$pattern}") ?: []);

            return $times ? max($times) : null;
        };
        $age = fn (?int $t) => $t ? CarbonImmutable::createFromTimestamp($t)->locale('tr')->diffForHumans() : 'hiç yok';

        $db = max($newest($dir, 'rs-pms_*.sql.gz') ?? 0, $newest($dir, 'rs-pms_*.sqlite.gz') ?? 0) ?: null;
        $this->add('Yedek: veritabanı', $db && $db > now()->subHours(26)->getTimestamp() ? 'ok' : 'fail', "{$dir}: son yedek ".$age($db));
        $files = $newest($dir, 'rs-pms_files_*.tar.gz');
        $this->add('Yedek: dosyalar', $files && $files > now()->subHours(50)->getTimestamp() ? 'ok' : 'warn', "{$dir}: son dosya yedeği ".$age($files));
        if ($copy = config('backup.copy_path')) {
            $c = is_dir($copy) ? ($newest(rtrim($copy, '/'), 'rs-pms_*.gz') ?? null) : null;
            $this->add('Yedek: ikinci kopya', $c && $c > now()->subHours(26)->getTimestamp() ? 'ok' : 'fail',
                is_dir($copy) ? "{$copy}: son kopya ".$age($c) : "{$copy} yok / bağlı değil");
        }
    }

    private function scanInbox(object $p): void
    {
        $settings = ScanInboxSettings::get((int) $p->id);
        if (! $settings['enabled']) {
            return;
        }
        $check = "Tarama klasörü ({$p->code})";
        $path = (string) $settings['inbox_path'];
        if ($path === '' || ! is_dir($path) || ! is_readable($path)) {
            $this->add($check, 'fail', ($path ?: '(yol yok)').' yok ya da okunamıyor');

            return;
        }
        $mount = $this->mountOf((string) realpath($path));
        if ($mount === null || ! in_array($mount['type'], self::NETWORK_FS, true)) {
            $this->add($check, 'fail', "{$path} bir ağ paylaşımı olarak bağlı değil".($mount ? " ({$mount['point']} {$mount['type']})" : '').'; sudo mount -a (docs/23)');

            return;
        }
        $health = ScanInboxSettings::health((int) $p->id);
        $health['ok'] === false
            ? $this->add($check, 'fail', "{$path} bağlı ({$mount['type']}) ama son tarama hatası: ".__('pms.scan.errors.'.($health['error'] ?? 'missing')))
            : $this->add($check, 'ok', "{$path} bağlı ({$mount['type']} {$mount['point']})");
    }

    /** @return array{point: string, type: string}|null yolun bulunduğu en uzun bağlama noktası */
    private function mountOf(string $path): ?array
    {
        $best = null;
        foreach (@file(self::$mountsFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (count($f) < 3) {
                continue;
            }
            $point = str_replace('\\040', ' ', $f[1]);
            $inside = $point === '/' || $path === $point || str_starts_with($path, rtrim($point, '/').'/');
            if ($inside && (! $best || strlen($point) >= strlen($best['point']))) {
                $best = ['point' => $point, 'type' => $f[2]];
            }
        }

        return $best;
    }
}
