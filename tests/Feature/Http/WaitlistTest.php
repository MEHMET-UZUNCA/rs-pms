<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-123: bekleme listesi rezervasyonu (envanter düşmez, oda yok) ve müsaitlik denetimiyle kesinleştirme. */
class WaitlistTest extends DomainTestCase
{
    private User $user;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->type = $this->roomType('WLT', 1);
        $this->flatRate('BAR', 1500, '2026-12-01', '2026-12-31');
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function book(string $name, array $extra = [])
    {
        return $this->actingAs($this->user)->post('/reservations', $extra + [
            'last_name' => $name, 'first_name' => 'Test', 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->type, 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ]);
    }

    private function res(string $name): Reservation
    {
        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $name))->sole();
    }

    private function available(): int
    {
        return (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', '2026-12-10')->value('available');
    }

    public function test_waitlist_takes_no_inventory_and_confirms_when_space_opens(): void
    {
        $this->actingAs($this->user)->get('/reservations/new')->assertSee('data-waitlist', false);
        $this->book('Dolu')->assertSessionHasNoErrors();
        $this->assertSame(0, $this->available());
        $this->book('Bekleyen')->assertSessionHasErrors('reservation');          // tek oda dolu: kesin rezervasyon alınmaz
        $room = DB::table('pms_rooms')->where('room_type_id', $this->type)->value('id');
        $this->book('Bekleyen', ['waitlist' => '1', 'room_id' => $room])->assertSessionHasErrors('reservation');   // bekleme listesine oda verilmez
        $this->book('Bekleyen', ['waitlist' => '1'])->assertSessionHasNoErrors();
        $wait = $this->res('Bekleyen');
        $this->assertSame(['waitlist', 0], [$wait->status, $this->available()]);   // envanter düşmez

        // Yer yok: kesinleştirme reddedilir (yetkiliye "yine de" önerilir)
        $this->actingAs($this->user)->get('/reservations?status=waitlist')->assertSee('data-url-confirm-waitlist', false);
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('error')->assertSessionHas('overbook_retry');
        $this->assertSame('waitlist', $wait->fresh()->status);

        // Yer açılınca kesinleşir ve envanter düşer
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post('/reservations/'.$this->res('Dolu')->id.'/cancel', ['reason_code_id' => $reason])->assertSessionHas('status');
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('status');
        $this->assertSame(['confirmed', 0], [$wait->fresh()->status, $this->available()]);
        $this->assertTrue(DB::table('pms_reservation_status_logs')->where('reservation_id', $wait->id)->where('from_status', 'waitlist')->where('to_status', 'confirmed')->exists());
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('error');   // artık bekleme listesinde değil
    }
}
