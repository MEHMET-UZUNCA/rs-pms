<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/** Suite8 (Reservation Manual 8.9, s. 233–243): Independent ve Master / Slave paylaşım. */
class ShareMasterSlaveTest extends ReservationFixtureTestCase
{
    private function pair(bool $master = true): array
    {
        [$a, $b] = [$this->book('2026-12-01', '2026-12-03'), $this->book('2026-12-01', '2026-12-03', ['adults' => 1])];
        $this->svc->share($a, $b, master: $master);

        return [$a->fresh(), $b->fresh()];
    }

    /** @return list<int> etkin otomatik talimatlar: kaynak => hedef */
    private function rules(): array
    {
        return DB::table('pms_routing_rules')->where('is_share', true)->where('is_active', true)->orderBy('source_reservation_id')->pluck('target_reservation_id', 'source_reservation_id')
            ->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<?string> */
    private function roles(Reservation ...$all): array
    {
        return array_map(fn ($r) => $r->fresh()->share_role, $all);
    }

    private function dates(Reservation $r): array
    {
        $r = $r->fresh();

        return [$r->arrival_date->format('d'), $r->departure_date->format('d')];
    }

    private function charge(Reservation $r): int
    {
        $folio = app(FolioService::class)->window($r->fresh(), 1);

        return (int) app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code('110')), 50.0)->folio->reservation_id;
    }

    public function test_independent_is_the_default_and_nothing_is_shared(): void
    {
        [$a, $b] = $this->pair(false);
        $this->assertSame([null, null], $this->roles($a, $b));
        $this->assertSame([], $this->rules());
        $this->svc->changeDates($a, '2026-12-01', '2026-12-04');
        $this->assertSame(['01', '03'], $this->dates($b));
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());
        $this->assertSame((int) $b->id, $this->charge($b));
    }

    public function test_slave_charges_go_to_the_master_including_the_night_audit(): void
    {
        [$a, $b] = $this->pair();
        $this->assertSame(['master', 'slave'], $this->roles($a, $b));
        $this->assertSame([$b->id => (int) $a->id], $this->rules());
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());
        $this->assertSame((int) $a->id, $this->charge($b));
        app(NightAuditService::class)->run($this->property);
        $sum = fn (Reservation $r) => (float) DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r->id)->sum('p.amount');
        $this->assertSame([1850.0, 0.0], [$sum($a), $sum($b)]);   // 1000 + 800 oda, 50 ekstra
        // elle girilmiş talimat otomatik talimattan önce gelir
        DB::table('pms_routing_rules')->insert(['property_id' => $this->property, 'source_reservation_id' => $b->id, 'target_type' => 'window', 'target_window' => 2,
            'transaction_code_id' => $this->code('110'), 'is_active' => true]);
        $this->assertSame((int) $b->id, $this->charge($b));
    }

    public function test_date_changes_apply_to_all_sharers(): void
    {
        [$a, $b] = $this->pair();
        $this->svc->changeDates($a, '2026-12-02', '2026-12-05');
        $this->assertSame([['02', '05'], ['02', '05']], [$this->dates($a), $this->dates($b)]);
        $this->svc->update($b->fresh(), ['departure_date' => '2026-12-04', 'manual_amount' => 700]);   // slave'den ve elle fiyatlı yoldan
        $this->assertSame([['02', '04'], ['02', '04']], [$this->dates($a), $this->dates($b)]);
        $this->assertCount(2, array_filter($this->nights($a), fn ($s) => $s === 'expected'));
        $this->assertEquals(2000.0, (float) $a->fresh()->total_room_amount);   // fiyatı kendi kodundan sürer
        SyncContext::run('fidelio', fn () => $this->svc->changeDates($a->fresh(), '2026-12-02', '2026-12-03'));
        $this->assertSame(['02', '04'], $this->dates($b));   // eşitleme her kaydı ayrı gönderir
    }

    public function test_night_audit_extension_does_not_touch_the_other_departure(): void
    {
        [$a, $b] = $this->pair();
        $this->svc->changeShareRole($a, false);
        $this->svc->changeDates($b, '2026-12-01', '2026-12-05');
        $this->svc->changeShareRole($a->fresh(), true);
        $this->svc->changeDates($a->fresh(), '2026-12-01', '2026-12-04', shareDates: false);
        $this->assertSame(['01', '05'], $this->dates($b));
    }

    public function test_type_can_be_changed_both_ways(): void
    {
        [$a, $b] = $this->pair(false);
        $this->actingAs($this->user());
        $this->get("/reservations/{$a->id}")->assertOk()->assertSee('data-share-role="independent"', false)->assertSee('data-share-master', false);
        $this->post("/reservations/{$b->id}/share-role", ['share_role' => 'master'])->assertSessionHas('status', __('pms.share.role_saved.master'));
        $this->assertSame(['slave', 'master'], $this->roles($a, $b));
        $this->assertSame([$a->id => (int) $b->id], $this->rules());
        $this->get("/reservations/{$a->id}")->assertOk()->assertSee('data-share-role="slave"', false)->assertSee(__('pms.share.routing_all'));
        $this->post("/reservations/{$a->id}/share-role", ['share_role' => 'master'])->assertSessionHas('status');   // slave → master
        $this->assertSame(['master', 'slave'], $this->roles($a, $b));
        $this->assertSame([$b->id => (int) $a->id], $this->rules());
        $this->post("/reservations/{$b->id}/share-role", ['share_role' => 'independent'])->assertSessionHas('status');
        $this->assertSame([[null, null], []], [$this->roles($a, $b), $this->rules()]);
        $this->post("/reservations/{$b->id}/share-role", ['share_role' => 'x'])->assertSessionHasErrors('share_role');
        $this->svc->unshare($b->fresh());
        $this->post("/reservations/{$b->id}/share-role", ['share_role' => 'master'])->assertSessionHas('error');
    }

    public function test_third_sharer_becomes_a_slave_and_leaving_ends_the_roles(): void
    {
        $room = (array) DB::table('pms_rooms')->where('number', 'DBL2')->first();
        DB::table('pms_rooms')->insert(['id' => null, 'number' => 'DBL3'] + $room);
        [$a, $b] = $this->pair();
        $c = $this->book('2026-12-01', '2026-12-03', ['adults' => 1]);
        $this->svc->share($c, $b);
        $this->assertSame(['master', 'slave', 'slave'], $this->roles($a, $b, $c));
        $this->svc->unshare($c->fresh());
        $this->assertSame(['master', 'slave', null], $this->roles($a, $b, $c));
        $this->assertSame([$b->id => (int) $a->id], $this->rules());
        $this->svc->unshare($a->fresh());
        $this->assertSame([[null, null], []], [$this->roles($a, $b), $this->rules()]);
    }

    public function test_routing_stops_when_the_importer_dissolves_the_group(): void
    {
        [$a, $b] = $this->pair();
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());
        DB::table('pms_reservations')->where('id', $b->id)->update(['share_group_id' => null]);
        $this->assertSame((int) $b->id, $this->charge($b));
    }

    public function test_check_in_asks_for_the_other_sharers(): void
    {
        $this->actingAs($this->user());
        [$a, $b] = [$this->book('2026-12-01', '2026-12-03'), $this->book('2026-12-01', '2026-12-03', ['adults' => 1])];
        $this->post("/reservations/{$a->id}/share", ['partner' => $b->confirmation_number, 'share_master' => '1'])->assertSessionHas('status');
        $this->assertSame(['master', 'slave'], $this->roles($a, $b));
        $this->assign($a, 'DBL1');
        $this->from('/reservations')->followingRedirects()->post("/reservations/{$a->id}/check-in")->assertOk()->assertSee('data-share-check-in', false)
            ->assertSee(route('reservations.check-in', $b), false);
        $this->assertSame('confirmed', $b->fresh()->status);   // girişler ayrı
        $this->from('/reservations')->followingRedirects()->post("/reservations/{$b->id}/check-in")->assertOk()->assertDontSee('data-share-check-in', false);
        $this->assertSame('in_house', $b->fresh()->status);
    }
}
