<?php

namespace App\Domain\Inventory\Support;

use Illuminate\Support\Facades\DB;

/**
 * Oda satırı kilidi. Tek kilit sırası (bütün yazma yolları): rezervasyon(lar) → oda(lar) → oda tipi (AvailabilityService), her adımda id
 * sırasıyla. Oda atama, tarih değişikliği, giriş / çıkış ve arıza (OOO) aynı satırı kilitler: çakışma ve arıza denetimi ile yazma arasına
 * başka kullanıcı giremez. Satırlar tek tek (birincil anahtarla) kilitlenir; ilgisiz odalar beklenmez.
 */
final class RoomLock
{
    /** @param  iterable<int|string|null>  $roomIds  işlem (transaction) içinde çağrılır */
    public static function rooms(iterable $roomIds): void
    {
        self::lock('pms_rooms', $roomIds);
    }

    /** @param  iterable<int|string|null>  $roomTypeIds  odalardan sonra çağrılır */
    public static function types(iterable $roomTypeIds): void
    {
        self::lock('pms_room_types', $roomTypeIds);
    }

    private static function lock(string $table, iterable $ids): void
    {
        foreach (collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->sort() as $id) {
            DB::table($table)->where('id', $id)->lockForUpdate()->value('id');
        }
    }
}
