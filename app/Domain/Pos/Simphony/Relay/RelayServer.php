<?php

namespace App\Domain\Pos\Simphony\Relay;

/**
 * Simphony aktarıcısı (docs/04 §4.8): Simphony → RS PMS → IFC8. Gelen baytlar değiştirilmeden IFC8'e, IFC8'in baytları değiştirilmeden
 * Simphony'ye gider; RS PMS hiçbir zaman cevap üretmez. Kopya yalnız iletildikten sonra JournalPipe'a bırakılır.
 *
 *  - Veritabanı, Redis, Laravel ve disk bu süreçte beklenmez. Tek disk işi, ayar dosyasının değişip değişmediğine bakmaktır.
 *  - Her Simphony bağlantısına bir IFC8 bağlantısı açılır; Simphony bağlanmadan IFC8'e hiç bağlanılmaz. IFC8 bir portta tek istemci tutar
 *    ve yeni bağlanan eskisini düşürür (E94145 XML POS belgesi, Client/Server): bu yüzden yoklama bağlantısı da açılmaz ve izin listesinde
 *    olmayan adres IFC8'e ulaşmadan kapatılır.
 *  - IFC8'e bağlanılamazsa Simphony'nin bağlantısı kapatılır; bir taraf koparsa öteki de kapanır.
 */
final class RelayServer
{
    private const CONNECT_SECONDS = 5;

    private const DRAIN_SECONDS = 2;

    private const BUFFER = 1024 * 1024;

    /** @var array<string, mixed> */
    private array $config = ['active' => false];

    private int $configSeen = -1;

    /** @var resource|null */
    private $server = null;

    /** @var array<string, \stdClass> */
    private array $links = [];

    private bool $running = true;

    private int $counter = 0;

    private string $run;

    /** @var array<string, mixed> */
    private array $status;

    public function __construct(private readonly RelayFiles $files, private readonly JournalPipe $journal)
    {
        $this->run = base_convert((string) (int) (microtime(true) * 1000), 10, 36);
        $this->status = ['pid' => getmypid(), 'version' => RelayFiles::version(), 'started_at' => microtime(true), 'listening' => null, 'error' => null, 'connections' => 0, 'total' => 0,
            'refused' => 0, 'last_in' => null, 'last_out' => null, 'upstream_ok_at' => null, 'upstream_error' => null, 'upstream_error_at' => null];
    }

