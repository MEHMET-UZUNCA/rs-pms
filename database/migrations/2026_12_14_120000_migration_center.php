<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Geçiş Merkezi (docs/18-gecis-merkezi.md): eski PMS'ten canlı eşitlemenin değişiklik kaydı, geçiş gecesi kontrol listesi ve
 * işlemin kaynağı (elle / eşitleme). Kaynak boşsa eski kayıt ya da aktarım; "manual" personel, "fidelio_sync" eşitleme.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pms_reservation_status_logs' => 'user_id', 'pms_reservation_room_moves' => 'user_id', 'pms_folios' => 'closed_by'] as $table => $after) {
            $column = $table === 'pms_folios' ? 'closed_source' : 'source';
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->string($column, 20)->nullable()->after($after));
            }
        }

        if (! Schema::hasTable('pms_migration_changes')) {
            Schema::create('pms_migration_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->foreignId('reservation_id')->nullable()->constrained('pms_reservations')->nullOnDelete();
                $table->string('legacy_id', 50)->nullable();
                $table->string('field', 30);                       // status / room / arrival / departure / created / rate …
                $table->string('old_value', 200)->nullable();
                $table->string('new_value', 200)->nullable();
                $table->string('result', 20);                      // applied / kept_manual / failed
                $table->string('note', 300)->nullable();
                $table->string('source', 20)->default('fidelio_sync');
                $table->timestamp('created_at')->useCurrent();
                $table->index(['property_id', 'created_at']);
                $table->index(['property_id', 'result']);
            });
        }

        if (! Schema::hasTable('pms_migration_checklist')) {
            Schema::create('pms_migration_checklist', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->unsignedSmallInteger('sort')->default(0);
                $table->string('step_key', 40)->nullable();        // şablondan gelen adım; elle eklenende boş
                $table->string('title', 200)->nullable();          // elle eklenen ya da yeniden adlandırılan adım
                $table->timestamp('done_at')->nullable();
                $table->foreignId('done_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->string('note', 300)->nullable();
                $table->timestamps();
                $table->index(['property_id', 'sort']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_migration_checklist');
        Schema::dropIfExists('pms_migration_changes');
        foreach (['pms_reservation_status_logs' => 'source', 'pms_reservation_room_moves' => 'source', 'pms_folios' => 'closed_source'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
