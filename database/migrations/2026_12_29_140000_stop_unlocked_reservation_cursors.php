<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rezervasyon / folyo aktarımının "Hazırlanıyor" kilidi kalkıyor: kilitten önce ya da kilitliyken etkin kalmış imleç güncellemeyle
 * kendiliğinden başlamasın diye durdurulur; personel panelden başlatır. Hatayla
 * duraklamış imleç (paused) zaten çalışmaz, "Tekrar dene" kalır. Konum, sayaç ve profil imleci değişmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pms_fidelio_sync_cursors')->whereIn('entity', ['reservations', 'postings'])->whereIn('status', ['active', 'running'])
            ->update(['status' => 'stopped', 'running_since' => null, 'updated_at' => now()]);
    }

    /** Önceki durum bilinmez; imleç panelden başlatılır. */
    public function down(): void {}
};
