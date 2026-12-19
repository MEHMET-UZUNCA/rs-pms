<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Arka plan servislerinin "çalışıyorum" kaydı (Ayarlar → Arka plan servisleri). Zamanlayıcı her dakika, kuyruk işçisi 5 dakikada bir
 * gelen işle, dinleyiciler (Simphony, santral, TV) döngülerinde en çok 30 sn'de bir yazar. pms_settings'te tesis bağımsız "heartbeat.{ad}".
 */
class Heartbeat
{
    /** @var array<string, float> süreç içi son yazma (aynı süreç 30 sn'de bir yazar) */
    private static array $last = [];

    public static function beat(string $name, int $everySeconds = 30): void
    {
        $now = microtime(true);
        if (isset(self::$last[$name]) && $now - self::$last[$name] < $everySeconds) {
            return;
        }
        self::$last[$name] = $now;
        DbTimezone::refresh();   // HATA-142: uzun süren dinleyicide yaz / kış saati farkı (yedek kip)
        try {
            DB::table('pms_settings')->updateOrInsert(['property_id' => null, 'key' => 'heartbeat.'.$name],
                ['value' => json_encode(now()->toIso8601String()), 'updated_at' => now(), 'created_at' => now()]);
        } catch (\Throwable) {
            // veritabanı geçici yoksa servis durmasın
        }
    }

    public static function last(string $name): ?Carbon
    {
        $value = DB::table('pms_settings')->whereNull('property_id')->where('key', 'heartbeat.'.$name)->value('value');
        $value = is_string($value) ? json_decode($value, true) : null;

        return is_string($value) ? Carbon::parse($value) : null;
    }
}
