<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Her eşitleme turunda aynı "korundu / hata / işaretlendi" satırı yeniden yazılmasın: son satırla aynıysa
 * sayaç ve son görülme zamanı güncellenir (docs/18 §3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_migration_changes', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_migration_changes', 'repeat_count')) {
                $table->unsignedInteger('repeat_count')->default(1)->after('source');
            }
            if (! Schema::hasColumn('pms_migration_changes', 'last_seen_at')) {
                $table->timestamp('last_seen_at')->nullable()->after('repeat_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_migration_changes', function (Blueprint $table) {
            $table->dropColumn(['repeat_count', 'last_seen_at']);
        });
    }
};
