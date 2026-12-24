<?php

namespace App\Support;

use App\Domain\Pos\Simphony\RelayStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Arka plan servisleri ve "çalışıyor" sayılma sınırları (Heartbeat): Ayarlar → Arka plan servisleri ekranı ve `pms:health` aynı listeyi kullanır.
 * Arayüzü kapalı servis "gerekmiyor" (needed = false). limit: son "çalışıyorum" kaydından bu kadar dakika geçtiyse durmuş sayılır.
 */
class BackgroundServices
{
    /** @return list<array{key: string, needed: bool, limit: int, name: ?string, source: ?string}> */
    public static function list(int $propertyId): array
    {
        $interface = fn (string $kind) => DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('kind', $kind)->first(['name', 'is_active']);
        $pbx = $interface('pbx');
        $tv = $interface('tv');
        $simphony = DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->orderBy('id')->first(['source']);

        return [
            ['key' => 'scheduler', 'needed' => true, 'limit' => 3, 'name' => null, 'source' => null],
            ['key' => 'queue', 'needed' => true, 'limit' => 12, 'name' => null, 'source' => null],
            ['key' => 'simphony', 'needed' => (bool) $simphony, 'limit' => 2, 'name' => null, 'source' => $simphony?->source],
            ['key' => 'simphony-relay', 'needed' => $simphony?->source === 'relay', 'limit' => 2, 'name' => null, 'source' => null],
            ['key' => 'interface-pbx', 'needed' => (bool) $pbx?->is_active, 'limit' => 2, 'name' => $pbx?->name, 'source' => null],
            ['key' => 'interface-tv', 'needed' => (bool) $tv?->is_active, 'limit' => 2, 'name' => $tv?->name, 'source' => null],
        ];
    }

    /** İşçinin kendi bağlantısıyla "çalışıyorum" kaydı (heartbeat.queue-worker.{bağlantı}; AppServiceProvider, Looping olayı) */
    public const WORKER = 'queue-worker.';

    /** Bağlantılar: işçinin dinleyebileceği (config/queue.php) */
    public const CONNECTIONS = ['database', 'redis', 'sync', 'beanstalkd', 'sqs'];

    /**
     * Kuyruk uyuşmazlığı: uygulama işleri QUEUE_CONNECTION'a (expected) koyuyor, son 12 dk'da çalışan işçi(ler) başka bağlantıyı dinliyor
     * ve beklenen bağlantıyı dinleyen yok (canlıda: .env redis, crontab `queue:work database`). İşler hiç alınmaz; kuyruk sinyali gelmez.
     *
     * @return array{expected: string, listening: list<string>}|null
     */
    public static function queueMismatch(): ?array
    {
        $expected = (string) config('queue.default');
        if ($expected === 'sync') {
            return null;
        }
        $alive = fn (string $c) => ($t = Heartbeat::last(self::WORKER.$c)) !== null && $t->gt(now()->subMinutes(12));
        $listening = array_values(array_filter(self::CONNECTIONS, $alive));
        if ($listening === [] || in_array($expected, $listening, true)) {
            return null;
        }

        return ['expected' => $expected, 'listening' => $listening];
    }

    /** Kuyruk işçisinin crontab satırındaki bağlantı: uygulamanın işleri koyduğu bağlantı (QUEUE_CONNECTION) */
    public static function queueConnection(): string
    {
        $c = (string) config('queue.default');

        return $c === 'sync' ? 'database' : $c;
    }

    /** @param array{key: string, needed: bool, limit: int} $service @return array{0: 'running'|'stopped'|'not_needed', 1: ?Carbon} */
    public static function state(array $service): array
    {
        if ($service['key'] === 'simphony-relay') {   // veritabanına bağlanmaz: sinyali kendi durum dosyasıdır
            $relay = RelayStatus::read();

            return [$service['needed'] && $relay['running'] ? 'running' : ($service['needed'] ? 'stopped' : 'not_needed'),
                isset($relay['written_at']) ? Carbon::createFromTimestamp($relay['written_at'], config('app.timezone')) : null];
        }
        $last = Heartbeat::last($service['key']);

        return [$last && $last->gt(now()->subMinutes($service['limit'])) ? 'running' : ($service['needed'] ? 'stopped' : 'not_needed'), $last];
    }
}
