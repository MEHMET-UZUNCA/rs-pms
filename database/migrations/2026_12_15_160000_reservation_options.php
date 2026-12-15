<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rezervasyon seçenekleri (Suite8 Reservation → Options; docs/03 §rezervasyon seçenekleri): özel istekler (specials) rezervasyon bağı;
 * uyarı, not, ikram, transfer, ödeme provizyonu ve güvence depozitosu tablolarına eksik alanlar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_reservation_special_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('pms_reservations')->cascadeOnDelete();
            $table->foreignId('special_request_id')->constrained('pms_special_requests');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['reservation_id', 'special_request_id'], 'pms_res_special_unique');
        });
        Schema::table('pms_alerts', function (Blueprint $table) {
            $table->foreignId('property_id')->nullable()->after('id')->constrained('pms_properties');
        });
        Schema::table('pms_reservation_amenities', function (Blueprint $table) {
            $table->string('note', 500)->nullable()->after('status');
            $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
        });
        Schema::table('pms_reservation_transports', function (Blueprint $table) {
            $table->string('note', 500)->nullable()->after('status');
            $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
        });
        Schema::table('pms_billing_authorizations', function (Blueprint $table) {
            $table->string('note', 500)->nullable()->after('status');
            $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamp('released_at')->nullable()->after('expires_at');
        });
        Schema::table('pms_security_deposits', function (Blueprint $table) {
            $table->string('card_reference', 60)->nullable()->after('refund_reference');   // ön provizyon onay no / kart son 4
        });
        Schema::table('pms_amenities', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('department');
        });
        Schema::table('pms_transport_types', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('price');
        });
        Schema::table('pms_note_categories', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('area');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_reservation_special_requests');
        Schema::table('pms_alerts', fn (Blueprint $t) => $t->dropConstrainedForeignId('property_id'));
        foreach (['pms_reservation_amenities', 'pms_reservation_transports', 'pms_billing_authorizations'] as $name) {
            Schema::table($name, function (Blueprint $t) use ($name) {
                $t->dropConstrainedForeignId('created_by');
                $t->dropColumn($name === 'pms_billing_authorizations' ? ['note', 'released_at'] : ['note']);
            });
        }
        Schema::table('pms_security_deposits', fn (Blueprint $t) => $t->dropColumn('card_reference'));
        foreach (['pms_amenities', 'pms_transport_types', 'pms_note_categories'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->dropColumn('is_active'));
        }
    }
};
