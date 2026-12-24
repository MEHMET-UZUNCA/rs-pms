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
        $this->svc->cancel($a, (int) DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'CXX', 'name' => 'İptal', 'is_active' => true]));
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

    public function test_card_shows_the_warning(): void
    {
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-12')];
        $this->actingAs($this->user())->from("/reservations/{$a->id}")->followingRedirects()->post("/reservations/{$a->id}/share", ['partner' => $b->confirmation_number])
            ->assertOk()->assertSee($this->text('adults', 2, 4, '10.12.2026, 11.12.2026'));
        $this->assertNotNull($a->fresh()->share_group_id);
    }
}
