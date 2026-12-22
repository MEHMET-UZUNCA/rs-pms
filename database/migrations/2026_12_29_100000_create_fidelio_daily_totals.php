<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio günlük toplamları (docs/06 §6.9): V8LIVE özet view'larının satırları, ham haliyle. Yalnız karşılaştırma ve kaynak arşivi içindir;
 * RS PMS istatistikleri (pms_daily_statistics) bu tabloyu okumaz. Oda tipine Fidelio'dan gelen bilgi sütunları davranışı değiştirmez.
 */
return new class extends Migration
{
    private const TYPE_COLUMNS = ['min_persons', 'not_sold_alone', 'is_suite'];

    public function up(): void
    {
        if (! Schema::hasTable('pms_fidelio_daily_totals')) {
            Schema::create('pms_fidelio_daily_totals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties')->cascadeOnDelete();
                $table->string('source_view', 40);
                $table->date('business_date');                       // F: WDAT_DATE / YDET_DATE
                $table->string('item_legacy_id', 20)->default('');   // F: YRMS_YCAT_ID / ZCUR_ID; otel toplamında boş
                $table->string('item_code', 10)->nullable();         // F: YCAT_SHORTDESC / ZCUR_SHORTDESC
                foreach (['rooms', 'beds', 'ooo_rooms', 'oos_rooms', 'sold_definite', 'sold_tentative', 'block_definite', 'block_tentative', 'arrivals', 'departures', 'adults', 'children'] as $c) {
                    $table->integer($c)->nullable();
                }
                $table->decimal('pension_gross', 16, 2)->nullable();
                $table->decimal('pension_net', 16, 2)->nullable();
                $table->longText('data');                            // JSON: view'ın bütün kolonları, Fidelio'daki haliyle
                $table->timestamp('read_at')->nullable();
                $table->unique(['property_id', 'source_view', 'business_date', 'item_legacy_id'], 'pms_fidelio_daily_totals_unique');
                $table->index(['property_id', 'business_date'], 'pms_fidelio_daily_totals_date');
            });
        }
        foreach (self::TYPE_COLUMNS as $c) {
            if (! Schema::hasColumn('pms_room_types', $c)) {
                Schema::table('pms_room_types', function (Blueprint $table) use ($c) {
                    // null: Fidelio'dan okunmadı. F: YCAT_MINNOOFPERSONS / YCAT_DONTSELLALONE / YCAT_SUITE
                    $c === 'min_persons' ? $table->unsignedSmallInteger($c)->nullable() : $table->boolean($c)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TYPE_COLUMNS as $c) {
            if (Schema::hasColumn('pms_room_types', $c)) {
                Schema::table('pms_room_types', fn (Blueprint $table) => $table->dropColumn($c));
            }
        }
        Schema::dropIfExists('pms_fidelio_daily_totals');
    }
};
