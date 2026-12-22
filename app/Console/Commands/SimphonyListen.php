<?php

namespace App\Console\Commands;

use App\Domain\Pos\Simphony\FrameBuffer;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Simphony PMS arayüzü dinleyicisi (MF_ENH). Simphony istemci, RS PMS sunucudur: EMC'deki arayüz kaydının TCP Host/Port'u bu
 * dinleyiciyi gösterir. Supervisor altında sürekli çalışır: php artisan pms:simphony-listen --interface=1
 * Yalnız izin verilen IP'lerden (allowed_ips) gelen bağlantı kabul edilir.
 */
class SimphonyListen extends Command
{
    protected $signature = 'pms:simphony-listen {--interface= : pms_pos_interfaces kaydı (boşsa ilk etkin Simphony arayüzü)} {--port= : Portu geçici olarak değiştir}'
        .' {--max-messages=0 : Bu kadar mesajdan sonra temiz çık (0 = sınırsız; Supervisor / systemd yeniden başlatır)}'
        .' {--max-memory=128 : Bellek bu kadar MB\'ı geçince temiz çık (0 = sınırsız)}';

    protected $description = 'Simphony PMS arayüzü (MF_ENH) için TCP dinleyici';

    /** --max-memory alt sınırı için başlangıç belleğinin üstüne bırakılan pay. */
    public const MEMORY_HEADROOM = 16 * 1024 * 1024;

    /**
     * Bellek sınırı (bayt, 0 = sınırsız). Başlangıç belleğinin altındaki sınırda süreç ilk mesajdan önce çıkar ve systemd altında
     * yeniden başlama döngüsü olur: en az başlangıç + 16 MB.
     */
    public static function memoryLimit(int $megabytes, int $startBytes): int
    {
        $limit = max(0, $megabytes) * 1024 * 1024;

        return $limit ? max($limit, $startBytes + self::MEMORY_HEADROOM) : 0;
    }

    public function handle(MessageHandler $handler): int
    {
        // EKSIK-75: uzun ömürlü süreçte sorgu günlüğü her mesajda büyüyordu (~2 KB / mesaj)
        DB::disableQueryLog();
        $maxMessages = max(0, (int) $this->option('max-messages'));
        $maxMemory = self::memoryLimit((int) $this->option('max-memory'), memory_get_usage(true));
        if ($maxMemory > max(0, (int) $this->option('max-memory')) * 1024 * 1024) {
            $this->warn('--max-memory='.$this->option('max-memory').' MB başlangıç belleğinden ('.round(memory_get_usage(true) / 1048576)
                .' MB) az; sınır '.(int) ceil($maxMemory / 1048576).' MB yapıldı.');
        }
        $handled = 0;
        $interface = DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->where('source', 'direct')
            ->when($this->option('interface'), fn ($q, $id) => $q->where('id', $id))->orderBy('id')->first();
        if (! $interface) {
            // Arayüz kapalıyken cron her dakika dener; kayıt dolmasın diye yalnız elle (-v) çalıştırınca yazılır
            if ($this->option('interface') || $this->output->isVerbose()) {
                $this->error('Etkin Simphony arayüzü yok (pms_pos_interfaces).');
            }

            return $this->option('interface') ? self::FAILURE : self::SUCCESS;
        }
        $address = 'tcp://'.$interface->listen_host.':'.($this->option('port') ?: $interface->listen_port);
        $server = @stream_socket_server($address, $errno, $error);
        if (! $server) {
            $this->error("{$address} açılamadı: {$error}");

            return self::FAILURE;
        }
        stream_set_blocking($server, false);
        $allowed = json_decode((string) $interface->allowed_ips, true) ?: [];
        $this->info("Simphony dinleyici {$address} ({$interface->name})".($allowed ? ' — izinli: '.implode(', ', $allowed) : ''));

        $clients = [];
        $buffers = [];
        $running = true;
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () use (&$running) {
                $running = false;
            });
            pcntl_signal(SIGINT, function () use (&$running) {
                $running = false;
            });
        }

        while ($running) {
            Heartbeat::beat('simphony');
            $read = [$server, ...array_values($clients)];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                continue;
            }
            foreach ($read as $stream) {
                if ($stream === $server) {
                    $client = @stream_socket_accept($server, 0, $peer);
                    if (! $client) {
                        continue;
                    }
                    $ip = explode(':', (string) $peer)[0];
                    if ($allowed && ! in_array($ip, $allowed, true)) {
                        $this->warn("Reddedildi: {$peer}");
                        fclose($client);

                        continue;
                    }
                    stream_set_blocking($client, false);
                    $id = (int) $client;
                    $clients[$id] = $client;
                    $buffers[$id] = new FrameBuffer;
                    $this->line("Bağlandı: {$peer}");

                    continue;
                }
                $id = (int) $stream;
                $chunk = fread($stream, 65536);
                if ($chunk === '' || $chunk === false) {
                    if (feof($stream)) {
                        fclose($stream);
                        unset($clients[$id], $buffers[$id]);
                        $this->line('Bağlantı kapandı.');
                    }

                    continue;
                }
                foreach ($buffers[$id]->push($chunk) as $frame) {
                    $handled++;
                    try {
                        $reply = $handler->handleRaw((int) $interface->id, $frame);
                    } catch (\Throwable $e) {
                        report($e);   // denetim 12: tek çerçeve dinleyiciyi düşürmez
                        $this->warn('Çerçeve işlenemedi: '.$e->getMessage());

                        continue;
                    }
                    if ($reply !== '') {
                        fwrite($stream, $reply);
                    }
                    if ($this->output->isVerbose()) {
                        $this->line('← '.self::visible($frame));
                        $this->line('→ '.self::visible($reply));
                    }
                }
            }
            DB::disconnect();   // uzun süre açık bağlantı kalmasın; her mesajda yeniden bağlanır
            if (($maxMessages && $handled >= $maxMessages) || ($maxMemory && memory_get_usage(true) > $maxMemory)) {
                // Yanıtı yazılmış mesajlar arasında çıkılır; Simphony yeniden bağlanır, süreç yöneticisi dinleyiciyi yeniden başlatır
                $this->info("Yeniden başlatma için çıkılıyor ({$handled} mesaj, ".round(memory_get_usage(true) / 1048576).' MB).');
                $running = false;
            }
        }

        foreach ($clients as $client) {
            fclose($client);
        }
        fclose($server);

        return self::SUCCESS;
    }

    private static function visible(string $raw): string
    {
        return strtr($raw, ["\x01" => '<SOH>', "\x02" => '<STX>', "\x03" => '<ETX>', "\x04" => '<EOT>', "\x1c" => '<FS>', "\n" => '[0A]']);
    }
}
