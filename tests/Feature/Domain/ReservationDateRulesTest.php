<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BookingRules;
use Illuminate\Support\Facades\DB;

/** Tarih değişikliğinin kuralları bütün yollarda aynı: geçmiş geliş / çıkış, elle fiyatlı kart kaydı, arızalı oda. */
class ReservationDateRulesTest extends ReservationFixtureTestCase
{
    public function test_manual_price_save_releases_the_advance_bill(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        app(AdvanceBillService::class)->post($r->fresh());
        $balance = fn () => (float) DB::table('pms_folios')->where('reservation_id', $r->id)->sum('balance');
        $this->assertSame(4000.0, $balance());

        $this->svc->update($r->fresh(), ['manual_amount' => 900, 'manual_reason_code_id' => $this->rateReason(), 'departure_date' => '2026-12-03']);
        $this->assertSame(2000.0, $balance());   // kalınmayacak iki gece geri alındı
        $this->assertSame(['posted', 'posted', 'cancelled', 'cancelled'], array_values($this->nights($r)));
        $this->assertSame(0, (int) $this->inventory('2026-12-04')->sold_definite);
    }

    /** Ters kaydı olan gece silinemez: elle fiyatlı kısaltma hata vermez, geceyi iptal eder (HATA-101). */
    public function test_manual_price_save_after_a_reversed_advance_bill(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        app(AdvanceBillService::class)->post($r->fresh());
        $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-03');
        $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-05');
        $this->svc->update($r->fresh(), ['manual_amount' => 900, 'manual_reason_code_id' => $this->rateReason(), 'departure_date' => '2026-12-04']);
        $this->assertSame(['posted', 'posted', 'expected', 'cancelled'], array_values($this->nights($r)));
    }

    /** Elle fiyatla uzatma da overbooking sınırına takılır (denetim yeni geceler kurulmadan yapılıyordu). */
    public function test_manual_price_extension_checks_capacity(): void
    {
        $r = $this->book('2026-12-05', '2026-12-06');
        $this->book('2026-12-06', '2026-12-08');
        $this->book('2026-12-06', '2026-12-08');
        $this->assertRefused(fn () => $this->svc->update($r->fresh(), ['manual_amount' => 900, 'manual_reason_code_id' => $this->rateReason(), 'departure_date' => '2026-12-07']),
            BookingRules::OVERBOOK_MARK);
        $this->assertSame('2026-12-06', $r->fresh()->departure_date->toDateString());
    }

    public function test_in_house_departure_cannot_be_before_the_business_date(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-10'), 'DBL1');
        $this->businessDate('2026-12-05');
        $this->assertRefused(fn () => $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-03'), '05.12.2026');
        $this->assertRefused(fn () => $this->svc->update($r->fresh(), ['departure_date' => '2026-12-03', 'manual_amount' => 5, 'manual_reason_code_id' => $this->rateReason()]), '05.12.2026');
        $user = $this->user();
        $this->actingAs($user)->post(route('front-office.room-rack.move', $r), ['room_id' => $this->room('DBL1')->id, 'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-03'])
            ->assertSessionHas('error');
        $this->actingAs($user)->put(route('reservations.update', $r), $this->cardPayload($r->fresh(), ['departure_date' => '03.12.2026']))->assertSessionHasErrors();
        $this->assertSame('2026-12-10', $r->fresh()->departure_date->toDateString());
        // bugün çıkacak olarak kısaltmak serbest
        $this->assertSame('2026-12-05', $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-05')->departure_date->toDateString());
    }

    public function test_past_arrival_is_refused(): void
    {
        $this->assertRefused(fn () => $this->book('2026-11-25', '2026-12-03'), '25.11.2026');
        $r = $this->book('2026-12-05', '2026-12-07');
        $this->assertRefused(fn () => $this->svc->changeDates($r->fresh(), '2026-11-30', '2026-12-07'), '30.11.2026');
        $this->actingAs($this->user())->post(route('reservations.store'), $this->cardPayload($r, ['arrival_date' => '25.11.2026', 'departure_date' => '03.12.2026']))->assertSessionHasErrors('reservation');
        $this->assertSame(1, Reservation::query()->count());

        // Gelişi geçmiş eski kayıt düzenlenebilir (geliş değişmiyorsa); açık izinle (sistem çağrısı) geçmiş konaklama yazılır
        $this->businessDate('2026-12-06');
        $this->assertSame('2026-12-08', $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-08')->departure_date->toDateString());
        $this->assertSame('2026-12-04', $this->svc->changeDates($r->fresh(), '2026-12-04', '2026-12-08', allowPast: true)->arrival_date->toDateString());
    }

    public function test_extension_into_an_outage_is_refused(): void
    {
        $r = $this->assign($this->book('2026-12-05', '2026-12-07'), 'DBL1');
        $this->outage('DBL1', '2026-12-08', '2026-12-10');
        $this->assertRefused(fn () => $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-09'), '08.12.2026');
        $this->assertRefused(fn () => $this->svc->update($r->fresh(), ['departure_date' => '2026-12-09', 'manual_amount' => 5, 'manual_reason_code_id' => $this->rateReason()]), '08.12.2026');
        $this->assertSame('2026-12-07', $r->fresh()->departure_date->toDateString());
        $this->assertSame('2026-12-08', $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-08')->departure_date->toDateString());   // arıza çıkış günü başlıyor
    }
}
