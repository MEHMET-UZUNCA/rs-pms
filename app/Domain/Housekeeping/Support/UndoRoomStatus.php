<?php

namespace App\Domain\Housekeeping\Support;

use App\Domain\Housekeeping\Services\InspectionService;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 Undo Check In → "Select room status": girişi geri alınan rezervasyonun odasının alacağı kat durumu. Hazır seçim girişten önceki
 * durumdur (girişin oda durumu günlüğü satırı, source check_in); girişten sonra durum değiştirildiyse odanın bugünkü durumu.
 */
class UndoRoomStatus
{
    public const SOURCE_CHECK_IN = 'check_in';

    public const SOURCE_UNDO = 'undo_check_in';

    /** Giriş kat durumunu değiştirdiyse günlüğe yazar. $at: rezervasyonun giriş saati ve odanın durum saatiyle aynı an (geri almada eşlenir). */
    public static function logCheckIn(int $propertyId, int $roomId, ?string $from, string $to, ?int $userId, \DateTimeInterface $at): void
    {
        if ($from !== $to) {
            DB::table('pms_room_status_logs')->insert(['property_id' => $propertyId, 'room_id' => $roomId, 'field' => 'hk_status', 'from_value' => $from,
                'to_value' => $to, 'source' => self::SOURCE_CHECK_IN, 'user_id' => $userId, 'created_at' => $at]);
        }
    }

    /**
     * Pencerede seçilebilecek durumlar (kat durumu => housekeeping kodu) ve hazır seçim. Oda yoksa ya da odada içeride başka misafir varsa
     * null: sorulmaz, durum değişmez.
     *
     * @return array{room: string, current: string, default: string, options: array<string, string>}|null
     */
    public static function choices(Reservation $r): ?array
    {
        $room = $r->room_id ? DB::table('pms_rooms')->where('id', $r->room_id)->first() : null;
        if (! $room || Reservation::query()->where('room_id', $room->id)->where('status', 'in_house')->where('id', '<>', $r->id)->exists()) {
            return null;
        }
        $default = self::before($r, $room) ?? $room->hk_status;
        $codes = DB::table('pms_hk_status_codes')->where('property_id', $r->property_id)->where('kind', '<>', 'flag')->where('is_active', true)->orderBy('id')->pluck('code', 'maps_to')->all();
        $options = [];
        foreach (['clean', 'inspected', 'dirty', 'pickup'] as $status) {
            // Kontrol listesi zorunluysa Inspected yalnız geçen kontrolle verilir; oda girişten önce zaten Inspected ise geri dönülebilir
            if (isset($codes[$status]) && ($status !== 'inspected' || in_array($status, [$default, $room->hk_status], true) || ! InspectionService::missing((int) $r->property_id, [$room]))) {
                $options[$status] = $codes[$status];
            }
        }

        return ['room' => (string) $room->number, 'current' => $room->hk_status, 'default' => isset($options[$default]) ? $default : $room->hk_status, 'options' => $options];
    }

    /**
     * Girişten önceki durum; giriş durumu değiştirmediyse ya da sonradan başka bir işlem değiştirdiyse null. Günlük tutmayan işlemler de (çıkış,
     * oda değişimi, gece kapanışı) odanın durum saatini değiştirir: günlük satırı ile oda aynı anı göstermeli.
     */
    private static function before(Reservation $r, object $room): ?string
    {
        $log = DB::table('pms_room_status_logs')->where('room_id', $room->id)->where('field', 'hk_status')->orderByDesc('id')->first();
        $second = fn ($at) => $at === null ? '' : substr((string) $at, 0, 19);
        if (! $log || $log->source !== self::SOURCE_CHECK_IN || $log->to_value !== $room->hk_status || $second($log->created_at) !== $second($room->hk_status_changed_at)) {
            return null;
        }

        return $second($log->created_at) === $second($r->getRawOriginal('checked_in_at')) || self::firstSharerUndone($r, $second($log->created_at)) ? $log->from_value : null;
    }

    /** Durumu değiştiren giriş ($at) paylaşanındı ve bu rezervasyon içerideyken geri alındı (o sırada durum sorulmadı): oda ilk girişten öncekine döner. */
    private static function firstSharerUndone(Reservation $r, string $at): bool
    {
        if (! $r->share_group_id) {
            return false;
        }
        $logs = fn () => DB::table('pms_reservation_status_logs');
        $own = (int) $logs()->where('reservation_id', $r->id)->where('to_status', 'in_house')->max('id');
        $first = $logs()->whereIn('reservation_id', Reservation::query()->where('share_group_id', $r->share_group_id)->where('id', '<>', $r->id)->select('id'))
            ->where('to_status', 'in_house')->where('created_at', $at)->where('id', '<', $own)->value('reservation_id');

        return $first && $logs()->where('reservation_id', $first)->where('from_status', 'in_house')->whereIn('to_status', ['confirmed', 'tentative'])->where('id', '>', $own)->exists();
    }
}
