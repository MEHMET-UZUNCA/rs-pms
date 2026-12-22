<?php

namespace Tests\Feature\Domain;

use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;

/** Çıkışın / girişin geri alınması: planlanan çıkış, geceler, oda çakışması, tutar ve önceki durum. */
class UndoCheckOutRestoreTest extends ReservationFixtureTestCase
{
    /** Kısaltılmış konaklama: ilk plan (10.12) değil, çıkış anındaki plan (02.12) geçerlidir; gecesiz uzamaz. */
    public function test_shortened_stay_is_not_extended_without_nights(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-10'), 'DBL1');
        $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-02');
        $this->businessDate('2026-12-02');
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['status' => 'posted']);
        $this->svc->checkOut($r->fresh());

        $r = $this->svc->undoCheckOut($r->fresh());
        $this->assertSame(['in_house', '2026-12-02', 1], [$r->status, $r->departure_date->toDateString(), (int) $r->nights]);
        $this->assertSame(['2026-12-01' => 'posted'], $this->nights($r));

        // sütun eklenmeden önceki çıkış (boş): iptal satırı olmayan geceye uzamaz
        $this->svc->checkOut($r->fresh());
        DB::table('pms_reservations')->where('id', $r->id)->update(['planned_departure_date' => null]);
        $this->assertSame('2026-12-02', $this->svc->undoCheckOut($r->fresh())->departure_date->toDateString());
    }

    /** Uzatılmış konaklamada erken çıkış: ilk plan değil, uzatılmış tarih geri gelir. */
    public function test_extended_stay_returns_to_its_extended_departure(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-03'), 'DBL1');
        $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-06');
        $out = $this->svc->checkOut($r->fresh());
        $this->assertEquals(0, $out->total_room_amount);   // kalmadığı geceler toplamdan düşer (komisyon ve raporlar bunu okur)

        $r = $this->svc->undoCheckOut($r->fresh());
        $this->assertSame(['2026-12-06', 5, null], [$r->departure_date->toDateString(), (int) $r->nights, $r->planned_departure_date]);
        $this->assertCount(5, array_filter($this->nights($r), fn ($s) => $s === 'expected'));
        $this->assertEquals(5000, $r->total_room_amount);
        $this->assertSame(5, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('room_id', $this->room('DBL1')->id)->count());
        $this->assertSame(1, (int) $this->inventory('2026-12-05')->sold_definite);
    }

    public function test_early_check_out_total_keeps_only_stayed_nights(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $this->businessDate('2026-12-03');
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '<', '2026-12-03')->update(['status' => 'posted']);
        $this->assertEquals(2000, $this->svc->checkOut($r->fresh())->total_room_amount);
    }

    public function test_undo_is_refused_when_the_room_was_given_away(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $this->svc->checkOut($r->fresh());
        $other = $this->assign($this->book('2026-12-02', '2026-12-05'), 'DBL1');
        $this->assertRefused(fn () => $this->svc->undoCheckOut($r->fresh()), $other->confirmation_number);
        $this->assertSame('checked_out', $r->fresh()->status);

        // Diğer misafir başka odaya alınınca geri alınır
        $this->assign($other, 'DBL2');
        $this->assertSame('2026-12-05', $this->svc->undoCheckOut($r->fresh())->departure_date->toDateString());
    }

    public function test_undo_is_refused_when_the_room_is_out_of_order(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-05'), 'DBL1');
        $this->svc->checkOut($r->fresh());
        $this->outage('DBL1', '2026-12-01', '2026-12-02');
        $this->assertRefused(fn () => $this->svc->undoCheckOut($r->fresh()), '01.12.2026');
        $this->assertSame('checked_out', $r->fresh()->status);
    }

    /** Yanlış girişin geri alınması opsiyonu kesin satışa çevirmez. */
    public function test_undo_check_in_returns_to_the_previous_status(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-03', ['status' => 'tentative']), 'DBL1');
        $this->assertSame(1, (int) $this->inventory('2026-12-01')->sold_definite);
        $this->assertSame('tentative', DB::table('pms_reservation_status_logs')->where('reservation_id', $r->id)->where('to_status', 'in_house')->value('from_status'));
        $r = $this->svc->undoCheckIn($r->fresh());
        $this->assertSame('tentative', $r->status);
        $this->assertSame(0, (int) $this->inventory('2026-12-01')->sold_definite);

        $c = $this->checkIn($this->book('2026-12-01', '2026-12-03'), 'DBL2');
        $this->assertSame('confirmed', app(ReservationService::class)->undoCheckIn($c->fresh())->status);
    }
}
