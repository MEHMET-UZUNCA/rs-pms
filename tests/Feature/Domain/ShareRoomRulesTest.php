<?php

namespace Tests\Feature\Domain;

use App\Domain\Housekeeping\Services\HouseStatusService;
use App\Domain\Reservations\Services\BookingRules;
use Illuminate\Support\Facades\DB;

/** Paylaşımlı oda: farklı odalarda içerideki misafirler, ayrılmada müsaitlik ve ekranlarda tek oda sayımı. */
class ShareRoomRulesTest extends ReservationFixtureTestCase
{
    public function test_guests_in_house_in_different_rooms_cannot_share(): void
    {
        $a = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $b = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL2');
        $this->assertRefused(fn () => $this->svc->share($a->fresh(), $b->fresh()), 'DBL1, DBL2');
        $this->assertSame([null, null, 0], [$a->fresh()->share_group_id, $b->fresh()->share_group_id, (int) $this->inventory('2026-12-02')->available]);
    }

    /** Biri içeride, diğeri başka odaya atanmış: hangi taraftan başlanırsa başlansın herkes içerideki misafirin odasına geçer. */
    public function test_the_room_of_the_in_house_guest_wins(): void
    {
        $a = $this->assign($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $b = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL2');
        $this->svc->share($a->fresh(), $b->fresh());
        $this->assertSame([$this->room('DBL2')->id, $this->room('DBL2')->id], [(int) $a->fresh()->room_id, (int) $b->fresh()->room_id]);
    }

    public function test_leaving_the_share_needs_a_free_room(): void
    {
        $a = $this->book('2026-12-05', '2026-12-07');
        $b = $this->book('2026-12-05', '2026-12-07');
        $this->svc->share($a->fresh(), $b->fresh());
        $this->book('2026-12-05', '2026-12-07');
        $this->assertRefused(fn () => $this->svc->unshare($a->fresh()), BookingRules::OVERBOOK_MARK);
        $this->assertNotNull($a->fresh()->share_group_id);

        // Yetkili "yine de" ile geçer: düğme aynı isteği (DELETE) overbook=1 ile gönderir
        $user = $this->user();
        $this->actingAs($user)->delete(route('reservations.unshare', $a))->assertSessionHas('overbook_retry', route('reservations.unshare', $a))->assertSessionHas('overbook_method', 'DELETE');
        $this->actingAs($user)->get(route('reservations.edit', $a))->assertOk()->assertSee('name="_method" value="DELETE"', false)->assertSee(__('pms.card.overbook_anyway'));
        $this->actingAs($user)->delete(route('reservations.unshare', $a), ['overbook' => 1])->assertSessionHas('status', __('pms.share.removed'));
        $this->assertNull($a->fresh()->share_group_id);
    }

    public function test_leaving_the_share_with_free_rooms(): void
    {
        $a = $this->book('2026-12-05', '2026-12-07');
        $b = $this->book('2026-12-05', '2026-12-07');
        $this->svc->share($a->fresh(), $b->fresh());
        $this->svc->unshare($a->fresh());
        $this->assertSame(0, (int) $this->inventory('2026-12-05')->available);
    }

    public function test_shared_room_counts_once_on_the_screens(): void
    {
        $a = $this->book('2026-12-01', '2026-12-01', ['departure_date' => '2026-12-02']);
        $b = $this->book('2026-12-01', '2026-12-05');
        $this->svc->share($a->fresh(), $b->fresh());
        $this->assign($a, 'DBL1');
        $this->svc->checkIn($a->fresh());
        $this->svc->checkIn($b->fresh());
        $user = $this->user();

        $view = $this->actingAs($user)->get(route('housekeeping.index'))->assertOk();
        $row = $view->viewData('rooms')->where('number', 'DBL1');
        $this->assertCount(1, $row);
        $this->assertSame(['Deneme, Misafir / Deneme, Misafir', 4, false], [$row->first()->guest, $row->first()->adults, $row->first()->departing]);   // b kalıyor: oda çıkışta değil
        $this->assertSame(1, $view->viewData('counts')['occupied_dirty'] + $view->viewData('counts')['occupied_clean']);

        $s = app(HouseStatusService::class)->compute($this->property);
        $this->assertSame(['rooms' => 1, 'pax' => 4], array_intersect_key($s['movement']['current_occupancy'], ['rooms' => 1, 'pax' => 1]));
        $this->assertSame([1, 4], [$s['end_of_day']['in_house_tonight']['rooms'], $s['end_of_day']['in_house_tonight']['pax']]);
        $sellable = $s['total']['to_sell'];
        $this->assertSame($sellable - 1, $s['end_of_day']['available_tonight']);
        $this->assertEquals(2000, $s['end_of_day']['adr_gross']);   // odanın geliri / oda
        $this->assertEquals(500, $s['end_of_day']['adr_gross_pp']);

        $days = $this->actingAs($user)->get(route('front-office.room-rack', ['start' => '2026-12-01']))->assertOk()->viewData('days');
        $this->assertSame(1, collect($days)->first(fn ($d) => $d['date']->toDateString() === '2026-12-01')['occupied']);
        $this->businessDate('2026-12-02');
        DB::table('pms_reservations')->where('id', $b->id)->update(['departure_date' => '2026-12-02']);
        $this->assertTrue($this->actingAs($user)->get(route('housekeeping.index'))->viewData('rooms')->firstWhere('number', 'DBL1')->departing);
    }

    /** Erken çıkış: gününden önce ayrılan misafir; önceden kısaltılıp gününde çıkan sayılmaz. */
    public function test_early_departures_use_the_departure_planned_at_check_out(): void
    {
        $a = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $b = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL2');
        $this->svc->changeDates($b->fresh(), '2026-12-01', '2026-12-02');
        $this->businessDate('2026-12-02');
        DB::table('pms_reservation_nights')->whereIn('reservation_id', [$a->id, $b->id])->where('stay_date', '2026-12-01')->update(['status' => 'posted']);
        $this->svc->checkOut($a->fresh());
        $this->svc->checkOut($b->fresh());
        $this->assertSame(1, app(HouseStatusService::class)->compute($this->property)['movement']['early_departures']['rooms']);
    }
}
