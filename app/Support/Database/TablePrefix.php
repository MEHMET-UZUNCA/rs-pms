<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;

/**
 * Laravel'in geçiş kayıt tablosu da pms_ önekli: config/database.php → migrations.table = pms_migrations.
 * Eski kurulumlarda tablo "migrations" adıyla durur; migrate komutları başlamadan önce bir kez yeniden adlandırılır
 * (AppServiceProvider, CommandStarting). Böylece geçişler yeniden çalıştırılmaz.
 */
class TablePrefix
{
    public static function ensureMigrationsTable(): void
    {
        $target = (string) config('database.migrations.table', 'pms_migrations');
        try {
            if ($target !== 'migrations' && Schema::hasTable('migrations') && ! Schema::hasTable($target)) {
                Schema::rename('migrations', $target);
            }
        } catch (\Throwable) {
            // Veritabanına bağlanılamıyorsa migrate komutu kendi hatasını verir
        }
    }
}
