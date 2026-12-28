<?php

namespace App\Domain\Migration\Sync\Connection;

use App\Support\SafeError;

/**
 * Varsayılan taşıyıcı: Oracle'ın resmî JDBC thin sürücüsüyle konuşan Java köprüsü (resources/fidelio/FidelioBridge.java), bu PHP sürecinin
 * alt süreci. Bağlantı bilgisi ve sorgular stdin'den JSON satırı, sonuç stdout'tan satır satır JSON. Parola yalnız stdin'den gider: komut
 * satırında, ortamda, günlükte yoktur. Köprünün ortamı yalnız PATH ve dil (uygulamanın gizli ortam değişkenleri geçmez).
 *
 * Süre: sorgu zaman aşımı köprüde uygulanır (sürücü + bekçi); PHP ayrıca bundan 20 sn sonra köprüyü öldürür. Bu süreç ölürse köprü stdin'in
 * kapanmasından ya da üst sürecin gitmesinden anlar, kendini sonlandırır.
 */
class JdbcTransport implements FidelioTransport
{
    /** Ekrandaki alanlarla ve köprüyle aynı biçim denetimi (JDBC URL'sine enjeksiyon olmasın) */
    public const HOST = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/';

    public const SERVICE = '/^[A-Za-z0-9][A-Za-z0-9._#$-]{0,127}$/';

    public const USER = '/^[A-Za-z][A-Za-z0-9_#$]{0,127}$/';

    public const FORMS = ['auto', 'service', 'sid'];

    /** @var resource|null */
    private $proc = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @var resource|null */
    private $stderr = null;

    private string $buf = '';

    /** @var array<string, mixed>|null */
    private ?array $info = null;

    /** Sonucu yarıda bırakılmış sorgu (sonraki sorgudan önce okunup atılır) */
    private bool $pending = false;

    /**
     * @param  array{host?: ?string, port?: int|string|null, service?: ?string, service_form?: ?string, username?: ?string, password?: ?string, url?: ?string}  $connection
     */
    public function __construct(private readonly array $connection, private readonly BridgeRuntime $runtime, private readonly int $queryTimeout = 300,
        private readonly int $loginTimeout = 20, private readonly int $fetchSize = 500) {}

    /** @param array<string, mixed> $settings Fidelio aktarımı ayarları */
    public static function fromSettings(array $settings): self
    {
        return new self($settings, BridgeRuntime::fromConfig(), (int) (config('services.fidelio_sync.query_timeout') ?: 300),
            (int) (config('services.fidelio_sync.login_timeout') ?: 20), (int) (config('services.fidelio_sync.fetch_size') ?: 500));
    }

    public function info(): array
    {
        $this->open();

        return ['driver' => 'jdbc', 'version' => $this->info['version'] ?? null, 'form' => $this->info['form'] ?? null, 'jdbc' => $this->info['driver'] ?? null];
    }

    /** Köprünün süreç numarası (test) */
    public function pid(): ?int
    {
        return $this->proc ? (proc_get_status($this->proc)['pid'] ?? null) : null;
    }

    public function select(string $sql): \Generator
    {
        $this->open();
        $this->drain();
        $this->send(['op' => 'query', 'sql' => $sql, 'timeout' => $this->queryTimeout, 'fetch' => $this->fetchSize]);
        $deadline = microtime(true) + $this->queryTimeout + 20;
        $head = $this->readJson($deadline);
        if (isset($head['error'])) {
            throw BridgeException::fromBridge($head);
        }
        $cols = $head['cols'] ?? null;
        if (! is_array($cols)) {
            $this->kill();
            throw new BridgeException('protocol', null, null, 'cols');
        }
        $this->pending = true;
        $n = count($cols);
        while (true) {
            $line = $this->readLine($deadline);
            if (($line[0] ?? '') === '[') {
                $values = json_decode($line, true);
                if (! is_array($values) || count($values) !== $n) {
                    $this->kill();
                    throw new BridgeException('protocol', null, null, 'row');
                }
                yield array_combine($cols, $values);

                continue;
            }
            $this->pending = false;
            $r = json_decode($line, true);
            if (! is_array($r)) {
                $this->kill();
                throw new BridgeException('protocol', null, null, 'line');
            }
            if (isset($r['error'])) {
                throw BridgeException::fromBridge($r);
            }

            return;   // {"end":…}
        }
    }

    public function close(): void
    {
        if (! $this->proc) {
            return;
        }
        if (! $this->pending) {
            @fwrite($this->pipes[0], "{\"op\":\"close\"}\n");
        }
        $this->kill();
    }

    public function __destruct()
    {
        $this->close();
    }

