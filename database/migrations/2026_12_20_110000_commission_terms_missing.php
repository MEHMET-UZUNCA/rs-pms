<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-82: yeniden hesapta komisyon koşulu kalmadıysa (kod pasif, kural silinmiş, acenta değişmiş) elle değiştirilmiş satır silinmez;
 * hesap tutarı 0 olur ve "koşul yok" diye işaretlenir. Koşul geri gelince işaret kalkar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_commissions', 'terms_missing')) {
            Schema::table('pms_commissions', function (Blueprint $table) {
                $table->boolean('terms_missing')->default(false)->after('is_manual');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_commissions', 'terms_missing')) {
            Schema::table('pms_commissions', fn (Blueprint $table) => $table->dropColumn('terms_missing'));
        }
    }
};
