<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-114: içerideki konaklama, odası başkasına ayrılmış gecelere uzatılamaz (ön faturalı ya da değil); iki rezervasyon aynı odayı tutmaz. */
class RoomClashExtendTest extends DomainTestCase
{
    private int $type;

    private int $rate;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->roomType('DBL', 2);
        $this->rate = $this->rateCode('CLX');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 800, 'price_2' => 1000]);
        $this->room = Room::query()->where('number', 'DBL1')->firstOrFail();
    }

    private function book(string $arrival, string $departure): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Uzat, '.$arrival, 'nationality_code' => 'TR']);
        $r = app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $this->rate, 'arrival_date' => $arrival,
            'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ]);

        return app(ReservationService::class)->assignRoom($r->fresh(), $this->room);
    }

    private function refused(callable $fn): string
    {
        try {
            $fn();
        } catch (ReservationException $e) {
            return $e->getMessage();
        }
        $this->fail('uzatma reddedilmeliydi');
    }

    public function test_extension_over_booked_room_is_refused(): void
    {
        $svc = app(ReservationService::class);
        $a = $svc->checkIn($this->book('2026-12-01', '2026-12-03')->fresh());
        $b = $this->book('2026-12-03', '2026-12-05');

        $msg = $this->refused(fn () => $svc->changeDates($a->fresh(), '2026-12-01', '2026-12-04'));
        $this->assertStringContainsString('DBL1', $msg);
        $this->assertStringContainsString($b->confirmation_number, $msg);
        $this->assertSame('2026-12-03', $a->fresh()->departure_date->toDateString());

        // kart üzerinden (elle fiyatla) de
        $this->refused(fn () => $svc->update($a->fresh(), ['departure_date' => '2026-12-04', 'manual_amount' => 900]));
        $this->assertSame('2026-12-03', $a->fresh()->departure_date->toDateString());

        // ön faturalı konaklamada da
        app(AdvanceBillService::class)->post($a->fresh());
        $this->refused(fn () => $svc->changeDates($a->fresh(), '2026-12-01', '2026-12-05'));
        $this->assertSame(1, DB::table('pms_reservation_nights')->where('room_id', $this->room->id)->where('stay_date', '2026-12-03')->where('status', '<>', 'cancelled')->count());

        // diğer rezervasyon başka odaya alınınca uzatma yapılır; boş gecelere uzatma zaten serbest
        $svc->assignRoom($b->fresh(), Room::query()->where('number', 'DBL2')->firstOrFail());
        $svc->changeDates($a->fresh(), '2026-12-01', '2026-12-04');
        $this->assertSame('2026-12-04', $a->fresh()->departure_date->toDateString());
    }
}
