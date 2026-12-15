<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Değişiklik kaydında işlemin kaynağı: "manual" (personel / RS PMS) ya da eski PMS eşitlemesi ("fidelio_sync").
 * Paralel dönem eşitlemesi alan düzeyinde "personel elle değiştirdi mi" sorusunu buradan yanıtlar (docs/18 §3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_audit_logs', function (Blueprint $table) {
            $table->string('source', 30)->nullable()->after('action');
        });
    }

    public function down(): void
    {
        Schema::table('pms_audit_logs', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
