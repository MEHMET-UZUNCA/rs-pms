<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Kesin blok, oda tipinin satılabilir odasını aşarsa amir onayı (gerekçe) ister; opsiyon blok yalnız uyarır. */
class BlockCapacityTest extends ReservationFixtureTestCase
{
    private const REASON = 'Genel müdür onayı';

    private function payload(array $x = []): array
    {
        $id = fn (string $table) => (int) DB::table($table)->where('property_id', $this->property)->value('id');
        $agent = DB::table('pms_profiles')->where('type', 'travel_agent')->value('id')
            ?? DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'display_name' => 'Tur']);

        return $x + ['code' => 'KONGRE', 'name' => 'Kongre', 'type' => 'group', 'block_status' => 'TEN', 'profile_id' => $agent, 'start_date' => '10.12.2026', 'end_date' => '12.12.2026',
            'rate_code_id' => $this->rate, 'market_segment_id' => $id('pms_market_segments'), 'source_code_id' => $id('pms_source_codes'), 'rooms' => [$this->type => 2]];
    }

    private function tentative(int $rooms): Block
    {
        $this->post('/blocks', $this->payload(['rooms' => [$this->type => $rooms]]))->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Block::query()->where('code', 'KONGRE')->firstOrFail();
    }

    private function audits(): int
    {
        return DB::table('pms_audit_logs')->where('auditable_type', 'block')->where('action', 'overbooking_approved')->count();
    }

    public function test_tentative_warns_and_definite_needs_a_reasoned_approval(): void
    {
        $this->actingAs($this->user());
        $block = $this->tentative(3);   // 2 oda var
        $this->assertStringContainsString('10.12.2026 DBL', implode(' ', session('warning')));
        $this->assertStringContainsString('requested 3, available 2', implode(' ', session('warning')));

        $url = "/blocks/{$block->id}";
        $def = $this->payload(['block_status' => 'DEF', 'rooms' => [$this->type => 3]]);
        $this->from("$url/edit")->put($url, $def)->assertRedirect("$url/edit")->assertSessionHas('error');
        $this->assertStringContainsString('10.12.2026 DBL: requested 3, available 2', session('error'));
        $this->assertSame(['tentative', 0], [$block->fresh()->status, $this->audits()]);
        $this->get("$url/edit")->assertOk()->assertSee('name="overbook_reason"', false);

        $this->put($url, $def + ['overbook_reason' => self::REASON])->assertSessionMissing('error');
        $this->assertSame(['definite', 1], [$block->fresh()->status, $this->audits()]);
        $log = DB::table('pms_audit_logs')->where('action', 'overbooking_approved')->first();
        $this->assertSame(self::REASON, $log->note);
        $this->assertSame(['date' => '2026-12-10', 'type' => 'DBL', 'requested' => 3, 'available' => 2], json_decode($log->new_values, true)['nights'][0]);

        // Aşımı artırmayan kayıt yeniden onay istemez
        $this->put($url, ['name' => 'Kongre 2'] + $def)->assertSessionMissing('error');
        $this->assertSame(['Kongre 2', 1], [$block->fresh()->name, $this->audits()]);

        // Onaylanmış bloktan alım: oda blokta zaten düşülmüş, ikinci kez overbooking sayılmaz
        $this->post("$url/reservations", ['room_type_id' => $this->type, 'count' => 3, 'adults' => 2, 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026',
            'reservation_type_id' => DB::table('pms_reservation_types')->where('code', 'GTD')->value('id')])->assertSessionMissing('error');
        $this->assertSame(3, Reservation::query()->where('block_id', $block->id)->count());
    }

    public function test_new_definite_block_is_checked(): void
    {
        DB::table('pms_block_statuses')->where('code', 'DEF')->update(['can_start' => true]);   // otel ayarı: blok doğrudan kesin açılabilir
        $this->actingAs($this->user());
        $def = $this->payload(['block_status' => 'DEF', 'rooms' => [$this->type => 3]]);
        $this->from('/blocks/new')->post('/blocks', $def)->assertRedirect('/blocks/new')->assertSessionHas('error');
        $this->assertSame(0, Block::query()->count());
        $this->post('/blocks', $def + ['overbook_reason' => self::REASON])->assertSessionMissing('error');
        $this->assertSame([1, 1], [Block::query()->where('status', 'definite')->count(), $this->audits()]);
    }

    public function test_user_without_overbooking_permission_is_refused(): void
    {
        $this->actingAs($this->user());
        $block = $this->tentative(3);
        $clerk = $this->user('FOA');   // rezervasyon düzenler, overbooking yetkisi yok
        $this->actingAs($clerk)->put("/blocks/{$block->id}", $this->payload(['block_status' => 'DEF', 'rooms' => [$this->type => 3], 'overbook_reason' => 'ben']))->assertSessionHas('error');
        $this->assertStringContainsString('10.12.2026 DBL: requested 3, available 2', session('error'));
        $this->assertStringContainsString('Only a supervisor', session('error'));
        $this->assertSame(['tentative', 0], [$block->fresh()->status, $this->audits()]);
        $this->get("/blocks/{$block->id}/edit")->assertOk()->assertDontSee('name="overbook_reason"', false);
    }

    public function test_grid_edit_outage_sales_and_overbooking_limit(): void
    {
        $this->actingAs($this->user());
        $block = $this->tentative(1);
        $this->put("/blocks/{$block->id}", $this->payload(['block_status' => 'DEF', 'rooms' => [$this->type => 1]]))->assertSessionMissing('error');
        $grid = fn (int $n, array $x = []) => $this->put("/blocks/{$block->id}/inventory", $x + ['q' => [$this->type => ['2026-12-11' => $n]]]);
        $allotted = fn () => (int) DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '2026-12-11')->value('allotted');

        $this->outage('DBL2', '2026-12-11', '2026-12-12');   // satılabilir 1
        $grid(2)->assertSessionHas('error');
        $this->assertStringContainsString('11.12.2026 DBL: requested 2, available 1', session('error'));
        $this->assertSame(1, $allotted());
        $this->get("/blocks/{$block->id}")->assertOk()->assertSee('name="overbook_reason"', false)->assertSee('name="q['.$this->type.'][2026-12-11]" value="2"', false);
        DB::table('pms_overbooking_limits')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'date' => '2026-12-11', 'limit' => 1]);
        $grid(2)->assertSessionMissing('error');   // overbooking sınırı içinde
        $this->assertSame([2, 0], [$allotted(), $this->audits()]);
        $grid(3, ['overbook_reason' => self::REASON])->assertSessionMissing('error');
        $this->assertSame([3, 1], [$allotted(), $this->audits()]);
        $grid(2)->assertSessionMissing('error');   // azaltma onaysız
    }

    public function test_sold_rooms_count_and_definite_block_extension_is_checked(): void
    {
        $this->actingAs($this->user());
        $this->book('2026-12-12', '2026-12-13');
        $block = $this->tentative(2);
        $this->put("/blocks/{$block->id}", $this->payload(['block_status' => 'DEF']))->assertSessionMissing('error');
        $this->put("/blocks/{$block->id}", $this->payload(['block_status' => 'DEF', 'end_date' => '13.12.2026']))->assertSessionHas('error');
        $this->assertStringContainsString('12.12.2026 DBL: requested 2, available 1', session('error'));
        $this->assertStringNotContainsString('10.12.2026', session('error'));
    }
}
