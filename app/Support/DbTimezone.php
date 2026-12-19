<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * HATA-142: veritabanı oturumunun saat dilimi uygulamanınkiyle (otel yerel saati, config app.timezone) aynı olur. MySQL / MariaDB'de
 * TIMESTAMP sütunları oturum saat dilimine göre çevrilir ve CURRENT_TIMESTAMP varsayılanları oturum saatini yazar.
 *
 *  - Adlı bölge (ör. Europe/Nicosia): sunucuda saat dilimi tabloları yüklüyse (docs/28: mariadb-tzinfo-to-sql). Yaz / kış saati doğru.
 *  - Yedek: tablolar yoksa o anki fark (+02:00 / +03:00). Uzun süren süreçler (dinleyiciler) Heartbeat'te farkı yeniler; yaz / kış
 *    geçişinde farklı farkla yazılmış TIMESTAMP değeri bir saat kayabilir. pms:health uyarır; canlıda tablolar yüklenmelidir.
 *
 * SQLite'ta oturum saat dilimi yoktur (yalnız testler / e2e).
 */
class DbTimezone
{
    /** @var array<string, array{zone: string, named: bool}> bağlantı adı => uygulanan bölge */
    private static array $applied = [];

    public static function apply(Connection $connection): void
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $zone = (string) config('app.timezone');
        $pdo = $connection->getPdo();
        try {
            $pdo->exec('SET time_zone = '.$pdo->quote($zone));
            self::$applied[$connection->getName()] = ['zone' => $zone, 'named' => true];
        } catch (\Throwable) {
            $offset = now()->format('P');
            $pdo->exec('SET time_zone = '.$pdo->quote($offset));
            self::$applied[$connection->getName()] = ['zone' => $offset, 'named' => false];
        }
    }

    /** Uzun süren süreçlerde (dinleyiciler) yedek kipte yaz / kış saati farkını yeniler. */
    public static function refresh(): void
    {
        foreach (self::$applied as $name => $state) {
            if (! $state['named'] && $state['zone'] !== now()->format('P')) {
                try {
                    self::apply(DB::connection($name));
                } catch (\Throwable) {
                    // bağlantı geçici yoksa sonraki yenilemede
                }
            }
        }
    }

    /** @return array{zone: string, named: bool}|null varsayılan bağlantının durumu (SQLite: null) */
    public static function state(?string $connection = null): ?array
    {
        $c = DB::connection($connection);
        $c->getPdo();   // bağlantıyı (ve ayarı) başlat

        return self::$applied[$c->getName()] ?? null;
    }
}