    private function open(): void
    {
        if ($this->proc) {
            return;
        }
        $test = $this->runtime->testMode && ! empty($this->connection['url']);
        if (! $test) {
            $host = trim((string) ($this->connection['host'] ?? ''));
            $service = trim((string) ($this->connection['service'] ?? ''));
            if ($host === '' || $service === '') {
                throw new BridgeException('no_host');
            }
            if (! preg_match(self::HOST, $host) || ! preg_match(self::SERVICE, $service) || ! preg_match(self::USER, (string) ($this->connection['username'] ?? ''))) {
                throw new BridgeException('denied');
            }
        }
        if ($this->runtime->java() === null) {
            throw new BridgeException('no_java');
        }
        if (! $this->runtime->compiled()) {
            throw new BridgeException('no_bridge');
        }
        if (! $test && ! $this->runtime->jars()) {
            throw new BridgeException('no_driver');
        }
        $this->stderr = tmpfile() ?: null;
        $proc = proc_open($this->runtime->command(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $this->stderr ?? ['file', '/dev/null', 'w']],
            $pipes, sys_get_temp_dir(), $this->runtime->env());
        if (! is_resource($proc)) {
            throw new BridgeException('died', null, null, 'proc_open');
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        stream_set_blocking($pipes[1], false);
        $form = (string) ($this->connection['service_form'] ?? 'auto');
        $this->send(['op' => 'connect', 'host' => $this->connection['host'] ?? null, 'port' => (int) ($this->connection['port'] ?? 1521) ?: 1521,
            'service' => $this->connection['service'] ?? null, 'form' => in_array($form, self::FORMS, true) ? $form : 'auto',
            'user' => $this->connection['username'] ?? null, 'password' => (string) ($this->connection['password'] ?? ''), 'login_timeout' => $this->loginTimeout]
            + ($test ? ['url' => $this->connection['url']] : []));
        // JVM açılışı + iki biçim denemesi (servis adı, SID)
        $r = $this->readJson(microtime(true) + 2 * $this->loginTimeout + 20);
        if (($r['ok'] ?? null) !== 'connected') {
            $this->kill();
            throw isset($r['error']) ? BridgeException::fromBridge($r) : new BridgeException('protocol', null, null, 'connect');
        }
        $this->info = $r;
    }

    /** Yarıda bırakılan sonucun kalan satırları okunup atılır (köprü tek sorgu çalıştırır). */
    private function drain(): void
    {
        $deadline = microtime(true) + $this->queryTimeout + 20;
        while ($this->pending) {
            $line = $this->readLine($deadline);
            if (($line[0] ?? '') !== '[') {
                $this->pending = false;
            }
        }
    }

    /** @param array<string, mixed> $msg */
    private function send(array $msg): void
    {
        $line = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (@fwrite($this->pipes[0], $line) !== strlen($line)) {
            $this->died();
        }
        @fflush($this->pipes[0]);
    }

    /** @return array<string, mixed> */
    private function readJson(float $deadline): array
    {
        $line = $this->readLine($deadline);
        $r = json_decode($line, true);
        if (! is_array($r)) {
            $this->kill();
            // Köprünün satırı değil (ör. JVM uyarısı): ne olduğu görünsün; parola hiçbir çıktıda yoktur, yine de gizlenir
            throw new BridgeException('protocol', null, null, 'json: '.mb_substr($this->safe($line), 0, 200));
        }

        return $r;
    }

    private function readLine(float $deadline): string
    {
        while (true) {
            if (($p = strpos($this->buf, "\n")) !== false) {
                $line = substr($this->buf, 0, $p);
                $this->buf = substr($this->buf, $p + 1);

                return $line;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $this->kill();
                throw new BridgeException('timeout', null, null, (string) $this->queryTimeout);
            }
            $read = [$this->pipes[1]];
            $none = null;
            if (@stream_select($read, $none, $none, (int) $left, (int) (fmod($left, 1) * 1_000_000)) === false) {
                continue;   // sinyalle kesildi
            }
            if (! $read) {
                continue;
            }
            $chunk = fread($this->pipes[1], 1 << 16);
            if ($chunk === false || ($chunk === '' && feof($this->pipes[1]))) {
                $this->died();
            }
            $this->buf .= $chunk;
            if (strlen($this->buf) > 64 << 20) {
                $this->kill();
                throw new BridgeException('protocol', null, null, 'line too long');
            }
        }
    }

    /** Köprü beklenmedik çıktı: stderr'in ilk satırı (JVM hatası: Java sürümü, sınıf bulunamadı) değerleri gizlenerek */
    private function died(): never
    {
        $err = '';
        if ($this->stderr) {
            rewind($this->stderr);
            $lines = array_filter(explode("\n", (string) stream_get_contents($this->stderr)), fn ($l) => trim($l) !== '' && ! str_starts_with($l, 'Picked up '));
            $err = (string) (array_values($lines)[0] ?? '');
        }
        $this->kill();
        throw new BridgeException('died', null, null, mb_substr($this->safe($err), 0, 200));
    }

    private function safe(string $text): string
    {
        $secret = (string) ($this->connection['password'] ?? '');

        return SafeError::text(mb_scrub($secret !== '' ? str_replace($secret, '…', $text) : $text));
    }

    private function kill(): void
    {
        $this->pending = false;
        foreach ($this->pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        $this->pipes = [];
        if ($this->proc) {
            // stdin kapandı: köprü kendisi çıkar; çıkmazsa 2 sn sonra öldürülür
            $until = microtime(true) + 2;
            while (($s = proc_get_status($this->proc)) && $s['running'] && microtime(true) < $until) {
                usleep(20_000);
            }
            if (proc_get_status($this->proc)['running']) {
                proc_terminate($this->proc, 9);
            }
            proc_close($this->proc);
            $this->proc = null;
        }
        if ($this->stderr) {
            @fclose($this->stderr);
            $this->stderr = null;
        }
        $this->buf = '';
        $this->info = null;
    }
}
