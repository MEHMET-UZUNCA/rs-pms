<?php

namespace Tests\Feature\Domain;

use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SORU-11: erken çıkış aynı gün geri alınınca asıl çıkış tarihi geri gelir; iptal edilen geceler eski fiyat ve durumuyla açılır,
 * müsaitlik yeniden hesaplanır, overbooking sınırı uygulanır. Asıl tarih bugün ya da geçmişse çıkış bugün kalır.
 */
class UndoEarlyCheckOutTest extends DomainTestCase
{
    private string $bd;

    private int $type;

    private function earlyDeparted(int $nightsLeft): Reservation
    {
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->type = $this->roomType('SGL', 1);
        $rate = $this->rateCode();
        $id = $this->reservation($this->type, $rate, date('Y-m-d', strtotime($this->bd.' -1 day')), 1 + $nightsLeft);
        $room = (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('room_type_id', $this->type)->value('id');
        DB::table('pms_reservations')->where('id', $id)->update(['status' => 'in_house', 'room_id' => $room, 'check_in_business_date' => date('Y-m-d', strtotime($this->bd.' -1 day'))]);
        DB::table('pms_reservation_nights')->where('reservation_id', $id)->update(['room_id' => $room, 'amount' => 4500]);
        DB::table('pms_rooms')->where('id', $room)->update(['fo_status' => 'occupied', 'current_reservation_id' => $id]);
        app(AvailabilityService::class)->rebuild($this->property, CarbonImmutable::parse($this->bd)->subDay(), CarbonImmutable::parse($this->bd)->addDays(10));

        return app(ReservationService::class)->checkOut(Reservation::query()->findOrFail($id));
    }

    private function available(string $date): int
    {
        return (int) DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $this->type)->where('date', $date)->value('available');
    }

    public function test_undo_restores_original_departure_and_nights(): void
    {
        $r = $this->earlyDeparted(3);
        $original = date('Y-m-d', strtotime($this->bd.' +3 day'));
        $this->assertSame($this->bd, $r->departure_date->toDateString());
        $this->assertSame(1, $this->available($this->bd));

        $r = app(ReservationService::class)->undoCheckOut($r);
        $this->assertSame(['in_house', $original, 4], [$r->status, $r->departure_date->toDateString(), (int) $r->nights]);
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->get();
        $this->assertSame(['expected', 'expected', 'expected'], $nights->where('stay_date', '>=', $this->bd)->pluck('status')->values()->all());
        $this->assertEquals([4500, 4500, 4500], $nights->where('stay_date', '>=', $this->bd)->pluck('amount')->map(fn ($a) => (float) $a)->values()->all());
        $this->assertSame(0, $this->available($this->bd));
        $this->assertSame(0, $this->available(date('Y-m-d', strtotime($this->bd.' +2 day'))));
        $this->assertSame(1, $this->available($original));
    }

    public function test_undo_after_original_departure_day_keeps_today(): void
    {
        $r = $this->earlyDeparted(0);   // asıl çıkış bugün: normal çıkış
        $r = app(ReservationService::class)->undoCheckOut($r);
        $this->assertSame(['in_house', $this->bd], [$r->status, $r->departure_date->toDateString()]);
    }

    public function test_undo_is_refused_when_restored_nights_overbook(): void
    {
        $r = $this->earlyDeparted(2);
        $other = $this->reservation($this->type, $this->rateCode('RAC'), date('Y-m-d', strtotime($this->bd.' +1 day')), 2);   // odayı yarından alan yeni misafir
        app(AvailabilityService::class)->rebuild($this->property, CarbonImmutable::parse($this->bd), CarbonImmutable::parse($this->bd)->addDays(5));
        try {
            app(ReservationService::class)->undoCheckOut($r);
            $this->fail('Overbooking kontrolü yapılmadı');
        } catch (ReservationException $e) {
            $this->assertStringContainsString('SGL', $e->getMessage());
        }
        $this->assertSame(['checked_out', $this->bd], [$r->fresh()->status, $r->fresh()->departure_date->toDateString()]);
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '>=', $this->bd)->where('status', 'expected')->count());
        $this->assertNotNull($other);
    }

    public function test_navigator_message_names_restored_date(): void
    {
        $r = $this->earlyDeparted(3);
        $user = \App\Models\User::create(['username' => 'QFOM', 'name' => 'QFOM', 'email' => 'qfom@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);
        $this->withoutVite()->actingAs($user)->from('/reservations')->post(route('reservations.undo-check-out', $r))->assertSessionHas('status', __('pms.res.check_out_undone_restored', [
            'name' => $r->profile?->display_name, 'no' => $r->confirmation_number, 'date' => date('d.m', strtotime($this->bd.' +3 day'))]));
        $this->assertNotNull($user);
    }
}
