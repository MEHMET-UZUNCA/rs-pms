<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hatalı giriş kilidi (Suite8 gibi): art arda hatalı şifre sayısı ve kilit zamanı; yönetici açar (EKSIK-43).
 * Web API istemcisine özel dakikalık okuma / yazma sınırı (boşsa 120 / 30; HATA-44).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_users', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_users', 'failed_login_count')) {
                $table->unsignedSmallInteger('failed_login_count')->default(0)->after('last_login_at');
            }
            if (! Schema::hasColumn('pms_users', 'locked_at')) {
                $table->timestamp('locked_at')->nullable()->after('failed_login_count');
            }
        });
        Schema::table('pms_api_clients', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_api_clients', 'read_per_minute')) {
                $table->unsignedSmallInteger('read_per_minute')->nullable();
                $table->unsignedSmallInteger('write_per_minute')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_users', function (Blueprint $table) {
            $table->dropColumn(['failed_login_count', 'locked_at']);
        });
        Schema::table('pms_api_clients', function (Blueprint $table) {
            $table->dropColumn(['read_per_minute', 'write_per_minute']);
        });
    }
};
