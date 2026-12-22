<?php

namespace App\Domain\Migration\Sync\Connection;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Support\Heartbeat;
use App\Support\SafeError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Fidelio bağlantı denemesi ve "Kurulacak bileşenler" denetimi (docs/06 §6.6, Geçiş Merkezi → Ön koşullar). İkisi de yalnız CLI'de çalışır:
 * web isteği istek kaydı bırakır (FidelioRequests: test / components), zamanlayıcı ayrı süreçte çalıştırır, sonuç isteğe yazılır. Web
 * havuzunda exec kapalı olabilir; ekran web sürecinin PHP'sine / PATH'ine bakmaz, CLI'nin son sonucunu gösterir.
 */
class ConnectionCheck
{
    /** Bileşen satırları (sırası ekranda) */
    public const ROWS = ['java', 'driver', 'bridge', 'scheduler', 'connection', 'odbc'];

    /** Eksik bileşen için sunucuda çalıştırılacak komut ve kullanıcısı (panel kurmaz, yalnız yazar) */
    public const COMMANDS = [
        'java' => ['root', 'dnf install -y java-17-openjdk-devel'],
        'driver' => ['pms', 'bash scripts/fidelio-surucu.sh'],
        'bridge' => ['pms', 'bash scripts/fidelio-surucu.sh'],
        'scheduler' => ['pms', 'php artisan schedule:run'],
        'odbc' => ['root', 'dnf install -y unixODBC php-odbc'],
    ];

    /** Bağlantı denemesinde okunan profil sayısı (hız ölçümü) */
    public const SAMPLE = 1000;

    public function __construct(private readonly FidelioSyncService $sync) {}

    /**
     * Bağlantı denemesi: bağlanır (sürüm, servis adı / SID biçimi), Türkçe harf gidiş-dönüşü, en büyük profil no ve en yeni 1000 profilin
     * okunma süresi. Türkçe harfler bozuksa istek hata olur (sonuç yine yazılır).
     *
     * @return array<string, mixed>
     */
    public function test(int $propertyId): array
    {
        $source = $this->sync->source($propertyId);
        $info = $source instanceof OdbcFidelioSource ? $source->transportInfo() : ['driver' => 'test', 'version' => null, 'form' => null];
        $probe = $source->ping();
        $got = (string) ($probe['TR'] ?? '');
        $cs = (string) ($probe['CS'] ?? '?');
        $max = $source->maxId('profiles');
        $read = 0;
        $started = hrtime(true);
        if ($max !== null) {
            foreach ($source->page('profiles', ['strategy' => 'id', 'upper' => (string) ((int) $max + 1), 'span' => 2 * self::SAMPLE], self::SAMPLE) as $row) {
                $read++;
            }
        }
        $ms = (int) round((hrtime(true) - $started) / 1_000_000);
        $result = ['at' => now()->toDateTimeString(), 'driver' => $info['driver'] ?? null, 'version' => $info['version'] ?? null, 'form' => $info['form'] ?? null,
            'tr_ok' => $got === OdbcFidelioSource::TR_PROBE, 'cs' => $cs, 'max_profile' => $max, 'read' => $read, 'ms' => $ms];
        $result['message'] = MigrationNote::make('pms.fidelio_sync.test_ok').' '.MigrationNote::make('pms.fidelio_sync.test_details', ['version' => $result['version'] ?? '—',
            'form' => $result['form'] ? '@pms.fidelio_sync.forms.'.$result['form'] : '—', 'max' => $max ?? '—', 'read' => $read, 'ms' => $ms]);
        if (! $result['tr_ok']) {
            $result['error'] = MigrationNote::make('pms.fidelio_sync.charset_bad', ['got' => $got, 'expected' => OdbcFidelioSource::TR_PROBE, 'cs' => $cs]);
        } else {
            $result['message'] .= ' '.MigrationNote::make('pms.fidelio_sync.charset_ok', ['got' => $got, 'cs' => $cs]);
        }

        return $result;
    }

