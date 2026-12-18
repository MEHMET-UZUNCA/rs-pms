<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doluluğa göre fiyat (Suite8 occupancy based rates, parti 6): kural fiyat koduna bağlanır; otel ya da oda tipi doluluğu eşiğe ulaşınca
 * sabit tutar / yüzde eklenir ya da başka fiyat koduna (fiyat seviyesi) geçilir. Eski premium_pct / min_rate yerine action + value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_occupancy_rate_rules', function (Blueprint $table) {
            $table->dropColumn(['premium_pct', 'min_rate']);
        });
        Schema::table('pms_occupancy_rate_rules', function (Blueprint $table) {
            $table->foreignId('rate_code_id')->nullable()->after('property_id')->constrained('pms_rate_codes');
            $table->string('basis', 10)->default('house')->after('room_type_id');   // house | room_type
            $table->string('action', 12)->default('percent')->after('occupancy_from_pct');   // amount | percent | rate_code
            $table->decimal('value', 14, 2)->nullable()->after('action');
            $table->foreignId('target_rate_code_id')->nullable()->after('value')->constrained('pms_rate_codes');
        });
    }

    public function down(): void
    {
        Schema::table('pms_occupancy_rate_rules', function (Blueprint $table) {
            $table->dropForeign(['rate_code_id']);
            $table->dropForeign(['target_rate_code_id']);
        });
        Schema::table('pms_occupancy_rate_rules', function (Blueprint $table) {
            $table->dropColumn(['rate_code_id', 'basis', 'action', 'value', 'target_rate_code_id']);
        });
        Schema::table('pms_occupancy_rate_rules', function (Blueprint $table) {
            $table->decimal('premium_pct', 5, 2)->default(0);
            $table->decimal('min_rate', 14, 2)->nullable();
        });
    }
};
