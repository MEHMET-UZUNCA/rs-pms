<?php

namespace App\Domain\Migration\Center;

use Illuminate\Support\Facades\DB;

/**
 * Personelin RS PMS'te elle yaptığı rezervasyon değişiklikleri (docs/18 §3): canlı eşitleme, parti aktarımı (içeridekiler ve kimlik /
 * tarih pencereleri) ve dosya aktarımı aynı kuralı kullanır. Durum ve oda kaynağı "manual" olan durum kaydı / oda değişimi, tarih / kişi /
 * fiyat ise elle (ya da kullanıcı adına) yazılmış denetim kaydından tanınır.
 */
final class ManualChanges
{
    /** Alan grubu → denetim kaydında aranan alanlar */
    public const FIELDS = [
        'dates' => ['arrival_date', 'departure_date'],
        'pax' => ['adults', 'children', 'free_children', 'child_band_1', 'child_band_2', 'child_band_3', 'child_other'],
        'rate' => ['rate_code_id', 'is_rate_overridden', 'currency_code', 'share_rate_mode', 'share_rate_together'],   // SORU-49: paylaşım fiyatı seçimi
        'comments' => ['guest_comments'],   // personelin yazdığı misafir notu Fidelio'nunkiyle ezilmez
        'share' => ['share_group_id'],       // elle kurulan / çözülen paylaşım (ReservationService::share / unshare) ezilmez
    ];

    /** @return array{status: bool, room: bool, dates: bool, pax: bool, rate: bool, comments: bool, share: bool} */
    public static function of(int $reservationId, ?int $roomAssignedBy = null): array
    {
        $out = [
            'status' => DB::table('pms_reservation_status_logs')->where('reservation_id', $reservationId)->where('source', 'manual')->whereNotNull('from_status')->exists(),
            'room' => $roomAssignedBy !== null
                || DB::table('pms_reservation_room_moves')->where('reservation_id', $reservationId)->where('source', 'manual')->exists(),
        ] + array_fill_keys(array_keys(self::FIELDS), false);
        $logs = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $reservationId)->whereIn('action', ['updated', 'status_changed'])
            ->where(fn ($q) => $q->where('source', 'manual')->orWhere(fn ($w) => $w->whereNull('source')->whereNotNull('user_id')))
            ->pluck('new_values');
        foreach ($logs as $json) {
            $changed = array_keys((array) json_decode((string) $json, true));
            foreach (self::FIELDS as $group => $fields) {
                $out[$group] = $out[$group] || array_intersect($fields, $changed) !== [];
            }
        }

        return $out;
    }

    /**
     * Aktarımda korunacak alan grupları (FidelioImporter::KEEP anahtarları). Durum elle değiştiyse "status" da döner.
     *
     * @return list<string>
     */
    public static function keep(int $reservationId, ?int $roomAssignedBy = null): array
    {
        return array_keys(array_filter(self::of($reservationId, $roomAssignedBy)));
    }
}