    /**
     * Kurulacak bileşenler (CLI): Java 17 (JDK), Oracle sürücüsü (doğrulanmış SHA-256), derlenmiş köprü (kaynakla aynı sürüm, sürücüyü
     * yükleyebiliyor mu), ODBC seçiliyse pdo_odbc; hepsi yerindeyse bağlantı da denenir. Tam dosya yolu ve parola yazılmaz.
     *
     * @return array<string, mixed>
     */
    public function components(int $propertyId): array
    {
        $settings = $this->sync->settings($propertyId);
        $rows = $this->parts($settings);

        // Bağlantı: bileşenler yerindeyse (ya da ODBC seçiliyse) denenir
        $ready = ($settings['driver'] ?? 'jdbc') === 'odbc' ? ($rows['odbc']['state'] ?? null) === 'ok'
            : collect(['java', 'driver', 'bridge'])->every(fn ($k) => $rows[$k]['state'] === 'ok');
        $connection = null;
        if ($ready) {
            try {
                $t = $this->test($propertyId);
                $connection = ['ok' => ! isset($t['error']), 'message' => $t['error'] ?? $t['message'], 'at' => $t['at']];
            } catch (Throwable $e) {
                $connection = ['ok' => false, 'message' => SafeError::of($e), 'at' => now()->toDateTimeString()];
            }
        }

        return ['at' => now()->toDateTimeString(), 'source' => BridgeRuntime::sourceHash(), 'driver' => $settings['driver'] ?? 'jdbc', 'rows' => $rows, 'connection' => $connection];
    }

    /**
     * Sunucudaki parçalar (bağlanmadan; CLI'de: pms:health de kullanır): Java, sürücü, köprü; ODBC seçiliyse pdo_odbc.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, array{state: string, version: ?string, detail: ?string}>
     */
    public function parts(array $settings): array
    {
        $rt = BridgeRuntime::fromConfig();
        $rows = [];

        // Java 17 (JDK)
        $java = $rt->java();
        $version = $java ? self::javaVersion($java, $rt) : null;
        $major = $version !== null ? (int) (str_starts_with($version, '1.') ? explode('.', $version)[1] : explode('.', $version)[0]) : null;
        $rows['java'] = match (true) {
            $java === null => ['state' => 'missing', 'version' => null, 'detail' => MigrationNote::make('pms.migration.comp.no_java')],
            $major === null || $major < BridgeRuntime::MIN_JAVA => ['state' => 'stale', 'version' => $version, 'detail' => MigrationNote::make('pms.migration.comp.java_old', ['min' => BridgeRuntime::MIN_JAVA])],
            $rt->javac() === null => ['state' => 'missing', 'version' => $version, 'detail' => MigrationNote::make('pms.migration.comp.no_javac')],
            default => ['state' => 'ok', 'version' => $version, 'detail' => null],
        };

        // Oracle sürücüsü: ojdbc + orai18n, SHA-256 bilinen listede, aynı sürüm
        $files = $rt->driverFiles();
        $ojdbc = array_values(array_filter($files, fn ($f) => str_starts_with((string) ($f['name'] ?? $f['file']), 'ojdbc')));
        $i18n = array_values(array_filter($files, fn ($f) => str_starts_with((string) ($f['name'] ?? $f['file']), 'orai18n')));
        $unverified = array_values(array_filter($files, fn ($f) => ! $f['verified']));
        $label = implode(' + ', array_map(fn ($f) => $f['verified'] ? $f['name'].' '.$f['version'] : $f['file'], $files)) ?: null;
        $rows['driver'] = match (true) {
            ! $files || ! $ojdbc => ['state' => 'missing', 'version' => $label, 'detail' => MigrationNote::make('pms.migration.comp.no_driver')],
            ! $i18n => ['state' => 'missing', 'version' => $label, 'detail' => MigrationNote::make('pms.migration.comp.no_orai18n')],
            (bool) $unverified => ['state' => 'stale', 'version' => $label, 'detail' => MigrationNote::make('pms.migration.comp.unverified', ['files' => implode(', ', array_column($unverified, 'file'))])],
            count($ojdbc) > 1 || count($i18n) > 1 || $ojdbc[0]['version'] !== $i18n[0]['version'] => ['state' => 'stale', 'version' => $label, 'detail' => MigrationNote::make('pms.migration.comp.mixed')],
            default => ['state' => 'ok', 'version' => $label, 'detail' => $ojdbc[0]['name'] !== BridgeRuntime::DEFAULT_DRIVER ? MigrationNote::make('pms.migration.comp.fallback') : null],
        };

        // Köprü: derlenmiş, kaynakla aynı sürüm, sürücüyü yükleyebiliyor
        $source = BridgeRuntime::sourceHash();
        if (! $rt->compiled()) {
            $rows['bridge'] = ['state' => 'missing', 'version' => null, 'detail' => MigrationNote::make('pms.migration.comp.no_bridge')];
        } elseif ($rt->compiledHash() !== $source) {
            $rows['bridge'] = ['state' => 'stale', 'version' => null, 'detail' => MigrationNote::make('pms.migration.comp.bridge_old')];
        } elseif ($java === null) {
            $rows['bridge'] = ['state' => 'missing', 'version' => null, 'detail' => MigrationNote::make('pms.migration.comp.no_java')];
        } else {
            try {
                $p = self::probe($rt);
                $rows['bridge'] = ['state' => 'ok', 'version' => MigrationNote::make('pms.migration.comp.bridge_version', ['bridge' => $p['bridge'] ?? '?', 'java' => $p['java'] ?? '?']), 'detail' => null];
                if ($rows['driver']['state'] === 'ok' && (empty($p['driver']) || empty($p['orai18n']))) {
                    $rows['driver'] = ['state' => 'failed', 'version' => $label, 'detail' => MigrationNote::make('pms.migration.comp.driver_not_loaded')];
                }
            } catch (Throwable $e) {
                $rows['bridge'] = ['state' => 'failed', 'version' => null, 'detail' => SafeError::of($e)];
            }
        }

        // ODBC (yalnız ODBC seçiliyse)
        if (($settings['driver'] ?? 'jdbc') === 'odbc') {
            $odbc = in_array('odbc', \PDO::getAvailableDrivers(), true);
            $rows['odbc'] = ['state' => $odbc ? 'ok' : 'missing', 'version' => $odbc ? 'pdo_odbc '.(phpversion('pdo_odbc') ?: '') : null,
                'detail' => $odbc ? null : MigrationNote::make('pms.fidelio_sync.err_no_odbc')];
        }

        return $rows;
    }

