<?php

namespace Tests\Feature\Api;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Web rezervasyonu: misafir profili, tekil web numarası, ceza hatası ve oda tipi kuralı. */
class WebReservationRulesTest extends ReservationFixtureTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('pms:api-client', ['name' => 'Web']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);
        $this->token = $m[1];
        ReservationOptions::save($this->property, ['web_reservation_type' => 'GTD', 'web_market' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('code'),
            'web_source' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('code')], null);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['is_public' => true]);
        DB::table('pms_room_types')->where('id', $this->type)->update(['is_bookable_online' => true]);
    }

    private function send(string $ref, array $guest, array $x = [])
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/api/v1/reservations', $x + ['external_reference' => $ref, 'arrival' => '2026-12-10',
            'departure' => '2026-12-12', 'adults' => 2, 'room_type' => 'DBL', 'rate_code' => 'ADV', 'guest' => $guest + ['email' => 'aile@example.com']]);
    }

    private function profileOf($response): object
    {
        return Reservation::query()->where('confirmation_number', $response->assertCreated()->json('data.confirmation_number'))->firstOrFail()->profile;
    }

    public function test_guest_is_not_stored_under_another_person_with_the_same_email(): void
    {
        $type = $this->type;
        DB::table('pms_rooms')->insert(array_map(fn ($i) => ['property_id' => $this->property, 'room_type_id' => $type, 'number' => 'DBLX'.$i], [1, 2, 3, 4]));
        $john = $this->profileOf($this->send('E1', ['last_name' => 'Işık', 'first_name' => 'John']));
        $mary = $this->profileOf($res = $this->send('E2', ['last_name' => 'Jones', 'first_name' => 'Mary']));
        $this->assertSame('Jones, Mary', $mary->display_name);
        $this->assertNotSame($john->id, $mary->id);
        $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/api/v1/reservations/'.$res->json('data.confirmation_number').'?last_name=Jones')->assertOk();
        // Aynı soyad (harf / aksan farkı yok): aynı profil
        $this->assertSame($john->id, $this->profileOf($this->send('E3', ['last_name' => 'IŞIK', 'first_name' => 'John']))->id);
        // Silinmiş profil kullanılmaz
        DB::table('pms_profiles')->where('id', $mary->id)->update(['deleted_at' => now()]);
        $this->assertNotSame($mary->id, $this->profileOf($this->send('E4', ['last_name' => 'Jones', 'first_name' => 'Mary']))->id);
    }

    public function test_web_reference_is_unique_in_the_database(): void
    {
        $no = $this->send('W-1', ['last_name' => 'Weber'])->assertCreated()->json('data.confirmation_number');
        $r = Reservation::query()->where('confirmation_number', $no)->firstOrFail();
        $this->assertSame('WEB:W-1', $r->web_reference);
        $this->send('W-1', ['last_name' => 'Weber'])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('data.confirmation_number', $no);
        $this->book('2026-12-14', '2026-12-15', ['external_reference' => 'CRS1']);
        $this->book('2026-12-15', '2026-12-16', ['external_reference' => 'CRS1']);   // eski PMS'in CRS numarası yinelenebilir
        $this->expectException(UniqueConstraintViolationException::class);
        $this->book('2026-12-14', '2026-12-15', ['web_reference' => 'WEB:W-1']);
    }

    /** Göç eski yinelenenlerle çalışır: numarayı kapanmamış olan alır, diğeri kalır. */
    public function test_migration_copes_with_existing_duplicates(): void
    {
        $migration = require database_path('migrations/2026_12_28_140000_reservation_web_reference.php');
        $a = $this->book('2026-12-10', '2026-12-11', ['external_reference' => 'WEB:D1', 'status' => 'cancelled']);
        $b = $this->book('2026-12-12', '2026-12-13', ['external_reference' => 'WEB:D1']);
        $c = $this->book('2026-12-14', '2026-12-15', ['external_reference' => 'WEB:d1']);
        $crs = $this->book('2026-12-16', '2026-12-17', ['external_reference' => 'CRS1']);
        $migration->down();
        $migration->up();
        $this->assertSame([null, 'WEB:D1', null, null], array_map(fn ($r) => $r->fresh()->web_reference, [$a, $b, $c, $crs]));
        $this->send('D1', ['last_name' => 'Weber'])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('data.confirmation_number', $b->confirmation_number);
    }

    public function test_cancellation_answers_409_when_the_penalty_cannot_be_posted(): void
    {
        $no = $this->send('W-9', ['last_name' => 'Weber'])->assertCreated()->json('data.confirmation_number');
        $this->mock(CancellationPenaltyService::class, function ($m) {
            $m->shouldReceive('penalty')->andReturn(['amount' => 100, 'currency' => 'TRY']);
            $m->shouldReceive('post')->andThrow(new PostingException('Ceza kodu yok'));
        });
        $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson("/api/v1/reservations/{$no}/cancel", ['last_name' => 'Weber'])
            ->assertStatus(409)->assertJson(['error' => 'rejected', 'message' => 'Ceza kodu yok']);
        $this->assertSame('confirmed', Reservation::query()->where('confirmation_number', $no)->value('status'));
    }

    public function test_room_type_rule_is_the_same_as_in_availability(): void
    {
        $guest = ['last_name' => 'Weber'];
        $types = fn (int $adults) => collect($this->withHeader('Authorization', 'Bearer '.$this->token)
            ->getJson("/api/v1/availability?arrival=2026-12-10&departure=2026-12-12&adults={$adults}")->assertOk()->json('data'))->pluck('room_type')->all();
        DB::table('pms_rate_amounts')->update(['price_3' => 1200, 'price_4' => 1300]);
        $this->assertSame([['DBL'], []], [$types(3), $types(4)]);   // en çok 3 yetişkin (toplam 5 kişi)
        $this->send('R1', $guest, ['adults' => 4])->assertStatus(422);
        foreach (['is_active' => false, 'is_pseudo' => true] as $column => $value) {
            DB::table('pms_room_types')->where('id', $this->type)->update([$column => $value]);
            $this->assertSame([], $types(2));
            $this->send('R2', $guest)->assertStatus(422);
            DB::table('pms_room_types')->where('id', $this->type)->update([$column => ! $value]);
        }
        $this->send('R3', $guest, ['adults' => 3])->assertCreated();
    }
}
