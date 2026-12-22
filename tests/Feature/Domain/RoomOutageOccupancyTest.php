<?php

namespace Tests\Feature\Domain;

use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\HousekeepingService;
use Illuminate\Support\Facades\DB;

/** Arıza (OOO) kaydı ile odadaki misafir: çıkışı bugün olan ve günübirlik misafir de odayı kullanır. */
class RoomOutageOccupancyTest extends ReservationFixtureTestCase
{
    public function test_outage_is_refused_while_a_due_out_guest_is_in_the_room(): void
    {
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-02'), 'DBL1');
        $this->businessDate('2026-12-02');
        $this->assertRefused(fn () => $this->outage('DBL1', '2026-12-02', '2026-12-04'), $r->confirmation_number, HousekeepingException::class);
        $this->businessDate('2026-12-03');   // çıkışı geçmiş, hâlâ içeride
        $this->assertRefused(fn () => $this->outage('DBL1', '2026-12-03', '2026-12-04'), $r->confirmation_number, HousekeepingException::class);
        $this->assertGreaterThan(0, $this->outage('DBL1', '2026-12-04', '2026-12-05'));   // yarın başlayan arıza girilebilir
    }

    public function test_outage_is_refused_for_a_day_use_room(): void
    {
        $d = $this->assign($this->book('2026-12-02', '2026-12-02', ['is_day_use' => true]), 'DBL2');
        $this->assertRefused(fn () => $this->outage('DBL2', '2026-12-02', '2026-12-04'), $d->confirmation_number, HousekeepingException::class);
        $this->assertGreaterThan(0, $this->outage('DBL2', '2026-12-03', '2026-12-04'));
    }

    public function test_day_use_guest_cannot_be_put_in_an_out_of_order_room(): void
    {
        $this->outage('DBL1', '2026-12-02', '2026-12-03');
        $d = $this->book('2026-12-02', '2026-12-02', ['is_day_use' => true]);
        $this->assertRefused(fn () => $this->assign($d, 'DBL1'), 'DBL1');
        $this->assertNull($d->fresh()->room_id);
    }

    public function test_releasing_a_future_outage_keeps_the_room_clean(): void
    {
        DB::table('pms_rooms')->where('number', 'DBL1')->update(['hk_status' => 'clean']);
        $release = fn (int $id) => app(HousekeepingService::class)->release($this->property, $id, null);
        $release($this->outage('DBL1', '2026-12-20', '2026-12-22'));
        $this->assertSame('clean', $this->room('DBL1')->hk_status);
        $release($this->outage('DBL1', '2026-12-01', '2026-12-22'));   // başlamış arıza: dönüş durumu uygulanır
        $this->assertSame('dirty', $this->room('DBL1')->hk_status);
    }
}
