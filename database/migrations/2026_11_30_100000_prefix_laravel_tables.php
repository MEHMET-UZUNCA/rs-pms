<?php

use App\Support\Database\ProisvViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Bütün tablolar pms_ önekli olsun: Laravel'in kendi tabloları da yeniden adlandırılır (users → pms_users, sessions → pms_sessions …).
 * Yabancı anahtarlar MySQL / MariaDB ve SQLite'ta tabloyla birlikte taşınır. PROISV view'ları users tablosuna dayandığı için önce kaldırılır,
 * sonra yeni adlarla yeniden kurulur. migrations tablosu ayrıca App\Support\Database\TablePrefix ile pms_migrations olur.
 */
return new class extends Migration
{
    public const TABLES = ['users', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    public function up(): void
    {
        (new ProisvViews)->drop();
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasTable('pms_'.$table)) {
                Schema::rename($table, 'pms_'.$table);
            }
        }
        (new ProisvViews)->create();
    }

    public function down(): void
    {
        (new ProisvViews)->drop();
        foreach (self::TABLES as $table) {
            if (Schema::hasTable('pms_'.$table) && ! Schema::hasTable($table)) {
                Schema::rename('pms_'.$table, $table);
            }
        }
    }
};
