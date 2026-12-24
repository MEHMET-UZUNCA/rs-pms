<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/** Suite8 Options → Share with new reservation (Reservation Manual 8.9, s. 234). */
class ShareWithNewReservationTest extends ReservationFixtureTestCase
{
    private function guest(string $last = 'Yeni', string $first = 'Eş'): int
    {
        return (int) DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'last_name' => $last, 'first_name' => $first,
            'display_name' => "$last, $first", 'nationality_code' => 'TR']);
    }

    private function amounts(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', 'expected')->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    private function form(Reservation $r, array $x = []): array
    {
        return $x + ['members' => (string) $r->id, 'adults' => 0, 'share_master' => '0', 'last_name' => 'Yeni', 'first_name' => 'Eş'];
    }

    public function test_copy_shares_the_room_and_sells_no_second_room(): void
    {
        $this->book('2026-12-01', '2026-12-03');
        $a = $this->assign($this->book('2026-12-01', '2026-12-03', ['guarantee_type' => 'company', 'guest_comments' => 'özel', 'child_bands' => [1 => 1], 'extra_beds' => 1]), 'DBL1');
        DB::table('pms_reservations')->where('id', $a->id)->update(['credit_limit' => 500]);
        DB::table('pms_rooms')->where('number', 'DBL2')->update(['is_active' => false]);   // tip artık fazla satılmış: ek oda satılamaz
        $this->svc->changeDates($a->fresh(), '2026-12-01', '2026-12-03');
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, $a->arrival_date, $a->departure_date);
        $before = $this->inventory('2026-12-01');
        $this->assertSame([2, -1], [(int) $before->sold_definite, (int) $before->available]);

        $b = $this->svc->shareWithNew($a->fresh(), $profile = $this->guest(), 0);
        $a->refresh();
        $this->assertSame([(int) $a->id, (int) $a->id, null, null], [(int) $a->share_group_id, (int) $b->share_group_id, $a->share_role, $b->share_role]);
        $this->assertSame([$profile, (int) $a->room_id, (int) $a->room_type_id, (int) $a->rate_code_id, 'confirmed', 'company'],
            [(int) $b->profile_id, (int) $b->room_id, (int) $b->room_type_id, (int) $b->rate_code_id, $b->status, $b->guarantee_type]);
        $this->assertSame(['2026-12-01', '2026-12-03', 0], [$b->arrival_date->toDateString(), $b->departure_date->toDateString(), (int) $b->adults]);
        $this->assertSame([0.0, 0.0], $this->amounts($b));
        $this->assertSame([0, 0, null, null], [(int) $b->children, (int) $b->extra_beds, $b->guest_comments, $b->credit_limit]);
        $after = $this->inventory('2026-12-01');
        $this->assertSame([2, -1], [(int) $after->sold_definite, (int) $after->available]);

        $this->svc->changeShareRate($a, 'split');   // sonra bölüştürme bugünkü ekrandan
        $this->assertSame($this->amounts($a), $this->amounts($b));
        $this->assertGreaterThan(0, $this->amounts($b)[0]);
    }

    public function test_adults_price_the_copy_from_the_rate_code_and_capacity_warns(): void
    {
        $a = $this->book('2026-12-10', '2026-12-12', ['manual_amount' => 400]);
        $b = $this->svc->shareWithNew($a, $this->guest(), 2, true);
        $this->assertSame([1000.0, 1000.0], $this->amounts($b));   // elle fiyat kopyalanmaz
        $this->assertSame([400.0, 400.0], $this->amounts($a));
        $this->assertSame(['master', 'slave'], [$a->fresh()->share_role, $b->share_role]);
        $this->assertSame((int) $a->id, (int) DB::table('pms_routing_rules')->where('source_reservation_id', $b->id)->where('is_share', true)->value('target_reservation_id'));
        $this->assertContains(__('pms.share.capacity_adults', ['type' => 'DBL', 'allowed' => 3, 'given' => 4, 'dates' => '10.12.2026, 11.12.2026']), $this->svc->takeWarnings());
        $c = $this->svc->shareWithNew($b, $this->guest('Üçüncü'), 1);   // master / slave gruba slave katılır
        $this->assertSame(['master', 'slave', 'slave'], [$a->fresh()->share_role, $b->fresh()->share_role, $c->share_role]);
    }

    public function test_block_quota_counts_one_room(): void
    {
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'profile_id' => $this->guest('Firma'), 'code' => 'BLK', 'name' => 'Blok', 'status' => 'definite', 'start_date' => '2026-12-10',
            'end_date' => '2026-12-12', 'deducts_inventory' => true, 'rate_code_id' => $this->rate]);
        foreach (['2026-12-10', '2026-12-11'] as $d) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block, 'room_type_id' => $this->type, 'date' => $d, 'allotted' => 1, 'picked_up' => 0, 'released' => 0]);
        }
        $a = $this->book('2026-12-10', '2026-12-12', ['block_id' => $block]);
        $b = $this->svc->shareWithNew($a, $this->guest(), 0);
        $this->assertSame($block, (int) $b->block_id);
        $this->assertSame([1, 1], DB::table('pms_block_inventory')->where('block_id', $block)->orderBy('date')->pluck('picked_up')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1, 1], [(int) $this->inventory('2026-12-10')->sold_definite, (int) $this->inventory('2026-12-10')->available]);
    }

    public function test_in_house_original_gives_the_remaining_nights_and_the_audit_keeps_the_total(): void
    {
        $a = $this->checkIn($this->book('2026-12-01', '2026-12-04'), 'DBL1');
        $this->businessDate('2026-12-02');
        $b = $this->svc->shareWithNew($a->fresh(), $this->guest(), 0);
        $this->assertSame(['2026-12-02', 'confirmed', (int) $a->room_id ?: null], [$b->arrival_date->toDateString(), $b->status, (int) $b->room_id]);
        $this->svc->changeShareRate($a->fresh(), 'split');
        $this->svc->checkIn($b->fresh());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 03:00:00', 'Europe/Nicosia'));
        app(NightAuditService::class)->run($this->property);
        $this->assertEqualsWithDelta(1000.0, (float) DB::table('pms_postings')->whereDate('business_date', '2026-12-02')->sum('amount'), 0.001);
        $this->businessDate('2026-12-04');
        $this->assertRefused(fn () => $this->svc->shareWithNew($a->fresh(), $this->guest(), 0), 'no nights left');
    }

    public function test_waitlisted_day_use_and_closed_originals(): void
    {
        $w = $this->svc->shareWithNew($this->book('2026-12-10', '2026-12-11', ['status' => 'waitlist']), $this->guest(), 1);
        $this->assertSame(['waitlist', null], [$w->status, $w->room_id]);
        $day = $this->book('2026-12-10', '2026-12-10', ['is_day_use' => true]);
        $this->assertRefused(fn () => $this->svc->shareWithNew($day, $this->guest(), 1), 'day use');
        DB::table('pms_reservations')->where('id', $day->id)->update(['status' => 'cancelled']);
        $this->assertRefused(fn () => $this->svc->shareWithNew($day->fresh(), $this->guest(), 1), 'closed');
    }

    public function test_nothing_is_saved_when_a_step_fails(): void
    {
        $this->actingAs($this->user());
        $a = $this->assign($this->book('2026-12-10', '2026-12-12'), 'DBL1');
        $this->outage('DBL2', '2026-12-10', '2026-12-12');
        DB::table('pms_room_outages')->update(['room_id' => $a->room_id]);   // oda atama adımı reddedilir
        $count = fn () => [DB::table('pms_reservations')->count(), DB::table('pms_profiles')->count(), $a->fresh()->share_group_id];
        $before = $count();
        $this->post("/reservations/{$a->id}/share-new", $this->form($a))->assertSessionHas('error');
        $this->assertSame($before, $count());
    }

    public function test_screen_opens_from_card_and_navigator_and_double_click_makes_one_copy(): void
    {
        $this->actingAs($this->user());
        $a = $this->assign($this->book('2026-12-01', '2026-12-03'), 'DBL1');
        $url = "/reservations/{$a->id}/share-new";
        $this->get("/reservations/{$a->id}")->assertOk()->assertSee('data-share-new', false)->assertSee($url, false);
        $this->get('/reservations?f=upcoming')->assertOk()->assertSee('data-url-share-new="'.url($url).'"', false)->assertSee('data-action="shareNew"', false);
        $this->get($url)->assertOk()->assertSee('name="members" value="'.$a->id.'"', false)->assertSee(__('pms.share.new_master_q'))->assertSee('01.12.2026 – 03.12.2026');

        $this->post($url, $this->form($a, ['share_master' => '1']))->assertSessionHasNoErrors()->assertSessionHas('status');
        $b = Reservation::query()->where('share_group_id', $a->id)->where('id', '<>', $a->id)->sole();
        $this->assertSame(['slave', 'Yeni, Eş', 0], [$b->share_role, $b->profile->display_name, (int) $b->adults]);
        $this->post($url, $this->form($a, ['share_master' => '1']))->assertRedirect(route('reservations.edit', $b))->assertSessionHas('status');   // aynı form yeniden
        $this->assertSame([2, 1], [Reservation::query()->where('share_group_id', $a->id)->count(), DB::table('pms_profiles')->where('display_name', 'Yeni, Eş')->count()]);

        $this->post($url, $this->form($a, ['profile_id' => $this->guest('Başka')]))->assertSessionHas('error', __('pms.share.err_new_changed'));   // eski ekran
        $this->get($url)->assertOk()->assertSee('data-share-new-roles', false)->assertDontSee(__('pms.share.new_master_q'));
        $this->post($url, $this->form($a, ['adults' => 1, 'members' => $a->id.','.$b->id, 'profile_id' => $this->guest('Çocuk')]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(3, Reservation::query()->where('share_group_id', $a->id)->count());
    }

    public function test_duplicate_guest_is_offered_and_rights_are_checked(): void
    {
        $this->actingAs($this->user());
        $a = $this->book('2026-12-01', '2026-12-03');
        $url = "/reservations/{$a->id}/share-new";
        $known = $this->guest();
        DB::table('pms_profile_communications')->insert(['profile_id' => $known, 'type' => 'email', 'value' => 'es@example.test', 'value_normalized' => 'es@example.test', 'is_primary' => true]);
        $form = $this->form($a, ['email' => 'es@example.test']);
        $this->from($url)->followingRedirects()->post($url, $form)->assertOk()->assertSee('data-profile-duplicates', false);
        $this->assertSame(0, Reservation::query()->where('share_group_id', $a->id)->count());
        $this->post($url, $form + ['use_profile_id' => $known])->assertSessionHasNoErrors();
        $this->assertSame($known, (int) Reservation::query()->where('share_group_id', $a->id)->where('id', '<>', $a->id)->sole()->profile_id);

        $this->post($url, ['adults' => 21, 'members' => 'x'])->assertSessionHasErrors(['adults', 'members', 'last_name']);
        $this->actingAs($this->user('HKA'));
        $this->get($url)->assertForbidden();
        $this->post($url, $form)->assertForbidden();
    }
}
