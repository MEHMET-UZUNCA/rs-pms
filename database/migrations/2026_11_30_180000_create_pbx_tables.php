<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FIAS arayüzleri: santral (LG-Ericsson iPECS eMG800; Fidelio Interface Rights → LG ERICSSON) ve TV (Playroom IPTV).
 * Check-in'de misafir adı, dili ve yetkisi (santralde hat yetkisi COS, TV'de TV yetkisi), check-out'ta yetki kısılır, oda değişimi,
 * mesaj lambası, rahatsız etmeyin, uyandırma; santralden görüşme ücretleri, TV'den ücretli içerik.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_pbx_interfaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('name', 100);
            $table->string('kind', 10)->default('pbx');               // pbx (santral) / tv (Playroom IPTV)
            $table->string('protocol', 20)->default('fias');
            $table->string('mode', 10)->default('server');          // server: santral bağlanır / client: PMS santrale bağlanır
            $table->string('host', 100)->default('0.0.0.0');         // server: dinlenen adres; client: santralin IP'si
            $table->unsignedInteger('port')->default(5020);
            $table->json('allowed_ips')->nullable();
            $table->foreignId('transaction_code_id')->nullable()->constrained('pms_transaction_codes');   // ücretler (santral: 400 Telephone)
            $table->foreignId('minibar_transaction_code_id')->nullable()->constrained('pms_transaction_codes');   // telefondan minibar (356 Other Minibar)
            $table->boolean('room_status_from_phone')->default(true);  // telefondan tuşlanan kodla oda durumu (FIAS RE RS)
            $table->string('checkin_right', 10)->nullable();         // check-in'de verilen yetki (pms_pbx_rights kodu; santral COS, TV yetkisi)
            $table->string('checkout_right', 10)->nullable();        // check-out'ta verilen yetki
            $table->boolean('send_names')->default(true);
            $table->boolean('is_active')->default(false);
            $table->string('link_status', 10)->default('down');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pms_pbx_rights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('kind', 5)->default('cos');               // cos / ml / dnd (santral; Fidelio sekmeleri) / tv (TV yetkisi)
            $table->string('code', 10);
            $table->string('name', 100);
            $table->string('ifc_value', 10);                         // FIAS değeri (CS / ML / DN)
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['property_id', 'kind', 'code']);
        });

        Schema::create('pms_pbx_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pbx_interface_id')->constrained('pms_pbx_interfaces')->cascadeOnDelete();
            $table->string('direction', 3)->default('out');          // out / in
            $table->string('record_type', 2);
            $table->string('payload', 1000);
            $table->string('room_number', 10)->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('pms_reservations')->nullOnDelete();
            $table->string('status', 10)->default('pending');        // pending / sent / received
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['pbx_interface_id', 'status', 'id']);
        });

        Schema::create('pms_pbx_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->foreignId('pbx_interface_id')->constrained('pms_pbx_interfaces')->cascadeOnDelete();
            $table->string('room_number', 10);
            $table->foreignId('reservation_id')->nullable()->constrained('pms_reservations')->nullOnDelete();
            $table->foreignId('posting_id')->nullable()->constrained('pms_postings')->nullOnDelete();
            $table->string('sequence', 20)->nullable();              // P# — santralin kayıt numarası
            $table->string('dialed', 40)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('status', 10);                            // posted / rejected
            $table->string('reject_reason', 30)->nullable();
            $table->timestamp('call_at')->nullable();
            $table->string('raw', 1000);
            $table->timestamps();
            $table->unique(['pbx_interface_id', 'sequence', 'call_at']);
        });

        Schema::table('pms_reservations', function (Blueprint $table) {
            $table->string('pbx_cos', 10)->nullable();                // rezervasyona özel telefon yetkisi (boşsa arayüzün check-in yetkisi)
        });
    }

    public function down(): void
    {
        Schema::table('pms_reservations', fn (Blueprint $table) => $table->dropColumn('pbx_cos'));
        foreach (['pms_pbx_calls', 'pms_pbx_messages', 'pms_pbx_rights', 'pms_pbx_interfaces'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
