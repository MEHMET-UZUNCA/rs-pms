<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Support\BackgroundServices;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Canlı sistem sağlık denetimi (docs/15 §15.12). İzleme (cron / Zabbix / Nagios) çağırır; HATA varsa çıkış kodu 1, yalnız UYARI ise 0.
 *  - Zamanlayıcı, kuyruk ve arayüz dinleyicileri (Simphony, santral, TV): Heartbeat kaydı (Ayarlar → Arka plan servisleri ile aynı sınırlar).
 *  - Gece kapanışı (tesis başına): takılı / yarıda kalmış / hata vermiş çalışma, ya da iş günü sabah (night_audit.health_due_hour) hâlâ açık.
 *  - Disk: storage ve yedek klasörlerinde boş alan (--min-free-gb altı HATA, iki katının altı UYARI).
 *  - Yedek: son veritabanı yedeği 26 saatten, son dosya yedeği 50 saatten eski değil; ikinci kopya klasörü var.
 *  - Tarama klasörü (ayarı açık tesis): klasör var ve okunuyor, bir ağ paylaşımı (cifs / nfs) olarak bağlı, son tarama hatası yok.
 */
class HealthCheck extends Command
{
    protected $signature = 'pms:health {--json : Sonucu JSON yaz} {--min-free-gb=5 : Bu kadar GB altında boş disk HATA}';

    protected $description = 'Kuyruk / zamanlayıcı, arayüzler, gece kapanışı, disk, yedek ve tarama klasörünü denetle';

    /** Zamanlanmış işler gibi otel saati (routes/console.php). */
    public const HOTEL_TZ = 'Asia/Nicosia';

    /** Bağlı dosya sistemleri listesi (testte değiştirilir). */
    public static string $mountsFile = '/proc/mounts';

    private const NETWORK_FS = ['cifs', 'smb3', 'smbfs', 'nfs', 'nfs4', 'fuse.sshfs', '9p'];

    /** @var list<array{check: string, status: 'ok'|'warn'|'fail', detail: string}> */
    private array $results = [];

    public function handle(): int
    {
        $this->results = [];
        $properties = DB::table('pms_properties')->where('is_active', true)->orderBy('id')->get(['id', 'code', 'current_business_date']);

        $this->services((int) ($properties->first()->id ?? 0));
        foreach ($properties as $p) {
            $this->nightAudit($p);
        }
        $this->disk();
        $this->backups();
        foreach ($properties as $p) {
            $this->scanInbox($p);
        }

        $failed = collect($this->results)->contains('status', 'fail');
        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => ! $failed, 'checked_at' => now()->toIso8601String(), 'checks' => $this->results],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $label = ['ok' => 'TAMAM', 'warn' => 'UYARI', 'fail' => 'HATA'];
            $this->table(['Denetim', 'Durum', 'Ayrıntı'], array_map(fn ($r) => [$r['check'], $label[$r['status']], $r['detail']], $this->results));
            $failed ? $this->error('Sağlık denetimi: HATA var.') : $this->info('Sağlık denetimi: sorun yok.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $check, string $status, string $detail): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    private function services(int $propertyId): void
    {
        foreach (BackgroundServices::list($propertyId) as $s) {
            [$state, $last] = BackgroundServices::state($s);
            $name = 'Servis: '.$s['key'].($s['name'] ? ' ('.$s['name'].')' : '');
            $seen = $last ? 'son sinyal '.$last->locale('tr')->diffForHumans() : 'hiç sinyal yok';
            match ($state) {
                'running' => $this->add($name, 'ok', $seen),
                'stopped' => $this->add($name, 'fail', "durmuş: {$seen} (sınır {$s['limit']} dk)"),
                default => null,   // arayüz kapalı: denetlenmez
            };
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
        $now = CarbonImmutable::now(self::HOTEL_TZ);
        $due = min(23, max(0, (int) GlobalSettings::value((int) $p->id, 'night_audit', 'health_due_hour')));
        $last = DB::table('pms_night_audit_runs')->where('property_id', $p->id)->where('status', 'completed')->orderByDesc('business_date')
            ->first(['business_date', 'finished_at']);
        $lastText = $last ? 'son kapanış '.CarbonImmutable::parse($last->business_date)->toDateString() : 'hiç kapanış yok';
        $overdue = $bd < $now->subDay()->toDateString() || ($bd < $now->toDateString() && $now->hour >= $due);
        $overdue ? $this->add($check, 'fail', "iş günü {$bd} hâlâ açık (otel saati {$now->format('d.m H:i')}, beklenen {$due}:00'a kadar); {$lastText}")
            : $this->add($check, 'ok', "iş günü {$bd}; {$lastText}");
    }

    private function disk(): void
    {
        $minGb = max(0.1, (float) $this->option('min-free-gb'));
        $paths = ['storage' => storage_path()];
        if ($backup = config('backup.path')) {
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
