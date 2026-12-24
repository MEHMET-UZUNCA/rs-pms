<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** QA (bi): kayıttan sonra eklenen fiyat kısıtlaması yalnız tarih, fiyat kodu ya da oda tipi değişince denetlenir. */
class RestrictionAddedLaterTest extends ReservationFixtureTestCase
{
    private function restricted(array $extra = []): Reservation
    {
        $r = $this->book('2026-12-10', '2026-12-12', $extra);
        DB::table('pms_rate_restrictions')->insert(['property_id' => $this->property, 'date' => '2026-12-10', 'is_closed' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $r->fresh();
    }

    private function firm(string $type): int
    {
        return DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => $type, 'last_name' => 'Firma', 'display_name' => 'Firma '.$type, 'status' => 'active']);
    }

    public function test_room_note_persons_and_firm_are_saved_without_a_restriction_check(): void
    {
        $r = $this->restricted();
        $clerk = $this->user('FOA');
        $url = "/reservations/{$r->id}";
        $steps = ['oda' => ['room_id' => DB::table('pms_rooms')->where('room_type_id', $this->type)->value('id')], 'not' => ['guest_comments' => 'Geç gelecek', 'internal_notes' => 'x'],
            'kişi' => ['adults' => 1], 'firma' => ['company_profile_id' => $this->firm('company')], 'acenta' => ['agent_profile_id' => $this->firm('travel_agent')]];
        $payload = [];
        foreach ($steps as $name => $change) {
            $payload = $change + $payload;
            $this->actingAs($clerk)->put($url, $this->cardPayload($r->fresh(), $payload))->assertSessionHasNoErrors();
            foreach ($change as $field => $value) {
                $this->assertEquals($value, $r->fresh()->{$field}, $name);
            }
        }
    }

    public function test_date_rate_and_room_type_changes_are_still_checked(): void
    {
        $r = $this->restricted();
        $clerk = $this->user('FOA');
        $other = $this->roomType('SUI', 1);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $other, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 800, 'price_2' => 1000]);
        foreach ([['departure_date' => '13.12.2026'], ['room_type_id' => $other], ['rate_code_id' => $this->otherRate()]] as $change) {
            $this->actingAs($clerk)->put("/reservations/{$r->id}", $this->cardPayload($r->fresh(), $change))
                ->assertSessionHasErrors('reservation')->assertSessionHas('rate_rule', true);
        }
        $this->assertSame('2026-12-12', $r->fresh()->departure_date->toDateString());
    }

    private function otherRate(): int
    {
        $id = $this->rateCode('ADV2');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $id, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 800, 'price_2' => 1000]);

        return $id;
    }
}
