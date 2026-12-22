<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eski PMS'ten geçmiş konaklamalar (salt okunur): Fidelio'da çıkış yapmış (5 / 6 / 9), no-show (13) ve iptal (12) rezervasyonlar. RS PMS'e
 * rezervasyon olarak yazılmaz (pms_reservations'a girmez): doluluk, müsaitlik, istatistik, kasa, gece kapanışı, Simphony ad araması
 * bunları görmez. Profil kartında "Geçmiş konaklamalar" listesinde RS PMS'in kendi konaklamalarıyla birlikte, "Fidelio" etiketiyle durur.
 * Kaynak: ham kayıt (pms_legacy_raw_records, raw_only); Fidelio'dan yeniden okuma gerekmez (pms:legacy-stays). Profil başına satır
 * (misafir; ek misafir kaynakta varsa ayrı satır). Birleştirmede kalan profile taşınır; satır hiç silinmez.
 */
return new class extends Migration
{
    private const TABLE = 'pms_legacy_stays';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('legacy_system', 20);
                $t->string('legacy_id', 50);                       // Fidelio RESERVATION_ID
                $t->string('confirmation_number', 50)->nullable(); // RS PMS'in aktarımda vereceği onay no (Fidelio no)
                $t->string('external_reference', 50)->nullable(); // CRSRESNR
                $t->string('profile_legacy_id', 50);              // bu satırın profili (Fidelio PROFILE_ID / MULTIGUEST_PROFILE_ID)
                $t->unsignedBigInteger('profile_id')->nullable();  // RS PMS profili (birleştirmede taşınır)
                $t->string('role', 20)->default('guest');          // guest / accompanying / replaced (Fidelio'da misafiri değişmiş, gösterilmez)
                $t->date('arrival_date');
                $t->date('departure_date');
                $t->unsignedSmallInteger('nights')->default(0);
                $t->boolean('is_day_use')->default(false);
                $t->string('room_number', 20)->nullable();
                $t->string('room_type_code', 20)->nullable();
                $t->string('rate_code', 50)->nullable();
                $t->unsignedSmallInteger('adults')->default(0);
                $t->unsignedSmallInteger('children')->default(0);
                $t->unsignedSmallInteger('rooms')->default(1);     // NOOFROOMS (çok odalı konaklama tek satır)
                $t->decimal('amount', 14, 2)->default(0);           // gece tutarları toplamı × oda sayısı, rezervasyonun para biriminde
                $t->string('currency_code', 10)->nullable();        // FidelioCurrency (TRL → TRY); bilinmeyen kod olduğu gibi
                $t->string('agent_legacy_id', 50)->nullable();
                $t->string('agent_name', 150)->nullable();
                $t->string('company_legacy_id', 50)->nullable();
                $t->string('company_name', 150)->nullable();
                $t->string('status', 20);                           // checked_out / no_show / cancelled
                $t->timestamps();
            });
        }
        // Önceki sürümle kurulmuş tabloya (inceleme): oda sayısı
        MigrationSteps::addColumns(self::TABLE, ['rooms' => fn (Blueprint $t) => $t->unsignedSmallInteger('rooms')->default(1)->after('children')]);
        MigrationSteps::index(self::TABLE, 'pms_legacy_stays_key_unique',
            fn (Blueprint $t) => $t->unique(['property_id', 'legacy_system', 'legacy_id', 'profile_legacy_id'], 'pms_legacy_stays_key_unique'));
        MigrationSteps::index(self::TABLE, 'pms_legacy_stays_profile_index', fn (Blueprint $t) => $t->index(['profile_id', 'arrival_date'], 'pms_legacy_stays_profile_index'));
        MigrationSteps::index(self::TABLE, 'pms_legacy_stays_legacy_profile_index',
            fn (Blueprint $t) => $t->index(['property_id', 'legacy_system', 'profile_legacy_id'], 'pms_legacy_stays_legacy_profile_index'));
        MigrationSteps::index(self::TABLE, 'pms_legacy_stays_agent_index', fn (Blueprint $t) => $t->index(['property_id', 'agent_legacy_id'], 'pms_legacy_stays_agent_index'));
        MigrationSteps::index(self::TABLE, 'pms_legacy_stays_company_index', fn (Blueprint $t) => $t->index(['property_id', 'company_legacy_id'], 'pms_legacy_stays_company_index'));
        MigrationSteps::foreign(self::TABLE, ['property_id'], fn (Blueprint $t) => $t->foreign('property_id')->references('id')->on('pms_properties'));
        MigrationSteps::foreign(self::TABLE, ['profile_id'], fn (Blueprint $t) => $t->foreign('profile_id')->references('id')->on('pms_profiles')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
