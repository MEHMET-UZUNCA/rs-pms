<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Pos\Simphony\RelayStatus;
use App\Http\Controllers\Controller;
use App\Support\BackgroundServices;
use Illuminate\View\View;

/**
 * Ayarlar → Cron / Arka plan servisleri: sunucuda pms kullanıcısının crontab'ına girilecek bütün satırlar (kopyala) ve her servisin
 * çalışıp çalışmadığı (Heartbeat kaydına göre). Arayüzü kapalı servis "gerekmiyor" görünür.
 */
class ServicesController extends Controller
{
    public function index(): View
    {
        $p = app(Property::class);
        $base = base_path();
        $home = dirname($base);
        $line = fn (string $cmd, ?string $lock = null, ?string $log = null) => '* * * * * cd '.$base.' && '.($lock ? 'flock -n '.$home.'/.'.$lock.'.lock ' : '')
            .'php artisan '.$cmd.' >> '.($log ? 'storage/logs/'.$log.'.log' : '/dev/null').' 2>&1';
        $services = [];
        foreach (BackgroundServices::list($p->id) as $s) {
            $s += match ($s['key']) {
                'scheduler' => ['cron' => $line('schedule:run'), 'link' => route('setup.tasks.index')],
                // İşçi uygulamanın işleri koyduğu bağlantıyı dinler (QUEUE_CONNECTION); farklıysa işler hiç alınmaz
                'queue' => ['cron' => $line('queue:work '.BackgroundServices::queueConnection().' --sleep=3 --tries=3 --max-time=3600', 'queue', 'queue'), 'link' => null],
                // IFC8 log klasörü: zamanlayıcı okur, ayrı crontab satırı gerekmez
                'simphony' => ['cron' => in_array($s['source'], ['ifc8_log', 'relay'], true) ? null : $line('pms:simphony-listen', 'simphony', 'simphony'), 'link' => route('setup.simphony')],
                // Aktarıcı Laravel'siz ayrı süreçtir, ikinci kopya kendiliğinden çıkar (kilit ve bakım modu istemez)
                'simphony-relay' => ['cron' => RelayStatus::cron(), 'link' => route('setup.simphony')],
                'interface-pbx' => ['cron' => $line('pms:interface-listen --kind=pbx', 'pbx', 'pbx'), 'link' => route('setup.pbx')],
                'interface-tv' => ['cron' => $line('pms:interface-listen --kind=tv', 'tv', 'tv'), 'link' => route('setup.pbx')],
            };
            if ($s['key'] === 'simphony') {
                $s['name'] = $s['source'] ? __('pms.simphony.sources.'.$s['source']) : null;
            }
            [$s['state'], $s['last']] = BackgroundServices::state($s);
            $services[] = $s;
        }

        return view('setup.services', ['services' => $services, 'crontab' => implode("\n", array_filter(array_column($services, 'cron'))),
            'queueMismatch' => BackgroundServices::queueMismatch()]);
    }
}
