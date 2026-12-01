<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Heartbeat;
use Illuminate\Support\Facades\DB;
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
        $interface = fn (string $kind) => DB::table('pms_pbx_interfaces')->where('property_id', $p->id)->where('kind', $kind)->first(['name', 'is_active']);
        $pbx = $interface('pbx');
        $tv = $interface('tv');
        $simphony = DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->orderBy('id')->first(['source']);
        $simphonyLog = $simphony?->source === 'ifc8_log';   // IFC8 log klasörü: zamanlayıcı okur, ayrı crontab satırı gerekmez

        $services = [
            ['key' => 'scheduler', 'cron' => $line('schedule:run'), 'needed' => true, 'limit' => 3, 'link' => route('setup.tasks.index')],
            ['key' => 'queue', 'cron' => $line('queue:work database --sleep=3 --tries=3 --max-time=3600', 'queue', 'queue'), 'needed' => true, 'limit' => 12, 'link' => null],
            ['key' => 'simphony', 'cron' => $simphonyLog ? null : $line('pms:simphony-listen', 'simphony', 'simphony'), 'needed' => (bool) $simphony, 'limit' => 2,
                'link' => route('setup.simphony'), 'name' => $simphony ? __('pms.simphony.sources.'.$simphony->source) : null],
            ['key' => 'interface-pbx', 'cron' => $line('pms:interface-listen --kind=pbx', 'pbx', 'pbx'), 'needed' => (bool) $pbx?->is_active, 'limit' => 2, 'link' => route('setup.pbx'), 'name' => $pbx?->name],
            ['key' => 'interface-tv', 'cron' => $line('pms:interface-listen --kind=tv', 'tv', 'tv'), 'needed' => (bool) $tv?->is_active, 'limit' => 2, 'link' => route('setup.pbx'), 'name' => $tv?->name],
        ];
        foreach ($services as &$s) {
            $s['last'] = Heartbeat::last($s['key']);
            $s['state'] = $s['last'] && $s['last']->gt(now()->subMinutes($s['limit'])) ? 'running' : ($s['needed'] ? 'stopped' : 'not_needed');
        }

        return view('setup.services', ['services' => $services, 'crontab' => implode("\n", array_filter(array_column($services, 'cron')))]);
    }
}
