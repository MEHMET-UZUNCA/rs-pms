<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Services\DepositService;
use Illuminate\Support\Facades\DB;

/** Gece kapanışında no-show: gelişi geçmiş rezervasyon, blok kotası, depozito talebi ve durum geçmişi. */
class NightAuditNoShowTest extends ReservationFixtureTestCase
{
    private function audit(): void
    {
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue'], null);
        app(NightAuditService::class)->run($this->property);
    }

    public function test_reservation_with_a_past_arrival_is_listed_and_becomes_no_show(): void
    {
        $r = $this->svc->create(['property_id' => $this->property, 'arrival_date' => '2026-11-28', 'departure_date' => '2026-12-04']
            + collect($this->book('2026-12-10', '2026-12-11')->getAttributes())->only(['profile_id', 'room_type_id', 'rate_code_id', 'adults', 'reservation_type_id', 'market_segment_id', 'source_code_id'])->all(),
            null, allowPast: true);
        $today = $this->book('2026-12-01', '2026-12-03');
        $user = $this->user();
        $this->actingAs($user)->get(route('night-audit.index'))->assertOk()->assertSee('data-past-arrival', false)->assertSee('28.11.2026')
            ->assertSee(__('pms.audit.past_arrival'));
        $this->assertSame([$r->id, $today->id], app(NightAuditService::class)->preview($this->property)['arrivals_pending']['items']->pluck('id')->all());

        $this->audit();
        $this->assertSame(['no_show', 'no_show'], [$r->fresh()->status, $today->fresh()->status]);
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));
        $this->assertSame(0, (int) $this->inventory('2026-12-02')->sold_definite);
    }

    public function test_no_show_returns_to_the_block_and_closes_the_deposit_request(): void
    {
        $r = $this->book('2026-12-01', '2026-12-04', ['status' => 'tentative']);
        $block = Block::query()->create(['property_id' => $this->property, 'profile_id' => $r->profile_id, 'code' => 'QA', 'name' => 'QA', 'type' => 'group', 'status' => 'definite', 'start_date' => '2026-12-01',
            'end_date' => '2026-12-04', 'rate_code_id' => $this->rate, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id]);
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block->id, 'room_type_id' => $this->type, 'date' => $d, 'allotted' => 2, 'picked_up' => 1, 'released' => 0]);
        }
        DB::table('pms_reservations')->where('id', $r->id)->update(['block_id' => $block->id]);
        app(DepositService::class)->request($r->fresh(), '2026-12-01', 500, 'TRY');
        $this->assertEquals(500, $r->fresh()->deposit_required);

        $this->audit();
        $r = $r->fresh();
        $this->assertSame('no_show', $r->status);
        $this->assertSame([0, 0, 0], DB::table('pms_block_inventory')->where('block_id', $block->id)->orderBy('date')->pluck('picked_up')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(['cancelled', 0.0], [DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->value('status'), (float) $r->deposit_required]);
        // eşitleme bunu elle değişiklik saymaz (kaynak night_audit); önceki durum doğru
        $log = DB::table('pms_reservation_status_logs')->where('reservation_id', $r->id)->where('to_status', 'no_show')->sole();
        $this->assertSame(['tentative', 'night_audit'], [$log->from_status, $log->source]);
    }

    /** İptal ve çıkışta da bekleyen talep (elle açılmış olan dahil) kapanır; kısmi ödenmiş talep ödenen kadarıyla. */
    public function test_cancel_closes_manual_deposit_requests(): void
    {
        $r = $this->book('2026-12-10', '2026-12-12');
        app(DepositService::class)->request($r->fresh(), '2026-12-05', 500, 'TRY');
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->svc->cancel($r->fresh(), $reason);
        $this->assertSame('cancelled', DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->value('status'));
    }
}
