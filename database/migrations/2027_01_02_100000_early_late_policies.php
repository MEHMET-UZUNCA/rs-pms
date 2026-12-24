<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suite8 Early Arrival / Late Departure politikaları (EarlyLateFeeService): politika, kuralları ve yazılan ücretlerin geçmişi (Fee history).
 * Fiyat kodu ve rezervasyona bağ sütunu dizinsiz ve boş geçilebilir (aktarım beklemez). Otelin ayarı Do nothing: göç hiçbir politika ya da
 * ayar yazmaz. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pms_early_late_policies')) {
            Schema::create('pms_early_late_policies', function (Blueprint $t) {
                $t->id();
                $t->foreignId('property_id')->constrained('pms_properties');
                $t->string('code', 10);
                $t->string('name', 100);
                $t->text('description')->nullable();
                $t->boolean('is_default')->default(false);        // Suite8 Default: bireysel rezervasyonlar
                $t->boolean('is_group_default')->default(false);  // Suite8 Group Default: grup rezervasyonları
                $t->timestamps();
                $t->softDeletes();
                $t->unique(['property_id', 'code']);
            });
        }
        if (! Schema::hasTable('pms_early_late_policy_rules')) {
            Schema::create('pms_early_late_policy_rules', function (Blueprint $t) {
                $t->id();
                $t->foreignId('policy_id')->constrained('pms_early_late_policies')->cascadeOnDelete();
                $t->string('rule_type', 20);                      // early_arrival / late_departure
                $t->string('fee_basis', 20);                      // hours (Suite8 "h") / default_hourly ("dh") / flat (boş)
                $t->unsignedSmallInteger('hours')->nullable();    // yalnız fee_basis = hours
                $t->string('amount_type', 10);                    // amount / percent / nights
                $t->decimal('amount_value', 14, 2);
                $t->unsignedSmallInteger('max_nights')->nullable();   // Suite8 Max days: yüzde en çok ilk N geceden
            });
        }
        if (! Schema::hasTable('pms_early_late_fees')) {
            Schema::create('pms_early_late_fees', function (Blueprint $t) {
                $t->id();
                $t->foreignId('property_id')->constrained('pms_properties');
                $t->foreignId('reservation_id')->constrained('pms_reservations');
                $t->string('type', 20);                           // early_arrival (EA) / late_departure (LD)
                $t->foreignId('posting_id')->constrained('pms_postings');
                $t->unsignedSmallInteger('hours');                // For Hours
                $t->decimal('amount', 14, 2);                     // Post Amount
                $t->unsignedSmallInteger('computed_hours');
                $t->decimal('computed_amount', 14, 2);
                $t->unsignedBigInteger('policy_id')->nullable();
                $t->string('reason', 200)->nullable();
                $t->unsignedBigInteger('posted_by')->nullable();
                $t->timestamp('created_at')->nullable();          // Post Time
            });
        }
        foreach (['pms_rate_codes', 'pms_reservations'] as $table) {
            MigrationSteps::addColumns($table, ['early_late_policy_id' => fn (Blueprint $t) => $t->unsignedBigInteger('early_late_policy_id')->nullable()]);
        }
    }

    public function down(): void
    {
        foreach (['pms_reservations', 'pms_rate_codes'] as $table) {
            MigrationSteps::dropColumns($table, ['early_late_policy_id']);
        }
        Schema::dropIfExists('pms_early_late_fees');
        Schema::dropIfExists('pms_early_late_policy_rules');
        Schema::dropIfExists('pms_early_late_policies');
    }
};
