<?php

namespace Tests\Feature\Domain;

use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;

/** HATA-35: iki içerideki misafirin odası takas edilince (elle ya da eşitlemeyle) hiçbir oda boş / işaretçisiz kalmaz. */
class RoomSwapTest extends DomainTestCase
{
    private function inHouse(int $type, int $rate, string $roomNo, int $nights): Reservation
    {
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $id = $this->reservation($type, $rate, date('Y-m-d', strtotime($bd.' -1 day')), $nights);
        $room = (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $roomNo)->value('id');
        DB::table('pms_reservations')->where('id', $id)->update(['status' => 'in_house', 'room_id' => $room, 'check_in_business_date' => date('Y-m-d', strtotime($bd.' -1 day'))]);
        DB::table('pms_reservation_nights')->where('reservation_id', $id)->update(['room_id' => $room]);
        DB::table('pms_rooms')->where('id', $room)->update(['fo_status' => 'occupied', 'current_reservation_id' => $id]);

        return Reservation::query()->findOrFail($id);
    }

    private function swapRooms(bool $sync): void
    {
        $type = $this->roomType('DBL', 3);
        $rate = $this->rateCode();
        $a = $this->inHouse($type, $rate, 'DBL1', 3);
        $b = $this->inHouse($type, $rate, 'DBL2', 1);   // bugün çıkıyor: gece çakışması yok, takas tek adımda olur
        $room = fn (string $n) => Room::query()->where('property_id', $this->property)->where('number', $n)->firstOrFail();
        $service = app(ReservationService::class);
        $run = fn () => [$service->assignRoom($a, $room('DBL2'), null), $service->assignRoom($b->fresh(), $room('DBL1'), null)];
        $sync ? SyncContext::run('fidelio_sync', $run) : $run();

        foreach (['DBL1' => $b, 'DBL2' => $a] as $no => $guest) {
            $r = $room($no);
            $this->assertSame(['occupied', $guest->id], [$r->fo_status, (int) $r->current_reservation_id], "$no: ".json_encode($r->only('fo_status', 'current_reservation_id')));
        }
    }

    public function test_manual_swap_keeps_both_rooms_occupied(): void
    {
        $this->swapRooms(false);
    }

    public function test_sync_swap_keeps_both_rooms_occupied(): void
    {
        $this->swapRooms(true);
    }
}
