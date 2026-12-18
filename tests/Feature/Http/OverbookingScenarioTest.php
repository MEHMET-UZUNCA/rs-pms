<?php

namespace Tests\Feature\Http;

use App\Domain\Inventory\Models\Room;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\RecordLock;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** QA (tester): paths that put a reservation back into inventory must pass the same overbooking check as a new booking. */
class OverbookingScenarioTest extends DomainTestCase
{
    private int $type;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // business date 01.12.2026
        $this->type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'YSU')->value('id');
        $this->clerk = User::create(['username' => 'KATIP', 'name' => 'KATIP', 'email' => 'katip@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function make(string $typeCode, string $name = 'Dolu, Otel'): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => $name]);

        return app(ReservationService::class)->create(['property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type,
            'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'arrival_date' => '2026-12-05', 'departure_date' => '2026-12-06', 'adults' => 2, 'manual_amount' => 5000,
            'reservation_type_id' => $this->id('pms_reservation_types', $typeCode), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR')]);
    }

    private function fill(): void
    {
        for ($i = 0; $i < 60 && ($i === 0 || $this->available() > 0); $i++) {
            $this->make('GTD');
        }
    }

    private function available(): int
    {
        return (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', '2026-12-05')->value('available');
    }

    public function test_option_turned_guaranteed_on_full_day_is_checked(): void
    {
        $opt = $this->make('OPT', 'Opsiyon, Misafir');   // does not deduct
        $this->fill();
        $this->assertSame(0, $this->available());

        $this->actingAs($this->clerk)->put("/reservations/{$opt->id}", [
            'arrival_date' => '05.12.2026', 'departure_date' => '06.12.2026', 'adults' => 2, 'room_type_id' => $this->type, 'rate_code_id' => $opt->rate_code_id,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $opt->market_segment_id, 'source_code_id' => $opt->source_code_id,
            'guarantee_type' => 'none', '_lock' => RecordLock::token($opt->fresh()),
        ]);
        $this->assertSame(0, $this->available() < 0 ? 1 : 0,
            'a clerk without overbooking approval turned an option into a guaranteed booking on a full day: available '.$this->available().', type '.$opt->fresh()->reservationType?->code);
    }

    public function test_room_rack_extension_onto_full_day_is_checked(): void
    {
        // reservation 04.12–05.12 in a room, then the type is sold out for 05.12 (unassigned bookings)
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Uzat, Misafir']);
        $rate = RateCode::query()->findOrFail($this->id('pms_rate_codes', 'BAR'));
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate->id, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31',
            'weekdays' => 127, 'price_default' => 5000, 'price_1' => 5000, 'price_2' => 5000, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotNull($rate, 'no rate code with a price for 04–05.12');
        $room = (int) DB::table('pms_rooms as rm')->where('rm.room_type_id', $this->type)->where('rm.is_active', true)->where('rm.is_pseudo', false)
            ->whereNotExists(fn ($q) => $q->from('pms_reservations as x')->whereColumn('x.room_id', 'rm.id')->whereIn('x.status', ['confirmed', 'in_house', 'tentative'])
                ->where('x.arrival_date', '<', '2026-12-06')->where('x.departure_date', '>', '2026-12-04'))->orderBy('rm.number')->value('rm.id');
        $r = app(ReservationService::class)->create(['property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type,
            'rate_code_id' => $rate->id, 'arrival_date' => '2026-12-04', 'departure_date' => '2026-12-05', 'adults' => 2,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR')]);
        $r = app(ReservationService::class)->assignRoom($r, Room::findOrFail($room));
        $this->fill();
        $this->assertSame(0, $this->available());

        $this->actingAs($this->clerk)->post("/room-rack/{$r->id}/move", ['room_id' => $room, 'arrival_date' => '2026-12-04', 'departure_date' => '2026-12-06']);
        $this->assertSame(0, $this->available() < 0 ? 1 : 0,
            'room rack drag extended the stay onto a sold-out day without overbooking check (the card blocks the same change): available '.$this->available()
            .', departure '.$r->fresh()->departure_date->toDateString());
    }

    public function test_reinstate_on_full_day_is_checked(): void
    {
        $r = $this->make('GTD', 'İptal, Misafir');
        app(ReservationService::class)->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id'));
        $this->fill();
        $this->assertSame(0, $this->available());

        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/reinstate");
        $this->assertSame(0, $this->available() < 0 ? 1 : 0,
            'reinstate of a cancelled reservation on a full day was accepted without overbooking check: available '.$this->available().', status '.$r->fresh()->status);
    }

    /** Low (c): reddin "yine de" vaadi gerçek — overbooking yetkilisine düğme çıkar, yetkisize çıkmaz. */
    public function test_reinstate_overbook_retry_for_authorised_user_only(): void
    {
        $r = $this->make('GTD', 'İptal, Misafir');
        app(ReservationService::class)->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id'));
        $this->fill();
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/reinstate")->assertSessionHas('error')->assertSessionMissing('overbook_retry');

        $boss = User::create(['username' => 'AMIR', 'name' => 'AMIR', 'email' => 'amir@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $boss->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $retry = $this->actingAs($boss)->post("/reservations/{$r->id}/reinstate")->assertSessionHas('overbook_retry')->getSession()->get('overbook_retry');
        $this->assertSame('cancelled', $r->fresh()->status);
        $this->actingAs($boss)->post($retry, ['overbook' => 1])->assertSessionHas('status');
        $this->assertSame(['confirmed', -1], [$r->fresh()->status, $this->available()]);
    }
}
