<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Block;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Blok durumu kuralı (Suite8 Block Status: Can Start?, Change Status) ekranda yazar. */
class BlockStatusHintTest extends ReservationFixtureTestCase
{
    public function test_form_and_block_page_explain_the_status_rule(): void
    {
        $this->actingAs($this->user());
        foreach ([['TEN', 'tentative', true], ['DEF', 'definite', false]] as $i => [$code, $status, $start]) {
            DB::table('pms_block_statuses')->updateOrInsert(['property_id' => $this->property, 'code' => $code], ['name' => $code, 'reservation_status' => $status, 'can_start' => $start, 'is_active' => true, 'sort' => $i]);
        }
        DB::table('pms_block_statuses')->whereNotIn('code', ['TEN', 'DEF'])->delete();
        $this->get('/blocks/new')->assertOk()->assertSee('data-block-status-hint', false)->assertSee(__('pms.block.start_hint', ['codes' => 'DEF']));

        $member = $this->book('2026-12-01', '2026-12-03');
        $block = Block::create(['profile_id' => $member->profile_id, 'market_segment_id' => $member->market_segment_id, 'source_code_id' => $member->source_code_id,
            'property_id' => $this->property, 'code' => 'GRP', 'name' => 'Grup', 'type' => 'group', 'status' => 'tentative', 'block_status' => 'TEN',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'rate_code_id' => $this->rate]);
        DB::table('pms_reservations')->where('id', $member->id)->update(['block_id' => $block->id]);
        $this->get("/blocks/{$block->id}")->assertOk()->assertDontSee('data-block-still-tentative', false);
        DB::table('pms_reservations')->where('id', $member->id)->update(['status' => 'in_house']);
        $this->get("/blocks/{$block->id}")->assertOk()->assertSee('data-block-still-tentative', false)->assertSee('TEN');
        $this->get("/blocks/{$block->id}/edit")->assertOk()->assertDontSee(__('pms.block.start_hint', ['codes' => 'DEF']));
        DB::table('pms_blocks')->where('id', $block->id)->update(['status' => 'definite', 'block_status' => 'DEF']);
        $this->get("/blocks/{$block->id}")->assertOk()->assertDontSee('data-block-still-tentative', false);
    }
}
