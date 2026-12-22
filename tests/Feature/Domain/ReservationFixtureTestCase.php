<?php

namespace Tests\Feature\Domain;

use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;

/** Denetim bulguları (rezervasyon / oda) testlerinin ortak verisi: iki odalı DBL tipi, 1000 TRY fiyat kodu, iş günü 01.12.2026. */
abstract class ReservationFixtureTestCase extends DomainTestCase
{
    protected int $type;

    protected int $rate;

    protected ReservationService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->type = $this->roomType('DBL', 2);
        $this->rate = $this->rateCode('ADV');
        DB::table('pms_room_types')->where('id', $this->type)->update(['max_adults' => 3, 'max_children' => 3, 'max_occupancy' => 5]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31',
            'price_1' => 800, 'price_2' => 1000]);
        $this->svc = app(ReservationService::class);
    }

    protected function book(string $arrival, string $departure, array $extra = []): Reservation
    {
        $id = fn (string $table) => (int) DB::table($table)->where('property_id', $this->property)->value('id');
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Deneme', 'first_name' => 'Misafir',
            'display_name' => 'Deneme, Misafir', 'nationality_code' => 'TR']);

        return $this->svc->create($extra + ['property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $this->rate,
            'arrival_date' => $arrival, 'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => $id('pms_market_segments'), 'source_code_id' => $id('pms_source_codes')]);
    }

    protected function room(string $number): Room
    {
        return Room::query()->where('number', $number)->firstOrFail();
    }

    protected function assign(Reservation $r, string $room): Reservation
    {
        return $this->svc->assignRoom($r->fresh(), $this->room($room));
    }

    protected function checkIn(Reservation $r, string $room): Reservation
    {
        $this->assign($r, $room);

        return $this->svc->checkIn($r->fresh());
    }

    protected function businessDate(string $date): void
    {
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $date]);
    }

    protected function outage(string $room, string $from, string $to, ?string $return = 'dirty'): int
    {
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'room_status')->value('id');

        return app(HousekeepingService::class)->putOutOfOrder($this->property, $this->room($room)->id, 'ooo', $from, $to, $reason, null, null, $return);
    }

    protected function user(string $role = 'admin'): User
    {
        $u = User::create(['username' => 'Q'.strtoupper($role), 'name' => 'Q', 'email' => 'q'.strtolower($role).'@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** @return array<string, string> gece tarihi (gg.aa yerine Y-m-d) => durum */
    protected function nights(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('status', 'stay_date')
            ->mapWithKeys(fn ($s, $d) => [substr((string) $d, 0, 10) => $s])->all();
    }

    protected function inventory(string $date): object
    {
        return DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', $date)->first();
    }

    protected function assertRefused(callable $action, string $contains, string $exception = ReservationException::class): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e, $e->getMessage());
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail('Reddedilmedi: '.$contains);
    }

    protected function cardPayload(Reservation $r, array $x = []): array
    {
        return $x + ['profile_id' => $r->profile_id, 'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'),
            'adults' => $r->adults, 'children' => $r->children, 'room_type_id' => $r->room_type_id, 'room_id' => $r->room_id, 'rate_code_id' => $r->rate_code_id,
            'reservation_type_id' => $r->reservation_type_id, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'credit_card'];
    }
}
