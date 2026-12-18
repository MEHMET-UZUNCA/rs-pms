<?php

namespace App\Support;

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
            ['key' => 'interface-pbx', 'needed' => (bool) $pbx?->is_active, 'limit' => 2, 'name' => $pbx?->name, 'source' => null],
            ['key' => 'interface-tv', 'needed' => (bool) $tv?->is_active, 'limit' => 2, 'name' => $tv?->name, 'source' => null],
        ];
    }

    /** @param array{key: string, needed: bool, limit: int} $service @return array{0: 'running'|'stopped'|'not_needed', 1: ?\Illuminate\Support\Carbon} */
    public static function state(array $service): array
    {
        $last = Heartbeat::last($service['key']);

        return [$last && $last->gt(now()->subMinutes($service['limit'])) ? 'running' : ($service['needed'] ? 'stopped' : 'not_needed'), $last];
    }
}
