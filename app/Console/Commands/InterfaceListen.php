<?php

namespace App\Console\Commands;

use App\Domain\Pbx\FiasBuffer;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * FIAS arayüz servisi — santral (--kind=pbx) ve Playroom IPTV (--kind=tv) ayrı süreçlerde, ayrı cron satırlarıyla çalışır (docs/16-arayuzler.md).
 * İki bağlantı kipi:
 *  server: santral RS PMS'e bağlanır (santralde PMS IP / port bu sunucu);  client: RS PMS santrale bağlanır, bağlantı koparsa yeniden dener.
 * Bağlantı açıkken kuyruktaki mesajlar (check-in, check-out, yetki …) sırayla gönderilir; santralden gelen ücretler folyoya yazılır.
 * Denetim 8: mesaj bütün baytları sokete yazılınca "gönderildi" olur (bloklamayan sokette fwrite eksik yazabilir). Yazma süresi dolarsa
 * bağlantı kapatılır (yarım çerçeve hattı bozar), mesaj ve sonrakiler kuyrukta kalır. Kopan bağlantıdan sonra hat yeniden açılınca
 * bütün odalar yeniden eşitlenir (DS / GI / DE): kopmadan hemen önce gönderilenlerin santrale ulaşıp ulaşmadığı bilinemez.
 * Cron her dakika başlatır (flock ile tek kopya):
 *   php artisan pms:interface-listen --kind=pbx      php artisan pms:interface-listen --kind=tv
 */
class InterfaceListen extends Command
{
    protected $signature = 'pms:interface-listen {--kind=pbx : pbx (santral) ya da tv (Playroom IPTV)} {--interface= : pms_pbx_interfaces kaydı (boşsa bu türün ilk etkin arayüzü)} {--port= : Portu geçici olarak değiştir}';

    protected $description = 'FIAS arayüz servisi (santral / Playroom IPTV)';

    private bool $running = true;

    private ?float $connectedAt = null;

    /** Bir mesajın bütün baytlarını yazmak için en çok beklenen süre (sn); santral bu sürede okumazsa bağlantı kapatılır. */
    public const WRITE_TIMEOUT = 15;

    /** Hat açılınca yeniden eşitle: bağlantı koptu (ya da önceki süreç hattı açık bırakıp düştü) ve santral kendisi DR istemedi. */
    private bool $resync = false;

    private PbxService $pbx;

