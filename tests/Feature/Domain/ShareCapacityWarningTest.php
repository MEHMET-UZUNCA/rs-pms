<?php

namespace Tests\Feature\Domain;

use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/** QA bo: paylaşılan odada toplam kişi kapasiteyi aşınca uyarır, kayıt sürer. */
class ShareCapacityWarningTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pms_room_types')->where('id', $this->type)->update(['max_adults' => 2, 'max_children' => 1, 'max_occupancy' => 3]);
        $this->businessDate('2026-12-01');
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_filter($this->svc->takeWarnings(), fn ($w) => str_contains($w, 'shared')));
    }

    private function text(string $kind, int $allowed, int $given, string $dates, string $type = 'DBL'): string
    {
        return __('pms.share.capacity_'.$kind, compact('type', 'allowed', 'given', 'dates'));
    }

    private function reason(): int
    {
        return (int) DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'CXX', 'name' => 'İptal', 'is_active' => true]);
    }

    private function pair(int $a, int $b, array $datesB = ['2026-12-10', '2026-12-12']): array
    {
        [$x, $y] = [$this->book('2026-12-10', '2026-12-12', ['adults' => $a]), $this->book(...[...$datesB, ['adults' => $b]])];
        $this->svc->takeWarnings();
        $this->svc->share($x, $y);

        return [$x->fresh(), $y->fresh()];
    }

    public function test_sharing_warns_and_is_saved(): void
    {
        [$a, $b] = $this->pair(2, 2);
        $this->assertSame([$this->text('adults', 2, 4, '10.12.2026, 11.12.2026')], $this->warnings());
        $this->assertNotNull($a->share_group_id);
        $this->assertSame($a->share_group_id, $b->share_group_id);
    }

    public function test_fitting_share_and_unrelated_change_do_not_warn(): void
    {
        [$a] = $this->pair(1, 1);
        $this->assertSame([], $this->warnings());
        DB::table('pms_reservations')->where('id', $a->id)->update(['adults' => 2]);   // önceden aşılmış
        $this->svc->update($a->fresh(), ['guest_comments' => 'not']);
        $this->assertSame([], $this->warnings());
    }

    public function test_only_common_nights_of_open_reservations_count(): void
    {
        [$a, $b] = $this->pair(1, 1, ['2026-12-11', '2026-12-13']);
        $this->svc->update($b, ['adults' => 2]);
        $this->assertSame([$this->text('adults', 2, 3, '11.12.2026')], $this->warnings());
        $this->svc->cancel($a, $this->reason());
        $this->svc->update($b->fresh(), ['adults' => 1]);
        $this->svc->update($b->fresh(), ['adults' => 2]);
        $this->assertSame([], $this->warnings());
    }

    public function test_children_and_total_persons(): void
    {
        [$a, $b] = $this->pair(1, 1);
        $this->svc->update($a, ['child_bands' => [1 => 1]]);
        $this->assertSame([], $this->warnings());
        $this->svc->update($b, ['child_bands' => [1 => 1]]);
        $this->assertSame([$this->text('children', 1, 2, '10.12.2026, 11.12.2026')], $this->warnings());
        DB::table('pms_room_types')->where('id', $this->type)->update(['max_children' => 0]);
        $this->svc->update($b->fresh(), ['child_bands' => [1 => 2]]);
        $this->assertSame([$this->text('total', 3, 5, '10.12.2026, 11.12.2026')], $this->warnings());
    }

    public function test_room_and_room_type_change_warn_once_for_the_group(): void
    {
        [$a, $b] = $this->pair(1, 2);
        $this->svc->takeWarnings();
        $this->svc->assignRoom($a, $this->room('DBL1'));
        $this->assertSame([$this->text('adults', 2, 3, '10.12.2026, 11.12.2026')], $this->warnings());
        $this->assertSame($this->room('DBL1')->id, (int) $b->fresh()->room_id);
        $small = $this->roomType('SGL', 1);
        DB::table('pms_room_types')->where('id', $small)->update(['max_adults' => 1, 'max_children' => 0, 'max_occupancy' => 1]);
        $this->svc->assignRoom($a->fresh(), $this->room('SGL1'), changeType: true);
        $this->assertSame([$this->text('adults', 1, 3, '10.12.2026, 11.12.2026', 'SGL')], $this->warnings());
        $this->svc->assignRoom($a->fresh(), $this->room('SGL1'));   // aynı oda: değişiklik yok
        $this->assertSame([], $this->warnings());
    }

    public function test_third_sharer_gives_one_final_total_and_sync_is_silent(): void
    {
        [$a] = $this->pair(1, 1);
        $this->svc->assignRoom($a, $this->room('DBL1'));
        $c = $this->book('2026-12-10', '2026-12-11', ['adults' => 1]);
        $this->svc->takeWarnings();
        $this->svc->share($c, $a->fresh());
        $this->assertSame([$this->text('adults', 2, 3, '10.12.2026')], $this->warnings());
        SyncContext::run('fidelio', fn () => $this->svc->update(Reservation::query()->findOrFail($c->id), ['adults' => 2]));
        $this->assertSame([], $this->warnings());
    }

    public function test_date_change_warns_only_for_new_common_nights(): void
    {
        [, $b] = $this->pair(2, 2, ['2026-12-11', '2026-12-13']);
        $this->assertSame([$this->text('adults', 2, 4, '11.12.2026')], $this->warnings());
        $b = $this->svc->changeDates($b, '2026-12-11', '2026-12-14');   // yeni gece ortak değil
        $this->assertSame([], $this->warnings());
        $b = $this->svc->changeDates($b, '2026-12-10', '2026-12-14');
        $this->assertSame([$this->text('adults', 2, 4, '10.12.2026')], $this->warnings());
        $this->assertSame('2026-12-10', $b->arrival_date->toDateString());
        $b = $this->svc->changeDates($b, '2026-12-11', '2026-12-12');   // kısalma
        $this->assertSame([], $this->warnings());
        $b = $this->svc->update($b, ['arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'manual_amount' => 900]);   // elle fiyatlı yol
        $this->assertSame([$this->text('adults', 2, 4, '10.12.2026')], $this->warnings());
        $this->assertSame('2026-12-10', $b->arrival_date->toDateString());
    }

    public function test_date_change_together_with_people_checks_all_nights_once(): void
    {
        [, $b] = $this->pair(1, 1, ['2026-12-11', '2026-12-13']);
        $this->svc->update($b, ['adults' => 2, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-13']);
        $this->assertSame([$this->text('adults', 2, 3, '10.12.2026, 11.12.2026')], $this->warnings());
    }

    public function test_confirming_a_waitlisted_sharer_warns_on_screen(): void
    {
        $a = $this->book('2026-12-10', '2026-12-12', ['adults' => 2]);
        $b = $this->book('2026-12-10', '2026-12-12', ['adults' => 1, 'status' => 'waitlist']);
        $this->svc->share($a, $b);
        $this->assertSame([], $this->warnings());   // bekleyen sayılmaz
        $this->svc->assignRoom($a->fresh(), $this->room('DBL1'));
        $this->assertSame([], $this->warnings());
        $this->assertNull($b->fresh()->room_id);
        $this->actingAs($this->user())->from("/reservations/{$b->id}")->followingRedirects()->post(route('reservations.confirm-waitlist', $b))
            ->assertOk()->assertSee($this->text('adults', 2, 3, '10.12.2026, 11.12.2026'));
        $this->assertSame('confirmed', $b->fresh()->status);
    }

    public function test_reinstating_a_cancelled_sharer_warns_with_the_sharers_room(): void
    {
        [$a, $b] = $this->pair(2, 1);
        $this->svc->assignRoom($a, $this->room('DBL1'));
        $this->svc->cancel($b->fresh(), $this->reason());
        $this->svc->takeWarnings();
        $small = $this->roomType('SGL', 1);   // iptaldeyken paylaşan başka tipteki odaya geçer
        DB::table('pms_room_types')->where('id', $small)->update(['max_adults' => 2, 'max_children' => 0, 'max_occupancy' => 2]);
        $this->svc->assignRoom($a->fresh(), $this->room('SGL1'), changeType: true);
        $this->assertSame([], $this->warnings());
        $this->actingAs($this->user())->from("/reservations/{$b->id}")->followingRedirects()->post(route('reservations.reinstate', $b))
            ->assertOk()->assertSee($this->text('adults', 2, 3, '10.12.2026, 11.12.2026', 'SGL'));
        $this->assertSame('confirmed', $b->fresh()->status);
        $this->assertNull($b->fresh()->room_id);
    }

    public function test_reinstating_a_fitting_sharer_and_sync_are_silent(): void
    {
        [, $b] = $this->pair(1, 1);
        $reason = $this->reason();
        $this->svc->cancel($b, $reason);
        $this->svc->reinstate($b->fresh());
        $this->assertSame([], $this->warnings());
        $this->svc->update($b->fresh(), ['adults' => 2]);
        $this->svc->cancel($b->fresh(), $reason);
        $this->svc->takeWarnings();
        SyncContext::run('fidelio', fn () => $this->svc->reinstate($b->fresh()));
        $this->assertSame([], $this->warnings());
    }

    public function test_undo_check_out_warns_when_the_returned_nights_exceed_the_capacity(): void
    {
        [$a, $b] = [$this->book('2026-12-01', '2026-12-04'), $this->book('2026-12-01', '2026-12-04', ['adults' => 1])];
        $this->svc->share($a, $b);
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());
        DB::table('pms_reservation_nights')->where('reservation_id', $a->id)->update(['status' => 'posted']);
        $this->svc->changeDates($b->fresh(), '2026-12-01', '2026-12-04');
        $this->businessDate('2026-12-02');
        DB::table('pms_reservation_nights')->where('reservation_id', $a->id)->where('stay_date', '>=', '2026-12-02')->update(['status' => 'expected']);
        $this->svc->checkOut($a->fresh());
        $this->svc->takeWarnings();
        $this->svc->undoCheckOut($a->fresh());
        $this->assertSame('in_house', $a->fresh()->status);   // uyarır, kaydeder
        $this->assertSame([$this->text('adults', 2, 3, '02.12.2026, 03.12.2026')], $this->warnings());

        DB::table('pms_room_types')->where('id', $this->type)->update(['max_adults' => 3]);
        $this->svc->checkOut($a->fresh());
        $this->svc->takeWarnings();
        $this->svc->undoCheckOut($a->fresh());
        $this->assertSame([], $this->warnings());
    }

    public function test_card_shows_the_warning(): void
    {
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-12')];
        $this->actingAs($this->user())->from("/reservations/{$a->id}")->followingRedirects()->post("/reservations/{$a->id}/share", ['partner' => $b->confirmation_number])
            ->assertOk()->assertSee($this->text('adults', 2, 4, '10.12.2026, 11.12.2026'));
        $this->assertNotNull($a->fresh()->share_group_id);
    }
}
