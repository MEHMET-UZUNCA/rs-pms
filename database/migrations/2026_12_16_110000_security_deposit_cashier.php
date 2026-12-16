<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-11b (kasa kontrolü):
 *  - Güvence depozitosu alma / iade kasa vardiyasından geçer (security_deposit_in / out, döviz bazında); kesinti folyoya seçilen kodla.
 *    Her hareket ayrı satır ve makbuz (SD000001).
 *  - Ücretli ikramın her hizmet günü için folyo kaydı bir kez (gece kapanışı ya da "teslim edildi"); transferin kaydı posting_id'de.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_security_deposit_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->foreignId('security_deposit_id')->constrained('pms_security_deposits')->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained('pms_reservations');
            $table->date('business_date');
            $table->string('kind', 30);                                   // security_deposit_in / security_deposit_out / withhold
            $table->foreignId('cashier_shift_id')->nullable()->constrained('pms_cashier_shifts');
            $table->foreignId('transaction_code_id')->nullable()->constrained('pms_transaction_codes');   // kasa: ödeme kodu · kesinti: harcama kodu
            $table->unsignedBigInteger('posting_id')->nullable()->index();                                 // kesintinin folyo kaydı
            $table->char('currency_code', 3);
            $table->decimal('amount', 14, 2);
            $table->decimal('base_amount', 14, 2);
            $table->string('reference', 500)->nullable();
            $table->string('document_no', 20)->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['cashier_shift_id']);
        });
        Schema::create('pms_reservation_amenity_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_amenity_id')->constrained('pms_reservation_amenities')->cascadeOnDelete();
            $table->date('service_date');
            $table->unsignedBigInteger('posting_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['reservation_amenity_id', 'service_date'], 'pms_res_amenity_post_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_reservation_amenity_postings');
        Schema::dropIfExists('pms_security_deposit_movements');
    }
};
