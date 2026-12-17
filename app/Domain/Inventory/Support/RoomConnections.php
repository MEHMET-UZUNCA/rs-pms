<?php

namespace App\Domain\Inventory\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * B6 — Bağlantılı odalar (Suite8 Connecting Rooms): ara kapıyla birbirine açılan odalar. pms_room_connections iki yönlü kaydedilir
 * (1104 ↔ 1105 için iki satır). Tanım Ayarlar → Odalar → oda kartında; oda planında ve rezervasyon kartında gösterilir.
 */
class RoomConnections
{
    /** @return Collection<int, Collection<int, object{id: int, number: string}>> oda id => bağlantılı odalar (numara sırasıyla) */
    public static function map(int $propertyId, ?iterable $roomIds = null): Collection
    {
        return DB::table('pms_room_connections as c')->join('pms_rooms as r', 'r.id', '=', 'c.room_id')->join('pms_rooms as o', 'o.id', '=', 'c.connected_room_id')
            ->where('r.property_id', $propertyId)->whereNull('o.deleted_at')
            ->when($roomIds !== null, fn ($q) => $q->whereIn('c.room_id', collect($roomIds)->all()))
            ->orderBy('o.number')->get(['c.room_id', 'o.id', 'o.number'])->groupBy('room_id');
    }

    /** @return Collection<int, object{id: int, number: string}> */
    public static function of(int $propertyId, int $roomId): Collection
    {
        return self::map($propertyId, [$roomId])->get($roomId, collect());
    }

    /**
     * Odanın bağlantılarını verilen listeye eşitler (iki yönlü).
     *
     * @param  list<int>  $connectedIds
     */
    public static function sync(int $roomId, array $connectedIds): void
    {
        $connectedIds = array_values(array_unique(array_filter(array_map('intval', $connectedIds), fn ($id) => $id !== $roomId)));
        DB::table('pms_room_connections')->where('room_id', $roomId)->orWhere('connected_room_id', $roomId)->delete();
        foreach ($connectedIds as $other) {
            DB::table('pms_room_connections')->insert([['room_id' => $roomId, 'connected_room_id' => $other, 'created_at' => now()],
                ['room_id' => $other, 'connected_room_id' => $roomId, 'created_at' => now()]]);
        }
    }
}
