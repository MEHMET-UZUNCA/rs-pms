<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * IFC8 loglarına göre (FIAS_IPN, 19.11–01.12.2026): santral bağlantıda kayıt tanımlarını (LR) bildirir, yalnız o alanlar gönderilir;
 * mesaj lambası ve rahatsız etmeyin Y / N gider (1 / 0 değil).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_pbx_interfaces', 'link_records')) {   // yarıda kalan çalıştırmada sütun eklenmiş olabilir (MySQL DDL geri alınmaz)
            Schema::table('pms_pbx_interfaces', function (Blueprint $table) {
                $table->json('link_records')->nullable()->after('link_status');   // LR: kayıt tipi => alan kodları (ör. GI => [RN, G#, GS, GN, GL, SF])
            });
        }
        // Metin olarak karşılaştır: PHP '1' / '0' dizi anahtarlarını sayıya çevirir, MySQL sıkı kipte 'Y' ile sayı karşılaştırmasında hata verir
        foreach ([['1', 'Y'], ['0', 'N']] as [$old, $new]) {
            DB::table('pms_pbx_rights')->whereIn('kind', ['ml', 'dnd'])->whereRaw('CAST(ifc_value AS CHAR) = ?', [$old])->update(['ifc_value' => $new]);
        }
    }

    public function down(): void
    {
        Schema::table('pms_pbx_interfaces', fn (Blueprint $table) => $table->dropColumn('link_records'));
    }
};
