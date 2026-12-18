<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** HATA-112: takılı kalan gece kapanışını tanımak için süreç (sunucu + PID) ve son sinyal zamanı. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_night_audit_runs', function (Blueprint $table) {
            $table->string('host', 100)->nullable()->after('current_step');
            $table->unsignedInteger('pid')->nullable()->after('host');
            $table->timestamp('heartbeat_at')->nullable()->after('pid');
        });
    }

    public function down(): void
    {
        Schema::table('pms_night_audit_runs', fn (Blueprint $table) => $table->dropColumn(['host', 'pid', 'heartbeat_at']));
    }
};
