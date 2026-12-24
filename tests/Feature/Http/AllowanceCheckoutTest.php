<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * HATA-127 (tarayıcı duman testi de buldu): kullanılmayan paket harcama hakkı "credit" ise çıkışta misafire alacak yazılır. Alacak çıkış işleminin içinde yazılınca bakiye
 * iletisiyle birlikte geri alınıyordu (alacak görünmüyor, bakiye sıfırken bile "açık bakiye"). Artık çıkıştan önce ve ayrı yazılır.
 */
class AllowanceCheckoutTest extends DomainTestCase
{
    private User $admin;

    private Reservation $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; Smith (1103) bugün çıkar
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->guest = Reservation::whereHas('room', fn ($q) => $q->where('number', '1103'))->where('status', 'in_house')->firstOrFail();

        $package = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'ALW', 'name' => 'Allowance', 'type' => 'board',
            'posting_rhythm' => 'every_night', 'is_included_in_rate' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $this->code('820'), 'calc' => 'per_room',
            'amount_adult' => 300, 'amount_child' => 0, 'is_allowance' => true, 'allowance_unused' => 'credit']);
        // Son gece (30.11) bu paketle yazılmış gibi: hak açılır
        $night = ReservationNight::query()->where('reservation_id', $this->guest->id)->where('stay_date', '2026-11-30')->firstOrFail();
        $night->update(['package_id' => $package]);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-11-30']);
        app(NightAuditService::class)->postNight(Property::query()->findOrFail($this->property), $night->fresh(), null);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);
        $this->assertSame(1, DB::table('pms_reservation_allowances')->where('reservation_id', $this->guest->id)->where('status', 'open')->count());
    }

    private function balance(): float
    {
        return round((float) $this->guest->folios()->where('status', 'open')->sum('balance'), 2);
    }

    public function test_unused_allowance_credit_survives_refused_checkout_and_guest_can_check_out(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Europe/Nicosia'));   // resmî çıkış saatinden önce
        $due = $this->balance();
        $this->assertGreaterThan(300, $due);

        // İlk deneme: bakiye ödenmemiş; alacak yazılır ve kalır, ileti alacağı ve kalan bakiyeyi söyler
        $this->actingAs($this->admin)->post("/folios/reservations/{$this->guest->id}/check-out")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'allowance') && str_contains($m, '300,00'));
        $this->assertSame(round($due - 300, 2), $this->balance());
        $this->assertSame([-300.0], DB::table('pms_postings')->where('kind', 'allowance')->where('amount', '<', 0)->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame('in_house', $this->guest->fresh()->status);

        // Kalan bakiye ödenir, çıkış olur; alacak ikinci kez yazılmaz
        $cash = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
        $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $this->guest->id, 'window' => 1, 'payment_code_id' => $cash,
            'amount' => (string) $this->balance()])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/folios/reservations/{$this->guest->id}/check-out")->assertSessionMissing('error');
        $this->assertSame('checked_out', $this->guest->fresh()->status);
        $this->assertSame(1, DB::table('pms_postings')->where('kind', 'allowance')->where('amount', '<', 0)->count());
    }
}
