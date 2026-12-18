<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paket harcama hakkı (Suite8 allowance): gece kapanışında hak elemanı yazılınca rezervasyona bir hak satırı açılır; Simphony'den
 * eşleşen outlet / departman koduna gelen harcama haktan düşülür, aşan kısım normal yazılır. Kullanılmayan kısım bir sonraki gece
 * kapanışında (ya da çıkışta) elemanın ayarına göre otelde kalır (forfeit) ya da misafire alacak yazılır (credit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_package_elements', function (Blueprint $table) {
            $table->string('allowance_unused', 10)->default('forfeit');   // forfeit (Varsayılan (Suite8)) / credit
        });

        Schema::create('pms_reservation_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->foreignId('reservation_id')->constrained('pms_reservations')->cascadeOnDelete();
            $table->foreignId('folio_id')->constrained('pms_folios');
            $table->unsignedBigInteger('package_id')->nullable();
            $table->unsignedBigInteger('package_element_id')->nullable();
            $table->foreignId('transaction_code_id')->constrained('pms_transaction_codes');   // elemanın kodu (outlet yoksa eşleşme)
            $table->unsignedBigInteger('outlet_id')->nullable();                                 // hakkın kullanılabileceği outlet
            $table->foreignId('posting_id')->nullable()->constrained('pms_postings');           // hakkı veren gece kaydı
            $table->date('stay_date');
            $table->decimal('amount', 14, 2);
            $table->decimal('used', 14, 2)->default(0);
            $table->string('unused_action', 10)->default('forfeit');
            $table->string('status', 10)->default('open');                                       // open / settled
            $table->decimal('settled_amount', 14, 2)->nullable();                               // kullanılmayan (forfeit ya da alacak)
            $table->foreignId('settled_posting_id')->nullable()->constrained('pms_postings');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique('posting_id');
            $table->index(['reservation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_reservation_allowances');
        Schema::table('pms_package_elements', function (Blueprint $table) {
            $table->dropColumn('allowance_unused');
        });
    }
};
