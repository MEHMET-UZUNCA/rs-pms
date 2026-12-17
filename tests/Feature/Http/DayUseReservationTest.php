<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** EKSIK-105: günübirlik (Suite8 day use) rezervasyon ekrandan açılır ve düzenlenir; giriş = çıkış, tek "gece" fiyatı. */
class DayUseReservationTest extends DomainTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->flatRate('BAR', 1500, '2026-12-01', '2026-12-31');
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'last_name' => 'Gunubirlik', 'first_name' => 'Test', 'arrival_date' => '10.12.2026', 'departure_date' => '10.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YSU'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'),
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ];
    }

    public function test_day_use_from_card(): void
    {
        $this->actingAs($this->admin)->get('/reservations/new')->assertOk()->assertSee('data-day-use', false);
        // Günübirlik işaretsiz aynı gün reddedilir
        $this->actingAs($this->admin)->post('/reservations', $this->payload())->assertSessionHasErrors('departure_date');

        // İşaretli: çıkış girişe eşitlenir (farklı girilse de), tek gece fiyat kodundan
        $this->actingAs($this->admin)->post('/reservations', $this->payload(['is_day_use' => 1, 'departure_date' => '12.12.2026']))->assertSessionHasNoErrors();
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Gunubirlik'))->firstOrFail();
        $this->assertTrue((bool) $r->is_day_use);
        $this->assertSame(['2026-12-10', '2026-12-10', 0], [$r->arrival_date->toDateString(), $r->departure_date->toDateString(), (int) $r->nights]);
        $nights = $r->nightRows()->get();
        $this->assertSame(['2026-12-10'], $nights->map(fn ($n) => $n->stay_date->toDateString())->all());
        $this->assertGreaterThan(0, (float) $nights->first()->amount);
        $this->actingAs($this->admin)->get("/reservations/{$r->id}")->assertOk()->assertSee('data-day-use', false);

        // Elle fiyat ve tarih değişikliği kartta
        $this->actingAs($this->admin)->put("/reservations/{$r->id}", $this->payload(['is_day_use' => 1, 'arrival_date' => '11.12.2026', 'departure_date' => '11.12.2026',
            'manual_amount' => '500', 'manual_reason_code_id' => $this->rateReason(), 'profile_id' => $r->profile_id]))->assertSessionHasNoErrors();
        $r->refresh();
        $this->assertSame(['2026-12-11', '2026-12-11'], [$r->arrival_date->toDateString(), $r->departure_date->toDateString()]);
        $this->assertSame([500.0], $r->activeNights()->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->actingAs($this->admin)->put("/reservations/{$r->id}", $this->payload(['is_day_use' => 1, 'arrival_date' => '12.12.2026', 'departure_date' => '12.12.2026',
            'profile_id' => $r->profile_id]))->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-12'], $r->activeNights()->get()->map(fn ($n) => $n->stay_date->toDateString())->all());

        // Günübirlik gece satışından düşmez (envanter)
        $this->assertSame(0, (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->id('pms_room_types', 'YSU'))->where('date', '2026-12-12')->value('sold_definite'));
    }
}
