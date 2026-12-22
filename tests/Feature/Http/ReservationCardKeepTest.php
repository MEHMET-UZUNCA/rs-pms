<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Kart kaydı, kullanıcının değiştirmediği çocuk yaş bantlarını korur; pazar segmenti gelmemiş gecelere geçer. */
class ReservationCardKeepTest extends ReservationFixtureTestCase
{
    public function test_child_age_bands_survive_an_unrelated_card_save(): void
    {
        DB::table('pms_rate_amounts')->update(['child_band_1' => 0, 'child_band_2' => 300]);
        $r = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [2 => 1]]);
        $this->assertEquals(2600, $r->fresh()->total_room_amount);
        $user = $this->user();
        $bands = fn () => [(int) $r->fresh()->child_band_1, (int) $r->fresh()->child_band_2];

        $this->actingAs($user)->put(route('reservations.update', $r), $this->cardPayload($r->fresh(), ['guest_comments' => 'x', 'departure_date' => '08.12.2026']))->assertSessionHasNoErrors();
        $this->assertSame([0, 1], $bands());
        $this->assertEquals(3900, $r->fresh()->total_room_amount);

        // çocuk sayısı kartta değişirse yaş bilinmez: hepsi 1. bant (eskisi gibi)
        $this->actingAs($user)->put(route('reservations.update', $r), $this->cardPayload($r->fresh(), ['children' => 2]))->assertSessionHasNoErrors();
        $this->assertSame([2, 0], $bands());
    }

    public function test_market_segment_change_reaches_the_expected_nights(): void
    {
        $r = $this->book('2026-12-05', '2026-12-08');
        $first = (int) $r->market_segment_id;
        $new = DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'ZZ', 'name' => 'ZZ']);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '2026-12-05')->update(['status' => 'posted']);
        $this->svc->update($r->fresh(), ['market_segment_id' => $new]);
        $this->assertSame([$first, $new, $new], DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('market_segment_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEquals(3000, $r->fresh()->total_room_amount);   // fiyat değişmez
    }
}
