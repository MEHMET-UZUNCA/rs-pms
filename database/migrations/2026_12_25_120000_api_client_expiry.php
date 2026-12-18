<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Güvenlik G-5: web API anahtarının bitiş zamanı (boş = süresiz; yeni anahtarlar varsayılan 365 gün). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_api_clients', fn (Blueprint $table) => $table->timestamp('expires_at')->nullable()->after('is_active'));
    }

    public function down(): void
    {
        Schema::table('pms_api_clients', fn (Blueprint $table) => $table->dropColumn('expires_at'));
    }
};
