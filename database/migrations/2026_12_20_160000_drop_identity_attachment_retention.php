<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Otel kararı (SORU-19/5): ekler hiçbir zaman otomatik silinmez. "Kimlik eki saklama (gün)" ayarı Rezervasyon seçeneklerinden
 * kaldırılır (kayıtlı değer varsa silinir). pms_attachments.purged_at sütunu kalır (kullanılmıyor).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_settings')->where('key', 'reservation.options')->get(['id', 'value']) as $row) {
            $value = json_decode((string) $row->value, true);
            if (is_array($value) && array_key_exists('identity_attachment_retention_days', $value)) {
                unset($value['identity_attachment_retention_days']);
                DB::table('pms_settings')->where('id', $row->id)->update(['value' => json_encode($value)]);
            }
        }
    }

    public function down(): void
    {
        // Geri alınacak bir şey yok: ayar varsayılan 0 (kapalı) idi.
    }
};