    public function handle(PbxService $pbx): int
    {
        DB::disableQueryLog();   // EKSIK-75: uzun ömürlü süreç, sorgu günlüğü büyümesin
        $interface = $this->interface();
        if (! $interface) {
            if ($this->option('interface') || $this->output->isVerbose()) {
                $this->error('Etkin '.$this->option('kind').' arayüzü yok (Ayarlar → Arayüzler).');
            }

            return $this->option('interface') ? self::FAILURE : self::SUCCESS;
        }
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () {
                    $this->running = false;
                });
            }
        }
        $port = (int) ($this->option('port') ?: $interface->port);
        $this->pbx = $pbx;
        $this->resync = $interface->link_status === 'up';   // önceki süreç bağlantı açıkken düştü

        return $interface->mode === 'client' ? $this->client($pbx, $interface, $port) : $this->server($pbx, $interface, $port);
    }

    private function server(PbxService $pbx, object $interface, int $port): int
    {
        $address = 'tcp://'.$interface->host.':'.$port;
        $server = @stream_socket_server($address, $errno, $error);
        if (! $server) {
            $this->error("{$address} açılamadı: {$error}");

            return self::FAILURE;
        }
        stream_set_blocking($server, false);
        $allowed = json_decode((string) $interface->allowed_ips, true) ?: [];
        $this->info("Arayüz dinleyici {$address} ({$interface->name})");
        $client = null;
        $buffer = new FiasBuffer;
        while ($this->running) {
            Heartbeat::beat('interface-'.$interface->kind);
            $read = array_filter([$server, $client]);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) !== false) {
                foreach ($read as $stream) {
                    if (! is_resource($stream)) {
                        continue;   // aynı turda yeni bağlantı geldi, eskisi kapatıldı
                    }
                    if ($stream === $server) {
                        $new = @stream_socket_accept($server, 0, $peer);
                        if (! $new) {
                            continue;
                        }
                        if ($allowed && ! in_array(explode(':', (string) $peer)[0], $allowed, true)) {
                            $this->warn("Reddedildi: {$peer}");
                            fclose($new);

                            continue;
                        }
                        if ($client) {
                            fclose($client);   // santral yeniden bağlandı: eskisi kapanır
                        }
                        stream_set_blocking($new, false);
                        [$client, $buffer] = [$new, new FiasBuffer];
                        $this->line("Bağlandı: {$peer}");
                        $this->connectedAt = microtime(true);
                        if (! $this->send($client, new FiasRecord('LS', $this->stamp()))) {
                            fclose($client);
                            $client = null;
                            $this->down($interface);
                        }

                        continue;
                    }
                    if (! $this->receive($pbx, $interface, $stream, $buffer)) {
                        fclose($stream);
                        $client = null;
                        $this->down($interface);
                    }
                }
            }
            if ($client && ! $this->flush($interface, $client)) {
                fclose($client);
                $client = null;
                $this->down($interface);
            }
            $this->release();
        }
        if ($client) {
            fclose($client);
        }
        fclose($server);
        $this->down($interface);

        return self::SUCCESS;
    }

    private function client(PbxService $pbx, object $interface, int $port): int
    {
        $address = 'tcp://'.$interface->host.':'.$port;
        $this->info("Bağlanılıyor: {$address} ({$interface->name})");
        while ($this->running) {
            Heartbeat::beat('interface-'.$interface->kind);
            $stream = @stream_socket_client($address, $errno, $error, 5);
            if (! $stream) {
                $this->warn("Bağlanamadı ({$error}); 10 sn sonra yeniden.");
                $this->down($interface);
                sleep(10);

                continue;
            }
            stream_set_blocking($stream, false);
            $buffer = new FiasBuffer;
            $this->line('Bağlandı.');
            $this->connectedAt = microtime(true);
            $open = $this->send($stream, new FiasRecord('LS', $this->stamp()));
            while ($open && $this->running) {
                Heartbeat::beat('interface-'.$interface->kind);
                $read = [$stream];
                $write = $except = null;
                if (@stream_select($read, $write, $except, 1) !== false && $read && ! $this->receive($pbx, $interface, $stream, $buffer)) {
                    break;
                }
                if (! $this->flush($interface, $stream)) {
                    break;
                }
                $this->release();
            }
            fclose($stream);
            $this->down($interface);
        }

        return self::SUCCESS;
    }

    /** Gelen veriyi işler; bağlantı kapandıysa false. */
    private function receive(PbxService $pbx, object $interface, $stream, FiasBuffer $buffer): bool
    {
        $chunk = fread($stream, 65536);
        if ($chunk === '' || $chunk === false) {
            return ! feof($stream);
        }
        foreach ($buffer->push($chunk) as $raw) {
            $record = FiasRecord::decode($raw);
            $this->verbose('← '.$record->text());
            if ($record->type === 'DR') {
                $this->resync = false;   // santral eşitlemeyi kendisi istedi: cevap DS / GI / DE
            }
            try {
                $replies = $pbx->handle($this->interface((int) $interface->id) ?? $interface, $record);
            } catch (\Throwable $e) {
                // Denetim 12: tek bozuk kayıt dinleyiciyi düşürmez (cron yeniden başlatsa santral aynı kaydı yeniden gönderir, yine düşerdi)
                report($e);
                $this->warn('Kayıt işlenemedi ('.$record->type.'): '.$e->getMessage());

                continue;
            }
            $declared = json_decode((string) DB::table('pms_pbx_interfaces')->where('id', $interface->id)->value('link_records'), true) ?: [];
            foreach ($replies as $reply) {
                if (! $this->send($stream, PbxService::conform($reply, $declared))) {
                    return false;
                }
            }
        }
        // Santral LD + LR'lerini gönderdi: bağlantıyı LA ile aç (IFC8 gibi)
        if (DB::table('pms_pbx_interfaces')->where('id', $interface->id)->value('link_status') === 'starting') {
            if (! $this->send($stream, new FiasRecord('LA', $this->stamp()))) {
                return false;
            }
            DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['link_status' => 'up']);
        }

        return true;
    }

    /** Kuyruktaki mesajları gönderir (bağlantı kurulduktan sonra; santral LA göndermese de 5 sn sonra). Yazılamadıysa false: bağlantı kapanır. */
    private function flush(object $interface, $stream): bool
    {
        $state = DB::table('pms_pbx_interfaces')->where('id', $interface->id)->first(['link_status', 'last_seen_at']);
        if ($state?->link_status !== 'up') {
            if (! $this->connectedAt || microtime(true) - $this->connectedAt < 5) {
                return true;
            }
            DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['link_status' => 'up']);   // santral LA göndermedi: 5 sn sonra açık say
        }
        if ($this->resync) {   // hat kopmuştu: odalar yeniden eşitlenir (kuyruğun sonuna DS / GI / DE)
            $this->resync = false;
            $this->pbx->resync($this->interface((int) $interface->id) ?? $interface);
            $this->line('Bağlantı kopmuştu: odalar yeniden eşitleniyor (DS / GI / DE).');
        }
        $pending = DB::table('pms_pbx_messages')->where('pbx_interface_id', $interface->id)->where('direction', 'out')->where('status', 'pending')
            ->orderBy('id')->limit(50)->get(['id', 'payload']);
        $declared = json_decode((string) DB::table('pms_pbx_interfaces')->where('id', $interface->id)->value('link_records'), true) ?: [];
        foreach ($pending as $message) {
            if (! $this->send($stream, PbxService::conform(FiasRecord::decode($message->payload), $declared))) {
                return false;   // bu mesaj ve sonrakiler kuyrukta kalır; yeni bağlantıda baştan gönderilir
            }
            DB::table('pms_pbx_messages')->where('id', $message->id)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
        }

        return true;
    }

    /** Kaydın bütün baytlarını yazar (bloklamayan soket: fwrite eksik ya da hiç yazmayabilir); WRITE_TIMEOUT içinde bitmezse false. */
    private function send($stream, FiasRecord $record): bool
    {
        $this->verbose('→ '.$record->text());
        $bytes = $record->encode();
        $deadline = microtime(true) + self::WRITE_TIMEOUT;
        while (true) {
            $written = @fwrite($stream, $bytes);
            if ($written === false || ($written === 0 && feof($stream))) {
                return false;
            }
            $bytes = (string) substr($bytes, $written);
            if ($bytes === '') {
                return true;
            }
            if (! $this->running || microtime(true) >= $deadline) {
                $this->warn('Santral okumuyor: yazma süresi doldu, bağlantı kapatılıyor.');

                return false;
            }
            $read = $except = null;
            $write = [$stream];
            if (@stream_select($read, $write, $except, 0, 200000) === false) {
                return false;
            }
        }
    }

    private function down(object $interface): void
    {
        if ($this->connectedAt !== null) {
            $this->resync = true;   // bağlantı koptu: hat yeniden açılınca eşitle
        }
        $this->connectedAt = null;
        DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['link_status' => 'down']);
    }

    /**
     * Uzun süren süreçte bağlantıyı her turda bırakır (MariaDB zaman aşımı). Açık işlem varken bırakmaz: bağlantıyı kesmek işlemi sessizce
     * geri alırdı (dinleyicide tur sonunda işlem açık kalmaz; testlerin işlemi de korunur). Bellek içi test veritabanı korunur.
     */
    private function release(): void
    {
        if (DB::getDatabaseName() !== ':memory:' && DB::transactionLevel() === 0) {
            DB::disconnect();
        }
    }

    private function interface(?int $id = null): ?object
    {
        return DB::table('pms_pbx_interfaces')->where('is_active', true)
            ->when($id ?? $this->option('interface'), fn ($q, $i) => $q->where('id', $i), fn ($q) => $q->where('kind', $this->option('kind') ?: 'pbx'))
            ->orderBy('id')->first();
    }

    /** @return array{DA: string, TI: string} */
    private function stamp(): array
    {
        return ['DA' => now()->format('ymd'), 'TI' => now()->format('His')];
    }

    private function verbose(string $line): void
    {
        if ($this->output->isVerbose()) {
            $this->line($line);
        }
    }
}
