<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parti 6: günlük fiyat kısıtlamaları (pms_rate_restrictions, ilk şemada vardı ama kullanılmıyordu). Rezervasyon ve web müsaitliği
 * tarih aralığıyla okur (fiyat kodu / oda tipi boş satırlar dahil); benzersiz indeks fiyat koduyla başladığı için tarih indeksi eklenir.
 */
return new class extends Migration
{
    private const INDEX = 'pms_rate_restrictions_property_date_index';

    public function up(): void
    {
        if (! Schema::hasIndex('pms_rate_restrictions', self::INDEX)) {
            Schema::table('pms_rate_restrictions', fn (Blueprint $table) => $table->index(['property_id', 'date'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('pms_rate_restrictions', self::INDEX)) {
            Schema::table('pms_rate_restrictions', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
