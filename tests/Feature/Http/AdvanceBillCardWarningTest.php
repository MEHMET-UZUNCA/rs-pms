<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Ön faturalı gecelerin tutarı kişi sayısı değişince değişmez; kart kaydı bunu uyarıyla söyler. */
class AdvanceBillCardWarningTest extends DomainTestCase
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
            'last_name' => 'Onfatura', 'first_name' => 'Test', 'arrival_date' => '01.12.2026', 'departure_date' => '04.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YSU'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'),
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ];
    }

    public function test_person_change_after_advance_bill_warns(): void
    {
        $this->actingAs($this->admin)->post('/reservations', $this->payload())->assertSessionHasNoErrors();
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Onfatura'))->firstOrFail();
        $svc = app(ReservationService::class);
        $free = app(ReservationExtrasService::class)->matchingRooms($this->property, $r->room_type_id, '2026-12-01', '2026-12-04', [])->pluck('number')->all();
        $room = Room::query()->where('property_id', $this->property)->whereIn('number', $free)->where('fo_status', 'vacant')->orderBy('number')->firstOrFail();
        DB::table('pms_rooms')->where('id', $room->id)->update(['hk_status' => 'clean']);
        $svc->assignRoom($r->fresh(), $room->fresh());
        $svc->checkIn($r->fresh());
        // düşük (c): folyo ekranındaki Ön fatura düğmesi satır kaydırır (kesilmez)
        $this->actingAs($this->admin)->get("/folios/reservations/{$r->id}")->assertOk()
            ->assertSee('class="btn btn-side w-full !h-auto min-h-8 py-1 !whitespace-normal text-left leading-tight" data-advance-bill-button', false);
        app(AdvanceBillService::class)->post($r->fresh());
        $amounts = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $before = $amounts();

        // Fiyatı etkilemeyen kayıt: uyarı yok
        $this->actingAs($this->admin)->put("/reservations/{$r->id}", $this->payload(['profile_id' => $r->profile_id, 'room_id' => $room->id]))
            ->assertSessionHasNoErrors();
        $this->assertStringNotContainsString(__('pms.adv.price_unchanged', ['n' => 3]), (string) session('status'));

        // Kişi sayısı değişir: yazılmış geceler aynı kalır, uyarı gelir
        $this->actingAs($this->admin)->put("/reservations/{$r->id}", $this->payload(['profile_id' => $r->profile_id, 'room_id' => $room->id, 'adults' => 1]))
            ->assertSessionHasNoErrors();
        $this->assertStringContainsString(__('pms.adv.price_unchanged', ['n' => 3]), (string) session('status'));
        $this->assertSame($before, $amounts());
        $this->assertSame(1, (int) $r->fresh()->adults);
    }
}
