<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SORU-21: "Kredi limiti yok" işareti (Suite8): rezervasyon ya da hesap (FA) varsayılan limitten muaf. Boş limit = varsayılan limit. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pms_reservations', 'pms_folios'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('credit_limit_unlimited')->default(false)->after('credit_limit');
            });
        }
    }

    public function down(): void
    {
        foreach (['pms_reservations', 'pms_folios'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('credit_limit_unlimited');
            });
        }
    }
};
