<?php

use App\Support\PlainData;
use Illuminate\Database\Migrations\Migration;

/**
 * Otel kararı (docs/27 §27.8): misafir ve profil verisi şifresiz. Kimlik / pasaport numarası (pms_profile_identities.document_number) ve
 * tarama MRZ'si (pms_scan_inbox.mrz) yerinde çözülür; arama özeti (document_number_hash) kalır. Çözülemeyen satır olduğu gibi kalır,
 * sayılır, pms_settings "plain_data_report"a yazılır; boşaltılmaz. Yarıda kesilirse yeniden çalıştırmak güvenli. Geri alma yeniden şifreler.
 */
return new class extends Migration
{
    public function up(): void
    {
        PlainData::convert(true);
    }

    public function down(): void
    {
        PlainData::convert(false);
    }
};
