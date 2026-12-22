<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 7 — odalar:
 *  - Oda servis işareti (Suite8 / oda otomasyonu "Make Up Room" / "Do Not Disturb"): kat durumundan (Clean / Dirty / Inspected,
 *    OOO / OOS) bağımsız, odada en çok bir işaret (MUR ile DND birbirini dışlar). Kim / ne zaman / hangi kaynak (kullanıcı, API, arayüz,
 *    sistem) odada; bütün açma / kapamalar pms_room_service_flag_logs'ta. Eski kat işareti "DND" (hk_flag) servis işaretine taşınır.
 *  - Kat hizmetinin gördüğü doluluk (Suite8 "HK Status" → Discrepant Rooms): odada iş günüyle birlikte (dolu / boş, kişi sayısı).
 *  - API istemcisine kapsam (scopes): web sitesi anahtarı oda işaretlerine, oda otomasyonu anahtarı rezervasyona erişemez.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Denetim 10: MariaDB DDL'i geri almaz; yarıda kalan göç yeniden çalıştırılınca var olan sütun / dizin / tablo atlanır
        $columns = [
            'service_flag' => fn (Blueprint $t) => $t->string('service_flag', 5)->nullable()->after('hk_flag'),                 // mur / dnd
            'service_flag_at' => fn (Blueprint $t) => $t->timestamp('service_flag_at')->nullable()->after('service_flag'),
            'service_flag_by' => fn (Blueprint $t) => $t->unsignedBigInteger('service_flag_by')->nullable()->after('service_flag_at'),
            'service_flag_source' => fn (Blueprint $t) => $t->string('service_flag_source', 20)->nullable()->after('service_flag_by'), // user / api / interface / system
            'service_flag_source_name' => fn (Blueprint $t) => $t->string('service_flag_source_name', 100)->nullable()->after('service_flag_source'),
            'hk_reported_status' => fn (Blueprint $t) => $t->string('hk_reported_status', 10)->nullable()->after('service_flag_source_name'),   // occupied / vacant
            'hk_reported_persons' => fn (Blueprint $t) => $t->unsignedTinyInteger('hk_reported_persons')->nullable()->after('hk_reported_status'),
            'hk_reported_date' => fn (Blueprint $t) => $t->date('hk_reported_date')->nullable()->after('hk_reported_persons'),       // iş günü (başka günün bildirimi sayılmaz)
            'hk_reported_at' => fn (Blueprint $t) => $t->timestamp('hk_reported_at')->nullable()->after('hk_reported_date'),
            'hk_reported_by' => fn (Blueprint $t) => $t->unsignedBigInteger('hk_reported_by')->nullable()->after('hk_reported_at'),
        ];
        $missing = array_filter($columns, fn ($column) => ! Schema::hasColumn('pms_rooms', $column), ARRAY_FILTER_USE_KEY);
        if ($missing) {
            Schema::table('pms_rooms', function (Blueprint $table) use ($missing) {
                foreach ($missing as $add) {
                    $add($table);
                }
            });
        }
        if (! Schema::hasIndex('pms_rooms', 'pms_rooms_service_flag')) {
            Schema::table('pms_rooms', fn (Blueprint $table) => $table->index(['service_flag', 'property_id'], 'pms_rooms_service_flag'));   // property_id ile başlamaz: MySQL yabancı anahtar dizinini yutmasın
        }

        if (! Schema::hasTable('pms_room_service_flag_logs')) {
            Schema::create('pms_room_service_flag_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->foreignId('room_id')->constrained('pms_rooms');
                $table->string('flag', 5);                          // mur / dnd
                $table->string('state', 3);                         // on / off
                $table->string('reason', 20)->default('manual');    // manual / replaced / clean / inspected / check_out / room_move
                $table->string('source', 20)->default('user');      // user / api / interface / system
                $table->string('source_name', 100)->nullable();     // API istemcisinin adı, arayüz adı
                $table->foreignId('user_id')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->foreignId('api_client_id')->nullable()->constrained('pms_api_clients')->nullOnDelete();
                $table->date('business_date')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['room_id', 'created_at']);
                $table->index(['property_id', 'created_at']);
            });
        }

        if (! Schema::hasIndex('pms_room_discrepancies', 'pms_room_discrepancies_day')) {
            Schema::table('pms_room_discrepancies', function (Blueprint $table) {
                $table->index(['business_date', 'property_id', 'room_id'], 'pms_room_discrepancies_day');
            });
        }

        if (! Schema::hasColumn('pms_api_clients', 'scopes')) {
            Schema::table('pms_api_clients', function (Blueprint $table) {
                $table->string('scopes', 100)->nullable()->after('name');   // virgüllü: web, rooms — boş = web (eski anahtarlar)
            });
        }

        // Eski kat işareti DND → servis işareti (iki ayrı DND olmasın)
        DB::table('pms_rooms')->where('hk_flag', 'DND')->update(['service_flag' => 'dnd', 'service_flag_at' => now(), 'service_flag_source' => 'system', 'hk_flag' => null]);
    }

    public function down(): void
    {
        DB::table('pms_rooms')->where('service_flag', 'dnd')->whereNull('hk_flag')->update(['hk_flag' => 'DND']);
        Schema::table('pms_api_clients', fn (Blueprint $table) => $table->dropColumn('scopes'));
        Schema::table('pms_room_discrepancies', fn (Blueprint $table) => $table->dropIndex('pms_room_discrepancies_day'));
        Schema::dropIfExists('pms_room_service_flag_logs');
        Schema::table('pms_rooms', function (Blueprint $table) {
            $table->dropIndex('pms_rooms_service_flag');
            $table->dropColumn(['service_flag', 'service_flag_at', 'service_flag_by', 'service_flag_source', 'service_flag_source_name',
                'hk_reported_status', 'hk_reported_persons', 'hk_reported_date', 'hk_reported_at', 'hk_reported_by']);
        });
    }
};