    /**
     * Ekran için satırlar: CLI'nin son denetimi (Java, sürücü, köprü, ODBC) + veritabanından canlı bilgiler (zamanlayıcı nabzı, son bağlantı
     * denemesi). Web süreci hiçbir şey çalıştırmaz.
     *
     * @return array{rows: list<array<string, mixed>>, checked_at: ?string, pending: bool, scheduler_ok: bool}
     */
    public function panel(int $propertyId): array
    {
        $requests = app(FidelioRequests::class);
        $settings = $this->sync->settings($propertyId);
        $last = $requests->lastFinished($propertyId, 'components');
        $result = $last && $last->status === 'done' ? (array) json_decode((string) $last->result, true) : [];
        $pending = DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('kind', 'components')
            ->whereIn('status', ['queued', 'running'])->exists();
        $beat = Heartbeat::last('scheduler');
        $schedulerOk = $beat !== null && $beat->gt(now()->subMinutes(3));
        $driver = $settings['driver'] ?? 'jdbc';
        $out = [];
        foreach (self::ROWS as $key) {
            if ($key === 'odbc' && $driver !== 'odbc') {
                continue;   // ODBC yalnız seçiliyse
            }
            if (in_array($key, ['java', 'driver', 'bridge'], true) && $driver === 'odbc') {
                continue;   // JDBC bileşenleri ODBC seçiliyken gerekmez
            }
            $row = match ($key) {
                'scheduler' => ['state' => $schedulerOk ? 'ok' : 'missing', 'version' => null,
                    'detail' => $beat ? __('pms.migration.last_beat', ['at' => $beat->format('d.m.Y H:i')]) : __('pms.migration.never')],
                'connection' => $this->connectionRow($propertyId, $result),
                default => $result['rows'][$key] ?? ['state' => 'unknown', 'version' => null, 'detail' => $last && $last->status === 'failed'
                    ? (string) $last->error : __('pms.migration.comp.not_checked')],
            };
            // Kaynak, denetimden sonra değiştiyse köprü eskidir (depo güncellendi, betik yeniden çalıştırılmalı)
            if ($key === 'bridge' && $row['state'] === 'ok' && ($result['source'] ?? null) !== BridgeRuntime::sourceHash()) {
                $row = ['state' => 'stale', 'version' => $row['version'], 'detail' => __('pms.migration.comp.bridge_old')];
            }
            [$as, $command] = self::COMMANDS[$key] ?? [null, null];
            // HATA-146: CLI'de (zamanlayıcı dilinde) yazılan denetim satırı ve hata, ekranın dilinde
            $row['detail'] = MigrationNote::render(isset($row['detail']) ? (string) $row['detail'] : null);
            $row['version'] = MigrationNote::render(isset($row['version']) ? (string) $row['version'] : null);
            $out[] = ['key' => $key] + $row + ['as' => in_array($row['state'], ['ok', 'unknown'], true) ? null : $as,
                'command' => in_array($row['state'], ['ok', 'unknown'], true) ? null : $command];
        }

        return ['rows' => $out, 'checked_at' => $result['at'] ?? null, 'pending' => $pending, 'scheduler_ok' => $schedulerOk];
    }

