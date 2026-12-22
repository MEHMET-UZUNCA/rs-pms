<?php

namespace Tests\Feature\Domain;

use App\Domain\Reservations\Services\ReservationOptionsService;
use Illuminate\Support\Facades\DB;

/** Her gün tekrarlanan ikram her gün listelenir ve teslim edilir. */
class DailyAmenityDeliveryTest extends ReservationFixtureTestCase
{
    public function test_daily_amenity_is_delivered_every_day(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-04'), 'DBL1');
        $s = app(ReservationOptionsService::class);
        $wine = DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'QW', 'name' => 'Wine', 'price' => 50, 'transaction_code_id' => $this->code('200') ?: $this->code('100')]);
        $id = $s->addAmenity($r->fresh(), $wine, '2026-12-01', 'daily', 1, null, null);
        $status = fn (string $d) => $s->amenitiesDue($this->property, $d)->pluck('status')->all();
        $user = $this->user();

        $this->actingAs($user)->post(route('amenities.update', $id), ['status' => 'delivered', 'date' => '2026-12-01'])->assertSessionHas('status');
        $this->assertSame([['delivered'], ['pending']], [$status('2026-12-01'), $status('2026-12-02')]);
        $this->assertRefused(fn () => $s->setAmenityStatus($r->fresh(), $id, 'delivered', null), __('pms.opt.err_closed'));
        $this->assertRefused(fn () => $s->setAmenityStatus($r->fresh(), $id, 'delivered', null, '2026-12-02'), '02.12.2026');   // ileri gün

        $this->businessDate('2026-12-02');
        $this->assertSame('pending', $s->amenityDayStatus($r->fresh(), DB::table('pms_reservation_amenities')->find($id)));
        $this->actingAs($user)->get(route('reservations.edit', $r))->assertOk()->assertSee('data-amenity-status', false);
        $s->setAmenityStatus($r->fresh(), $id, 'delivered', $user->id);
        $this->assertSame(['delivered'], $status('2026-12-02'));
        $this->assertSame(2, DB::table('pms_reservation_amenity_postings')->where('reservation_amenity_id', $id)->count());   // her günün ücreti
        $s->setAmenityStatus($r->fresh(), $id, 'pending', null, '2026-12-02');
        $this->assertSame([['delivered'], ['pending']], [$status('2026-12-01'), $status('2026-12-02')]);
        $s->setAmenityStatus($r->fresh(), $id, 'cancelled', null);   // kalan günler iptal
        $this->assertSame([], $status('2026-12-03'));
    }

    public function test_migration_moves_old_daily_deliveries(): void
    {
        $r = $this->book('2026-12-01', '2026-12-04');
        $a = DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'QF', 'name' => 'Fruit']);
        $row = fn (string $cycle) => DB::table('pms_reservation_amenities')->insertGetId(['reservation_id' => $r->id, 'amenity_id' => $a, 'deliver_date' => '2026-12-01', 'cycle' => $cycle,
            'quantity' => 1, 'status' => 'delivered', 'delivered_at' => '2026-12-02 09:00:00']);
        [$daily, $once] = [$row('daily'), $row('once')];
        $migration = require database_path('migrations/2026_12_28_130000_reservation_amenity_deliveries.php');
        $migration->down();
        $this->assertSame('delivered', DB::table('pms_reservation_amenities')->where('id', $daily)->value('status'));
        $migration->up();
        $this->assertSame(['pending', 'delivered'], [DB::table('pms_reservation_amenities')->where('id', $daily)->value('status'), DB::table('pms_reservation_amenities')->where('id', $once)->value('status')]);
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_reservation_amenity_deliveries')->where('reservation_amenity_id', $daily)->sole()->service_date, 0, 10));
    }
}
