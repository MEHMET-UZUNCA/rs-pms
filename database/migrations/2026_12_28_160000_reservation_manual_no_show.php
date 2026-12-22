<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Elle no-show'da ücret kararı (percent / amount / free / policy / kept): dolu olan rezervasyona gece kapanışı ceza yazmaz. Kapanışın no-show'larında boştur. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pms_reservations', 'no_show_fee_method')) {
            return;   // yeniden çalıştırma
        }
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->string('no_show_fee_method', 10)->nullable()->after('no_show_at'));
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_reservations', 'no_show_fee_method')) {
            Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropColumn('no_show_fee_method'));
        }
    }
};