    /** CLI'nin son bileşen denetiminin satırları (yoksa boş). @return array<string, array<string, mixed>> */
    public function lastRows(int $propertyId): array
    {
        $last = app(FidelioRequests::class)->lastFinished($propertyId, 'components');

        return $last && $last->status === 'done' ? (array) (json_decode((string) $last->result, true)['rows'] ?? []) : [];
    }

    /** Son bağlantı denemesi: "Bağlantıyı dene" isteği ya da bileşen denetiminin denemesi, hangisi yeniyse. @param array<string, mixed> $components */
    private function connectionRow(int $propertyId, array $components): array
    {
        $test = app(FidelioRequests::class)->lastFinished($propertyId, 'test');
        $candidates = [];
        if ($test) {
            $r = (array) json_decode((string) $test->result, true);
            $candidates[] = ['ok' => $test->status === 'done', 'message' => $test->status === 'done' ? (string) ($r['message'] ?? '') : (string) $test->error,
                'at' => (string) $test->finished_at];
        }
        if (! empty($components['connection'])) {
            $candidates[] = $components['connection'];
        }
        usort($candidates, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        $c = $candidates[0] ?? null;
        if (! $c) {
            return ['state' => 'unknown', 'version' => null, 'detail' => __('pms.migration.comp.never_tested')];
        }

        return ['state' => $c['ok'] ? 'ok' : 'failed', 'version' => Carbon::parse($c['at'])->format('d.m.Y H:i'), 'detail' => $c['message']];
    }

    /** `java -version` (stderr) → "17.0.13" */
    public static function javaVersion(string $java, BridgeRuntime $rt): ?string
    {
        $p = new Process([$java, '-version'], null, $rt->env(), null, 20);
        try {
            $p->run();
        } catch (Throwable) {
            return null;
        }

        return preg_match('/version "([^"]+)"/', $p->getErrorOutput().$p->getOutput(), $m) ? $m[1] : null;
    }

    /**
     * Köprü sürücüyü yükleyebiliyor mu (bağlanmaz): {"op":"probe"}.
     *
     * @return array<string, mixed>
     */
    public static function probe(BridgeRuntime $rt, int $seconds = 30): array
    {
        $proc = proc_open($rt->command(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, sys_get_temp_dir(), $rt->env());
        if (! is_resource($proc)) {
            throw new BridgeException('died', null, null, 'proc_open');
        }
        fwrite($pipes[0], "{\"op\":\"probe\"}\n");
        fflush($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $buf = '';
        $until = microtime(true) + $seconds;
        while (! str_contains($buf, "\n") && microtime(true) < $until) {
            $r = [$pipes[1]];
            $n = null;
            if (@stream_select($r, $n, $n, 1) && $r) {
                $chunk = fread($pipes[1], 8192);
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $buf .= $chunk;
            }
        }
        @fclose($pipes[0]);
        @fclose($pipes[1]);
        if (proc_get_status($proc)['running']) {
            usleep(200_000);
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
        }
        proc_close($proc);
        $r = json_decode(strtok($buf, "\n") ?: '', true);
        if (! is_array($r) || ($r['ok'] ?? null) !== 'probe') {
            throw new BridgeException('died', null, null, '@pms.migration.comp.probe_failed');
        }

        return $r;
    }
}
