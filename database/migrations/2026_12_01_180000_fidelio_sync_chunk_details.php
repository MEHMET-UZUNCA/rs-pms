<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fidelio aktarım dilimi ayrıntısı: rezervasyon diliminde ek misafir, sonradan getirilen profil, atlanma nedenleri (docs/06 §6.6). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_fidelio_sync_chunks', 'details')) {
            Schema::table('pms_fidelio_sync_chunks', fn (Blueprint $table) => $table->json('details')->nullable()->after('batch_id'));
        }
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_chunks', fn (Blueprint $table) => $table->dropColumn('details'));
    }
};