    public function run(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () {
                    $this->running = false;
                });
            }
        }
        $tick = $statusAt = 0.0;
        while ($this->running) {
            $now = microtime(true);
            if ($now - $tick >= 1) {
                $tick = $now;
                $this->reconfigure();
                $this->listen();
                $this->journal->keepAlive();
                if ($now - $statusAt >= 5) {
                    $statusAt = $now;
                    $this->report();
                }
            }
            $this->step();
            $this->journal->flush();
        }
        $this->stopListening();
        foreach ($this->links as $link) {
            $this->drop($link, 'aktarıcı durdu');
        }
        $this->status['error'] = 'durduruldu';
        $this->report();
        $this->journal->close();
    }

    /** Ayar dosyası değiştiyse uygular; okunamayan / bozuk dosyada eski ayar sürer. */
    private function reconfigure(): void
    {
        $path = $this->files->path(RelayFiles::CONFIG);
        clearstatcache(true, $path);
        $stat = @stat($path);
        $seen = $stat ? crc32($stat['mtime'].'|'.$stat['ino'].'|'.$stat['size']) : 0;
        if ($seen === $this->configSeen || ! ($config = $this->files->read(RelayFiles::CONFIG))) {
            return;
        }
        $this->configSeen = $seen;
        $old = $this->config;
        $this->config = $config;
        $changed = fn (string ...$keys) => array_filter($keys, fn ($k) => ($old[$k] ?? null) !== ($config[$k] ?? null)) !== [];
        if ($changed('active', 'listen_host', 'listen_port')) {
            $this->stopListening();
        }
        if ($changed('active', 'listen_host', 'listen_port', 'relay_host', 'relay_port')) {
            foreach ($this->links as $link) {
                $this->drop($link, 'ayar değişti');
            }
        }
    }

    private function listen(): void
    {
        if (empty($this->config['active']) || $this->server !== null) {
            return;
        }
        $address = 'tcp://'.$this->config['listen_host'].':'.$this->config['listen_port'];
        $context = stream_context_create(['socket' => ['tcp_nodelay' => true, 'backlog' => 16]]);
        $server = @stream_socket_server($address, $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if (! $server) {
            if ($this->status['error'] !== $error) {
                $this->note("HATA: {$address} açılamadı: {$error}");
            }
            $this->status['error'] = $error;

            return;
        }
        stream_set_blocking($server, false);
        $this->server = $server;
        $this->status['listening'] = $this->config['listen_host'].':'.$this->config['listen_port'];
        $this->status['error'] = null;
        $this->note("Dinleniyor {$address} → {$this->upstream()}");
    }

    private function stopListening(): void
    {
        if ($this->server !== null) {
            fclose($this->server);
            $this->server = null;
        }
        $this->status['listening'] = null;
        $this->status['error'] = null;
    }

    private function upstream(): string
    {
        return ($this->config['relay_host'] ?? '').':'.($this->config['relay_port'] ?? '');
    }

    /** Bir select turu: en çok 1 sn bekler. */
    private function step(): void
    {
        $read = $write = [];
        if ($this->server !== null) {
            $read['server'] = $this->server;
        }
        foreach ($this->links as $id => $l) {
            if ($l->connecting) {
                $write['u'.$id] = $l->up;

                continue;
            }
            if (! $l->clientEof && strlen($l->toUp) < self::BUFFER) {
                $read['c'.$id] = $l->client;
            }
            if (! $l->upEof && strlen($l->toClient) < self::BUFFER) {
                $read['u'.$id] = $l->up;
            }
            if ($l->toUp !== '') {
                $write['u'.$id] = $l->up;
            }
            if ($l->toClient !== '') {
                $write['c'.$id] = $l->client;
            }
        }
        if ($pipe = $this->journal->waiting()) {
            $write['journal'] = $pipe;
        }
        if ($read === [] && $write === []) {
            usleep(250_000);

            return;
        }
        $except = null;
        $ready = @stream_select($read, $write, $except, 1);
        if ($ready === false) {
            return;   // sinyal
        }
        foreach ($write as $key => $stream) {
            $l = $this->links[substr($key, 1)] ?? null;
            if ($l && $key[0] === 'u') {
                $l->connecting ? $this->connected($l) : $this->send($l, 'up');
            } elseif ($l && $key !== 'journal') {
                $this->send($l, 'client');
            }
        }
        foreach ($read as $key => $stream) {
            if ($key === 'server') {
                $this->accept();
            } elseif ($l = $this->links[substr($key, 1)] ?? null) {
                $this->receive($l, $key[0] === 'c' ? 'client' : 'up');
            }
        }
        $now = microtime(true);
        foreach ($this->links as $l) {
            if ($l->deadline !== null && $now > $l->deadline) {
                $l->connecting ? $this->unreachable($l, self::CONNECT_SECONDS.' sn içinde bağlanılamadı') : $this->drop($l, 'kapandı');
            } elseif (! $l->connecting) {
                $this->finish($l);
            }
        }
    }

    private function accept(): void
    {
        $client = @stream_socket_accept($this->server, 0, $peer);
        if (! $client) {
            return;
        }
        $ip = substr((string) $peer, 0, (int) strrpos((string) $peer, ':'));
        if (! in_array($ip, $this->config['allowed'] ?? [], true)) {
            fclose($client);
            $this->status['refused']++;
            if ($this->status['refused'] % 100 === 1) {
                $this->note("Reddedildi (izin listesinde yok): {$peer}");
            }

            return;
        }
        $this->tune($client);
        $l = new \stdClass;
        $l->id = $this->run.'-'.++$this->counter;
        [$l->client, $l->peer, $l->toUp, $l->toClient] = [$client, $peer, '', ''];
        [$l->clientEof, $l->upEof, $l->shut, $l->connecting] = [false, false, false, true];
        $l->deadline = microtime(true) + self::CONNECT_SECONDS;
        $this->status['total']++;
        $context = stream_context_create(['socket' => ['tcp_nodelay' => true]]);
        $up = @stream_socket_client('tcp://'.$this->upstream(), $code, $error, self::CONNECT_SECONDS, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
        if (! $up) {
            $l->up = null;
            $this->unreachable($l, (string) $error);

            return;
        }
        stream_set_blocking($up, false);
        $l->up = $up;
        $this->links[$l->id] = $l;
    }

    private function connected(\stdClass $l): void
    {
        if (@stream_socket_get_name($l->up, true) === false) {
            $this->unreachable($l, 'bağlantı reddedildi');

            return;
        }
        $this->tune($l->up);
        $l->connecting = false;
        $l->deadline = null;
        $this->status['upstream_ok_at'] = microtime(true);
        $this->status['upstream_error'] = null;
        $this->note("Bağlandı: {$l->peer} → {$this->upstream()} [{$l->id}]");
    }

    /** IFC8 kapalı: Simphony de bağlantısının kapandığını görür (cevap üretilmez). */
    private function unreachable(\stdClass $l, string $why): void
    {
        if ($this->status['upstream_error'] === null) {
            $this->note("HATA: IFC8 {$this->upstream()}: {$why}; Simphony bağlantısı kapatıldı");
        }
        $this->status['upstream_error'] = $why;
        $this->status['upstream_error_at'] = microtime(true);
        $this->drop($l);
    }

    private function receive(\stdClass $l, string $from): void
    {
        $chunk = @fread($from === 'client' ? $l->client : $l->up, 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($from === 'client' ? $l->client : $l->up)) {
                $from === 'client' ? $l->clientEof = true : $l->upEof = true;
            }

            return;
        }
        $t = microtime(true);
        if ($from === 'client') {
            $l->toUp .= $chunk;
            $this->send($l, 'up');
            $this->status['last_in'] = $t;
        } else {
            $l->toClient .= $chunk;
            $this->send($l, 'client');
            $this->status['last_out'] = $t;
        }
        // Kopya iletimden sonra; buradan sonrası aktarımı bekletemez
        $this->journal->push(['k' => 'd', 't' => round($t, 6), 'c' => $l->id, 'd' => $from === 'client' ? 'in' : 'out', 'b' => base64_encode($chunk)]);
    }

    private function send(\stdClass $l, string $to): void
    {
        $data = $to === 'up' ? $l->toUp : $l->toClient;
        if ($data === '') {
            return;
        }
        $written = @fwrite($to === 'up' ? $l->up : $l->client, $data);
        if ($written === false) {   // karşı taraf gitmiş: ona gidecek veri düşer, öteki yönden kalan yine okunur
            $written = strlen($data);
            $to === 'up' ? $l->upEof = true : $l->clientEof = true;
        }
        $rest = (string) substr($data, $written);
        $to === 'up' ? $l->toUp = $rest : $l->toClient = $rest;
    }

    /** Kapanış öteki tarafa taşınır: önce bekleyen baytlar gider, sonra kapanır. */
    private function finish(\stdClass $l): void
    {
        if ($l->upEof && $l->toClient === '') {
            $this->drop($l, 'IFC8 kapattı');
        } elseif ($l->clientEof && $l->toUp === '' && ! $l->shut) {
            $l->shut = true;
            @stream_socket_shutdown($l->up, STREAM_SHUT_WR);
            $l->deadline = microtime(true) + self::DRAIN_SECONDS;   // geç gelen Fidelio cevabı kopyaya girsin
        } elseif (($l->upEof || $l->clientEof) && $l->deadline === null) {
            $l->deadline = microtime(true) + self::DRAIN_SECONDS;
        }
    }

    private function drop(\stdClass $l, ?string $why = null): void
    {
        unset($this->links[$l->id]);
        foreach ([$l->up, $l->client] as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        $this->journal->push(['k' => 'x', 'c' => $l->id] + ($why !== null ? ['m' => "Bağlantı bitti: {$l->peer} ({$why}) [{$l->id}]"] : []));
    }

    /** Ping kapalı (EMC seçenek 9): ölü bağlantıyı işletim sistemi fark etsin. @param resource $stream */
    private function tune($stream): void
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        if (function_exists('socket_import_stream') && ($socket = @socket_import_stream($stream))) {
            @socket_set_option($socket, SOL_SOCKET, SO_KEEPALIVE, 1);
        }
    }

    private function note(string $message): void
    {
        $this->journal->push(['k' => 'm', 'm' => $message]);
    }

    private function report(): void
    {
        $this->status['connections'] = count($this->links);
        $this->journal->push(['k' => 's', 's' => ['at' => microtime(true), 'active' => ! empty($this->config['active']), 'upstream' => $this->upstream(),
            'dropped' => $this->journal->dropped, 'writer_restarts' => $this->journal->restarts, 'queued' => $this->journal->queued()] + $this->status]);
    }
}
