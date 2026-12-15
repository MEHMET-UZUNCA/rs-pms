<?php

namespace Tests\Feature\Domain;

use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;

/**
 * HATA-35: iki içerideki misafirin odası takas edilince (elle ya da eşitlemeyle) hiçbir oda boş / işaretçisiz kalmaz.
 * HATA-46: içerideki misafir, paylaşım dışı başka içerideki misafirin odasına taşınamaz; takas eşitlemede aynı turda, elle geçici odayla.
 */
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
        $b = $this->inHouse($type, $rate, 'DBL2', 3);
        $room = fn (string $n) => Room::query()->where('property_id', $this->property)->where('number', $n)->firstOrFail();
        $service = app(ReservationService::class);
        if ($sync) {   // eşitleme: aynı turda ikisi de odasından çıkıyor, sıra önemsiz
            SyncContext::run('fidelio_sync', fn () => [$service->assignRoom($a, $room('DBL2'), null, null, [$a->id, $b->id]),
                $service->assignRoom($b->fresh(), $room('DBL1'), null, null, [$a->id, $b->id])]);
        } else {       // elle: geçici odayla
            $service->assignRoom($a, $room('DBL3'), null);
            $service->assignRoom($b->fresh(), $room('DBL1'), null);
            $service->assignRoom($a->fresh(), $room('DBL2'), null);
        }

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

    public function test_manual_move_into_occupied_room_is_refused_unless_same_share(): void
    {
        $type = $this->roomType('DBL', 3);
        $rate = $this->rateCode();
        $a = $this->inHouse($type, $rate, 'DBL1', 3);
        $c = $this->inHouse($type, $rate, 'DBL2', 1);   // bugün çıkıyor: gece çakışması yok, yine de oda dolu
        $target = Room::query()->where('property_id', $this->property)->where('number', 'DBL2')->firstOrFail();
        try {
            app(ReservationService::class)->assignRoom($a, $target, null);
            $this->fail('Dolu odaya taşındı');
        } catch (ReservationException $e) {
            $this->assertSame(__('pms.err.room_occupied_by', ['res' => $c->confirmation_number]), $e->getMessage());
        }
        $this->assertSame($this->rid('DBL1'), (int) $a->fresh()->room_id);

        // Aynı paylaşım grubu: taşınabilir
        DB::table('pms_reservations')->whereIn('id', [$a->id, $c->id])->update(['share_group_id' => $a->id]);
        app(ReservationService::class)->assignRoom($a->fresh(), $target, null);
        $this->assertSame($target->id, (int) $a->fresh()->room_id);
    }

    private function rid(string $no): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $no)->value('id');
    }
}
