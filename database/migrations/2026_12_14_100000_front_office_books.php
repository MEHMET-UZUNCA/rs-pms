<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Logbook, Turnaway ve Bagaj ekranları için eksik alanlar (misafir adı, not). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_turnaways', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_turnaways', 'guest_name')) {
                $table->string('guest_name', 150)->nullable()->after('profile_id');
                $table->string('note', 500)->nullable()->after('source_code_id');
            }
        });
        Schema::table('pms_luggage', function (Blueprint $table) {
            if (! Schema::hasColumn('pms_luggage', 'guest_name')) {
                $table->string('guest_name', 150)->nullable()->after('profile_id');
                $table->string('note', 500)->nullable()->after('location');
                $table->string('release_note', 200)->nullable()->after('released_by');
                $table->index(['property_id', 'released_at']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('pms_turnaways', fn (Blueprint $table) => $table->dropColumn(['guest_name', 'note']));
        Schema::table('pms_luggage', function (Blueprint $table) {
            // MariaDB yabancı anahtar için bu dizini kullanıyor olabilir: önce yalnız property_id dizini
            $table->index('property_id', 'pms_luggage_property_fk_index');
            $table->dropIndex(['property_id', 'released_at']);
            $table->dropColumn(['guest_name', 'note', 'release_note']);
        });
    }
};
