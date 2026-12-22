<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Otel kurunun yuvarlanması (Fidelio EUP / USP: bankanın satış kuru 2 ondalığa). Boş = yuvarlama yok. Yeni kuralın dayanağı döviz satış:
 * Fidelio'nun günlük kuru bankanın döviz satış kurudur. Var olan kurallar değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_exchange_rate_rules', 'round_decimals')) {
            Schema::table('pms_exchange_rate_rules', fn (Blueprint $table) => $table->unsignedTinyInteger('round_decimals')->nullable()->after('ratecode_margin_pct'));
        }
        Schema::table('pms_exchange_rate_rules', fn (Blueprint $table) => $table->string('base', 12)->default('forex_sell')->change());
    }

    public function down(): void
    {
        Schema::table('pms_exchange_rate_rules', fn (Blueprint $table) => $table->string('base', 12)->default('forex_buy')->change());
        if (Schema::hasColumn('pms_exchange_rate_rules', 'round_decimals')) {
            Schema::table('pms_exchange_rate_rules', fn (Blueprint $table) => $table->dropColumn('round_decimals'));
        }
    }
};
