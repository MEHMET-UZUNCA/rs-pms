<?php

namespace App\Domain\Pos\Simphony\Relay;

/**
 * Aktarıcıdan yazıcı sürece (JournalWriter) beklemeyen boru. Diski yalnız yazıcı bekler: disk dolu, yavaş ya da yazıcı donmuş olsa da
 * aktarım sürer; bekleyen kopya bellekte tutulur (en çok LIMIT), sonrası sayılarak atılır (dropped). Yazıcı ölürse yeniden başlatılır.
 */
final class JournalPipe
{
    public const LIMIT = 16 * 1024 * 1024;

    public int $dropped = 0;

    public int $restarts = 0;

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $pipe = null;

    /** @var \SplQueue<string> */
    private \SplQueue $lines;

    private int $bytes = 0;

    private int $sent = 0;   // ilk satırın boruya yazılmış kısmı

    private float $startedAt = 0.0;

    /** @param list<string> $command */
    public function __construct(private readonly array $command)
    {
        $this->lines = new \SplQueue;
    }

    /** @param array<string, mixed> $record */
    public function push(array $record): void
    {
        $line = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        if ($this->bytes + strlen($line) > self::LIMIT) {
            $record['k'] === 's' || $this->dropped++;

            return;
        }
        $this->lines->enqueue($line);
        $this->bytes += strlen($line);
    }

    public function queued(): int
    {
        return $this->bytes;
    }

    /** @return resource|null yazmayı bekleyen boru (stream_select için) */
    public function waiting()
    {
        return $this->bytes > 0 ? $this->pipe : null;
    }

    /** Yazıcıyı ayakta tutar: ölmüşse saniyede en çok bir kez yeniden başlatır. */
    public function keepAlive(): void
    {
        if ($this->process !== null && proc_get_status($this->process)['running']) {
            return;
        }
        if (microtime(true) - $this->startedAt < 1) {
            return;
        }
        if ($this->process !== null) {
            $this->restarts++;
        }
        $this->startedAt = microtime(true);
        $this->pipe = $this->process = null;
        $this->sent = 0;   // yarım giden satır yeni yazıcıya baştan
        $process = @proc_open($this->detached(), [0 => ['pipe', 'r']], $pipes);
        if (is_resource($process)) {
            $this->process = $process;
            $this->pipe = $pipes[0];
            stream_set_blocking($this->pipe, false);
        }
    }

    public function flush(): void
    {
        while ($this->pipe !== null && ! $this->lines->isEmpty()) {
            $line = $this->lines->bottom();
            $written = @fwrite($this->pipe, $this->sent ? substr($line, $this->sent) : $line);
            if ($written === false || $written === 0) {
                return;   // boru dolu ya da yazıcı öldü (keepAlive görür)
            }
            $this->sent += $written;
            if ($this->sent < strlen($line)) {
                return;
            }
            $this->lines->dequeue();
            $this->bytes -= strlen($line);
            $this->sent = 0;
        }
    }

    /** Temiz çıkış: kalan kopya en çok $seconds içinde boruya; yazıcı boru kapanınca kalanı diske yazıp çıkar. */
    public function close(float $seconds = 3): void
    {
        $until = microtime(true) + $seconds;
        while ($this->bytes > 0 && $this->pipe !== null && microtime(true) < $until) {
            $this->flush();
            usleep(5000);
        }
        if ($this->pipe !== null) {
            fclose($this->pipe);
            $this->pipe = null;
        }
    }

    public function pid(): ?int
    {
        return $this->process !== null ? proc_get_status($this->process)['pid'] : null;
    }

    /**
     * PHP soketleri çocuk sürece miras kalır: yazıcı dinleme portunu ve kasa bağlantısını açık tutardı (aktarıcı yeniden başlayamaz).
     * Açık tanıtıcılar kapatılıp öyle başlatılır.
     *
     * @return list<string>
     */
    private function detached(): array
    {
        $close = '';
        foreach (@scandir('/proc/self/fd') ?: [] as $fd) {
            if (ctype_digit($fd) && (int) $fd > 2) {
                $close .= "exec {$fd}>&-; ";
            }
        }

        return $close !== '' && is_executable('/bin/bash') ? ['/bin/bash', '-c', $close.'exec "$@"', 'aktarici', ...$this->command] : $this->command;
    }
}
