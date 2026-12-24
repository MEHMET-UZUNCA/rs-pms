<?php

namespace App\Domain\Pos\Simphony\Relay;

use App\Domain\Pos\Simphony\FrameBuffer;

/**
 * Aktarıcının yazıcı süreci: borudan gelen ham baytları çerçevelere ayırır, her çerçeveyi bir satır olarak günün dosyasına yazar ve diske
 * indirir (fsync). Yazamazsa (disk dolu) aynı satırı bekleyip yeniden dener. Boru kapanınca kalanı yazıp çıkar; SIGTERM'i yok sayar.
 *   {"t": zaman (µs'li epoch), "c": bağlantı, "d": "in" Simphony'den | "out" IFC8'den, "f": base64 çerçeve}
 */
final class JournalWriter
{
    /** EOT'suz büyüyen veri belleği doldurmasın (Oracle: ileti en çok 32 KB). */
    private const MAX_PARTIAL = 1024 * 1024;

    /** @var array<string, array{0: FrameBuffer, 1: int}> bağlantı|yön → çerçeve ayırıcı, bekleyen bayt */
    private array $buffers = [];

    /** @var resource|null */
    private $file = null;

    private string $name = '';

    private bool $dirty = false;

    private int $written = 0;

    private ?string $error = null;

    public function __construct(private readonly RelayFiles $files) {}

    /** @param resource $input */
    public function run($input): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, SIG_IGN);
            pcntl_signal(SIGINT, SIG_IGN);
        }
        while (($line = fgets($input)) !== false) {
            $r = json_decode($line, true);
            if (! is_array($r)) {
                continue;
            }
            match ($r['k'] ?? '') {
                'd' => $this->data($r),
                's' => $this->status($r['s']),
                'x' => $this->closed($r),
                default => null,
            };
            if (isset($r['m'])) {
                echo date('Y-m-d H:i:s').' '.$r['m']."\n";
            }
        }
    }

    /** @param array<string, mixed> $r */
    private function data(array $r): void
    {
        $key = $r['c'].'|'.$r['d'];
        $chunk = (string) base64_decode($r['b']);
        $this->buffers[$key] ??= [new FrameBuffer, 0];
        $frames = $this->buffers[$key][0]->push($chunk);
        $this->buffers[$key][1] = $frames ? 0 : $this->buffers[$key][1] + strlen($chunk);
        if ($this->buffers[$key][1] > self::MAX_PARTIAL) {
            unset($this->buffers[$key]);
        }
        foreach ($frames as $frame) {
            $this->append((float) $r['t'], json_encode(['t' => $r['t'], 'c' => $r['c'], 'd' => $r['d'], 'f' => base64_encode($frame)])."\n");
        }
        if ($this->dirty) {
            @fsync($this->file);
            $this->dirty = false;
        }
    }

    /** @param array<string, mixed> $r */
    private function closed(array $r): void
    {
        unset($this->buffers[$r['c'].'|in'], $this->buffers[$r['c'].'|out']);
    }

    private function append(float $t, string $line): void
    {
        while (! $this->tryAppend('journal-'.date('Ymd', (int) $t).'.jsonl', $line)) {
            $why = error_get_last()['message'] ?? 'yazılamadı';
            if ($this->error === null) {
                echo date('Y-m-d H:i:s')." HATA: kopya diske yazılamıyor ({$why}); aktarım sürüyor, yeniden denenecek\n";
            }
            $this->error = $why;
            sleep(1);
        }
        $this->error = null;
        $this->written++;
        $this->dirty = true;
    }

    private function tryAppend(string $name, string $line): bool
    {
        if ($this->file === null || $this->name !== $name) {
            $path = $this->files->path($name);
            $this->file = @fopen($path, 'c+b') ?: null;
            if ($this->file === null) {
                return false;
            }
            @chmod($path, 0600);
            $this->name = $name;
            // Önceki yazıcı satır ortasında öldüyse yarım satır bir sonrakini bozmasın
            fseek($this->file, 0, SEEK_END);
            if (ftell($this->file) > 0) {
                fseek($this->file, -1, SEEK_END);
                if (fgetc($this->file) !== "\n") {
                    $line = "\n".$line;
                }
            }
        }
        fseek($this->file, 0, SEEK_END);
        $at = (int) ftell($this->file);
        if (@fwrite($this->file, $line) === strlen($line) && @fflush($this->file)) {
            return true;
        }
        @ftruncate($this->file, $at);
        $this->file = null;

        return false;
    }

    /** @param array<string, mixed> $status */
    private function status(array $status): void
    {
        $this->files->write(RelayFiles::STATUS, $status + ['written' => $this->written, 'written_at' => microtime(true)]);
    }
}
