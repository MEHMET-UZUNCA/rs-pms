<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Logo düşük (a): defter satırının mutabakat anahtarı (guest / deposit / ar) ayrı sütunda; Logo'ya giden fiş açıklaması iç anahtar
 * ("[deposit] …") taşımaz. Satırlar değiştirilemez (FinancialRecordGuard): eski satırlar doldurulmaz, mutabakat onlarda açıklamadaki
 * eski öneki okur.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_logo_export_lines', 'source_key')) {
            Schema::table('pms_logo_export_lines', fn (Blueprint $t) => $t->string('source_key', 30)->nullable()->after('source_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_logo_export_lines', 'source_key')) {
            Schema::table('pms_logo_export_lines', fn (Blueprint $t) => $t->dropColumn('source_key'));
        }
    }
};
