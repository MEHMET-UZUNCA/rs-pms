<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Rezervasyon seçenekleri (Suite8 Reservation → Options, Alt+O): uyarı, not, özel istek, ikram, transfer, provizyon, güvence depozitosu. */
class ReservationAddonsTest extends DomainTestCase
{
    private Reservation $res;

    private User $fom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $this->fom = $this->user('AMIR', 'FOM');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function optCode(string $table, string $code, array $extra = []): int
    {
        return (int) (DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id')
            ?? DB::table($table)->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code] + $extra));
    }

    private function url(string $kind, ?int $id = null): string
    {
        return "/reservations/{$this->res->id}/options/{$kind}".($id ? "/{$id}" : '');
    }

    public function test_tab_alerts_notes_and_specials(): void
    {
        $as = $this->actingAs($this->fom);
        $as->get("/reservations/{$this->res->id}")->assertOk()->assertSee('data-res-options', false)->assertSee('Alt+O');

        $as->post($this->url('alert'), ['area' => 'reservation', 'message' => 'VIP: kapıda karşıla'])->assertSessionHas('status');
        $as->post($this->url('alert'), ['area' => 'check_out', 'message' => 'Minibar kontrol'])->assertSessionHas('status');
        $as->get("/reservations/{$this->res->id}")->assertSee('data-card-alerts', false)->assertSee('VIP: kapıda karşıla');

        $cat = $this->optCode('pms_note_categories', 'FO');
        $as->post($this->url('note'), ['note_category_id' => $cat, 'note' => 'Geç çıkış istedi', 'show_on_check_in' => 1])->assertSessionHas('status');
        $note = DB::table('pms_notes')->sole();
        $this->assertSame([true, true], [(bool) $note->is_internal, (bool) $note->show_on_check_in]);
        $as->post($this->url('note'), ['note' => ''])->assertSessionHasErrors('note');

        // Özel istek: elle ve profil tercihlerinden (tekrar eklemez)
        $hfl = $this->optCode('pms_special_requests', 'HFL');
        $qui = $this->optCode('pms_special_requests', 'QUI');
        $as->post($this->url('special'), ['special_request_id' => $hfl])->assertSessionHas('status');
        DB::table('pms_profile_preferences')->insert([['profile_id' => $this->res->profile_id, 'special_request_id' => $hfl], ['profile_id' => $this->res->profile_id, 'special_request_id' => $qui]]);
        $as->post($this->url('special'), ['from_profile' => 1])->assertSessionHas('status');
        $this->assertSame(2, DB::table('pms_reservation_special_requests')->where('reservation_id', $this->res->id)->count());

        // Alert kapatılır; başka rezervasyonun kaydına dokunulamaz
        $alert = DB::table('pms_alerts')->where('area', 'reservation')->value('id');
        $as->post($this->url('alert', $alert))->assertSessionHas('status');
        $this->assertFalse((bool) DB::table('pms_alerts')->where('id', $alert)->value('is_active'));
        $other = Reservation::query()->where('id', '<>', $this->res->id)->value('id');
        $as->post("/reservations/{$other}/options/note/{$note->id}")->assertSessionHas('error');
    }

    public function test_check_out_shows_alerts_and_held_deposit_then_releases_authorization(): void
    {
        $as = $this->actingAs($this->fom);
        $as->post($this->url('alert'), ['area' => 'check_out', 'message' => 'Minibar kontrol']);

        // Güvence depozitosu: iste → al → kısmi kesinti (gerekçe zorunlu) → fazla iade reddedilir
        $as->post($this->url('deposit'), ['method' => 'cash', 'amount' => '500', 'currency_code' => 'TRY'])->assertSessionHas('status');
        $dep = DB::table('pms_security_deposits')->sole();
        app(\App\Domain\Cashiering\Services\CashierService::class)->shiftFor($this->property, $this->fom);   // SORU-11b: kasadan geçer
        $as->post($this->url('deposit', $dep->id), ['action' => 'collect', 'amount' => '500']);
        $damage = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->value('id');
        $as->post($this->url('deposit', $dep->id), ['action' => 'withhold', 'amount' => '100', 'transaction_code_id' => $damage])->assertSessionHas('error');
        $as->post($this->url('deposit', $dep->id), ['action' => 'withhold', 'amount' => '100', 'text' => 'Kırık bardak', 'transaction_code_id' => $damage]);
        $as->post($this->url('deposit', $dep->id), ['action' => 'refund', 'amount' => '450'])->assertSessionHas('error');
        $this->assertSame(['partially_refunded', 400.0], [DB::table('pms_security_deposits')->value('status'), round((float) DB::table('pms_security_deposits')->value('collected_amount') - 100, 2)]);

        // Provizyon: kart yoksa olmaz; kartla iste → onay kodu zorunlu → onay
        $as->post($this->url('authorization'), ['amount' => '1000', 'currency_code' => 'TRY'])->assertSessionHas('error');
        $token = DB::table('pms_payment_tokens')->insertGetId(['profile_id' => $this->res->profile_id, 'reservation_id' => $this->res->id, 'provider' => 'manual', 'token' => 'x', 'last4' => '4242']);
        $this->res->update(['payment_token_id' => $token]);
        $as->post($this->url('authorization'), ['amount' => '1000,50', 'currency_code' => 'TRY'])->assertSessionHas('status');
        $auth = DB::table('pms_billing_authorizations')->sole();
        $as->post($this->url('authorization', $auth->id), ['status' => 'approved'])->assertSessionHas('error');
        $as->post($this->url('authorization', $auth->id), ['status' => 'approved', 'approval_code' => 'A1B2'])->assertSessionHas('status');
        $this->assertSame(['approved', 1000.5], [DB::table('pms_billing_authorizations')->value('status'), (float) DB::table('pms_billing_authorizations')->value('amount')]);

        // Çıkış: önce uyarılar (minibar + elde 400 depozito), çıkış yapılmaz
        DB::table('pms_folios')->where('reservation_id', $this->res->id)->update(['balance' => 0]);
        $as->post("/folios/reservations/{$this->res->id}/check-out", ['to_account' => '1'])->assertSessionHas('alerts', fn ($a) => count($a) === 2 && str_contains($a[1], '400,00'))
            ->assertSessionHas('alerts_fields', ['to_account' => '1']);
        $this->assertSame('in_house', $this->res->fresh()->status);
        // "Yine de çık" formu ilk isteğin alanlarını taşır
        $this->get("/folios/reservations/{$this->res->id}")->assertSee('name="to_account" value="1"', false);

        // Onaylı çıkış: provizyon bırakılır
        $as->post("/folios/reservations/{$this->res->id}/check-out", ['alerts_seen' => 1])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('checked_out', $this->res->fresh()->status);
        $this->assertSame('released', DB::table('pms_billing_authorizations')->value('status'));
    }

    public function test_amenity_and_transport_rules_and_permissions(): void
    {
        $as = $this->actingAs($this->fom);
        $frt = $this->optCode('pms_amenities', 'FRT');
        $as->post($this->url('amenity'), ['amenity_id' => $frt, 'deliver_date' => '01.01.2020', 'cycle' => 'once', 'quantity' => 1])->assertSessionHas('error');
        $as->post($this->url('amenity'), ['amenity_id' => $frt, 'deliver_date' => $this->res->arrival_date->format('d.m.Y'), 'cycle' => 'daily', 'quantity' => 2])->assertSessionHas('status');
        $am = DB::table('pms_reservation_amenities')->sole();
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->assertCount(1, app(ReservationOptionsService::class)->amenitiesDue($this->property, $bd));
        $as->post($this->url('amenity', $am->id), ['status' => 'delivered'])->assertSessionHas('status');
        $as->post($this->url('amenity', $am->id), ['status' => 'delivered'])->assertSessionHas('error');   // bugün verildi
        $as->post($this->url('amenity', $am->id), ['status' => 'cancelled'])->assertSessionHas('status');   // her gün: kalan günler iptal edilebilir
        $as->post($this->url('amenity'), ['amenity_id' => $frt, 'deliver_date' => $bd, 'cycle' => 'once', 'quantity' => 1])->assertSessionHas('status');
        $once = (int) DB::table('pms_reservation_amenities')->max('id');
        $as->post($this->url('amenity', $once), ['status' => 'delivered'])->assertSessionHas('status');
        $as->post($this->url('amenity', $once), ['status' => 'cancelled'])->assertSessionHas('error');

        $car = $this->optCode('pms_transport_types', 'CAR');
        $as->post($this->url('transport'), ['direction' => 'departure', 'transport_type_id' => $car, 'pickup_date' => '01.01.2020', 'persons' => 2])->assertSessionHas('error');
        $as->post($this->url('transport'), ['direction' => 'departure', 'transport_type_id' => $car, 'pickup_date' => $this->res->departure_date->format('d.m.Y'),
            'pickup_time' => '10:30', 'location' => 'Ercan', 'flight_no' => 'pc1234', 'persons' => 2])->assertSessionHas('status');
        $this->assertSame('PC1234', DB::table('pms_reservation_transports')->value('flight_no'));

        // Yetki: kasiyer (FOA) değil, rezervasyoncu (REA) güvence depozitosu açamaz
        $rea = $this->user('REZ', 'REA');
        $this->actingAs($rea)->post($this->url('deposit'), ['method' => 'cash', 'amount' => '100', 'currency_code' => 'TRY'])->assertForbidden();
    }
}
