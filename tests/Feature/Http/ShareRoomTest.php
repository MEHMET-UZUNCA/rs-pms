<?php

namespace Tests\Feature\Http;

use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ShareRoomTest extends DomainTestCase
{
    public function test_share_room_assignment_availability_and_check_out(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');

        // İçerideki bir misafirin odasına, bugün gelen ikinci rezervasyon paylaşımla girer
        $host = Reservation::where('status', 'in_house')->whereNotNull('room_id')->where('departure_date', '>', $bd)->firstOrFail();
        $service = app(ReservationService::class);
        $guest = $service->create(['property_id' => $this->property, 'profile_id' => $host->profile_id, 'room_type_id' => $host->room_type_id, 'rate_code_id' => $host->rate_code_id,
            'arrival_date' => $bd, 'departure_date' => $host->departure_date->toDateString(), 'adults' => 1, 'reservation_type_id' => $host->reservation_type_id,
            'market_segment_id' => $host->market_segment_id, 'source_code_id' => $host->source_code_id, 'manual_amount' => 0], $user->id);
        $inventory = fn () => (int) DB::table('pms_inventory_daily')->where('room_type_id', $host->room_type_id)->where('date', $bd)->value('sold_definite');
        $soldBefore = $inventory();

        $this->actingAs($user)->post("/reservations/{$guest->id}/share", ['partner' => $host->confirmation_number])->assertSessionHas('status');
        $guest->refresh();
        $this->assertSame([(int) $host->room_id, (int) $host->fresh()->share_group_id], [(int) $guest->room_id, (int) $guest->share_group_id]);
        $this->assertSame($soldBefore - 1, $inventory());   // paylaşılan oda tek oda
        $this->actingAs($user)->get("/reservations/{$guest->id}")->assertSee('data-share', false)->assertSee($host->confirmation_number);

        // Aynı odaya giriş: oda ortakta dolu ama paylaşım olduğu için girilir
        DB::table('pms_rooms')->where('id', $host->room_id)->update(['hk_status' => 'inspected']);
        $service->checkIn($guest->fresh(), $user->id);
        $this->assertSame('in_house', $guest->fresh()->status);

        // Biri çıkınca oda dolu kalır
        $folio = DB::table('pms_folios')->where('reservation_id', $guest->id)->get();
        $this->assertTrue($folio->every(fn ($f) => abs((float) $f->balance) < 0.01));
        DB::table('pms_reservations')->where('id', $guest->id)->update(['departure_date' => $bd]);
        $service->checkOut($guest->fresh(), $user->id);
        $room = DB::table('pms_rooms')->where('id', $host->room_id)->first();
        $this->assertSame(['occupied', (int) $host->id], [$room->fo_status, (int) $room->current_reservation_id]);

        // Paylaşımsız başka oda çakışması devam eder
        $other = Reservation::where('status', 'confirmed')->where('id', '<>', $guest->id)->whereNull('share_group_id')->first();
        if ($other && $other->arrival_date->lt($host->departure_date)) {
            $this->expectException(ReservationException::class);
            $service->assignRoom($other, Room::findOrFail($host->room_id), $user->id);
        }
    }
}
