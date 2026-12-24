<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationGuestService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Accompanying Guests: kartta beraberindeki misafir ekle / çıkar; sicil kartı, içerideki misafirler raporu, giriş / çıkış zamanları. */
class AccompanyingGuestTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_add_new_and_existing_companion_shows_on_card_registration_card_and_in_house_report(): void
    {
        $r = Reservation::where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->firstOrFail();
        ReservationOptions::save($this->property, ['show_guest_age' => true], null);   // yaş sütunu (otelde kapalı) bu testte açık

        // Yeni profil: ad, uyruk, doğum tarihi, kimlik
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'Yıldız', 'first_name' => 'Ece',
            'nationality_code' => 'TR', 'birth_date' => '14.05.1990', 'document_type' => 'passport', 'document_number' => 'U12345678', 'role' => 'accompanying'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', __('pms.companion.added'));
        $ece = DB::table('pms_profiles')->where('property_id', $this->property)->where('display_name', 'Yıldız, Ece')->first();
        $this->assertSame(['TR', '1990-05-14'], [$ece->nationality_code, substr((string) $ece->birth_date, 0, 10)]);
        $doc = DB::table('pms_profile_identities')->where('profile_id', $ece->id)->first();
        $this->assertSame(['passport', 'U12345678'], [$doc->document_type, $doc->document_number]);
        $row = DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->where('profile_id', $ece->id)->first();
        $this->assertNotNull($row->checked_in_at);   // içerideki rezervasyona eklenen kişi girişli

        // Var olan profil, çocuk
        $other = DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'individual')->whereNotIn('id', [$r->profile_id, $ece->id])->orderBy('id')->first();
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['profile_id' => $other->id, 'role' => 'child', 'age' => 7])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        // Aynı kişi ikinci kez, ana misafir ve firma profili eklenmez
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['profile_id' => $other->id])
            ->assertSessionHas('error', __('pms.companion.err_duplicate', ['name' => $other->display_name]));
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['profile_id' => $r->profile_id])
            ->assertSessionHas('error', __('pms.companion.err_primary'));
        $company = DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'company')->value('id');
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['profile_id' => $company])
            ->assertSessionHas('error', __('pms.companion.err_profile'));
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['first_name' => 'Adsız'])->assertSessionHasErrors('last_name');
        // Düşük (b): uyruk hatası alanın ekrandaki adıyla (en ve tr), "nationality code" değil
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'X', 'nationality_code' => 'QQ'])
            ->assertSessionHasErrors(['nationality_code' => 'Nationality is not a valid choice.']);
        $this->user->update(['locale' => 'tr']);
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'X', 'nationality_code' => 'QQ'])
            ->assertSessionHasErrors(['nationality_code' => 'Seçilen '.__('pms.card.nationality', [], 'tr').' geçersiz.']);
        // Düşük (a): kural iletileri de Türkçe (between, required_without)
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['first_name' => 'X', 'age' => 20])
            ->assertSessionHasErrors(['last_name' => 'Var olan profil seçilmediyse Soyad zorunlu.', 'age' => 'Yaş 0 ile 17 arasında olmalı.']);
        // Düşük (a): "today" sözcüğü de Türkçe
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'X', 'birth_date' => '01.01.2030'])
            ->assertSessionHasErrors(['birth_date' => __('pms.prof.birth_date', [], 'tr').' bugün tarihinden önce olmalı.']);
        app()->setLocale('tr');
        $this->assertSame('Bitiş yarın tarihi ya da sonrası olmalı.', validator(['end' => '2000-01-01'], ['end' => 'after_or_equal:tomorrow'], [], ['end' => 'Bitiş'])->errors()->first('end'));
        $this->assertSame('Bitiş Başlangıç tarihi ya da sonrası olmalı.', validator(['start' => '2026-01-02', 'end' => '2026-01-01'], ['end' => 'after_or_equal:start'], [], ['start' => 'Başlangıç', 'end' => 'Bitiş'])->errors()->first('end'));
        $this->user->update(['locale' => 'en']);
        app()->setLocale('en');
        $this->assertSame('Nationality is not a valid choice.', validator(['nationality_code' => 'QQ'], ['nationality_code' => 'in:TR'])->errors()->first('nationality_code'));

        $card = $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-companion="'.$ece->id.'"', $card);
        $this->assertStringContainsString('•••••5678', $card);   // kimlik no maskeli
        $this->assertStringNotContainsString('U12345678', $card);
        $this->assertStringContainsString('data-companion="'.$other->id.'"', $card);
        $this->assertStringContainsString(__('pms.companion.roles.child').' (7)', $card);

        $reg = $this->actingAs($this->user)->get("/reservations/{$r->id}/registration-card")->assertOk()->getContent();
        $this->assertStringContainsString('Yıldız, Ece', $reg);
        $this->assertStringContainsString('U12345678', $reg);   // SORU-30: basılı kartta refakatçinin numarası da tam (Varsayılan (Suite8))

        $report = $this->actingAs($this->user)->get('/reports?r=in_house&show=1')->assertOk()->getContent();
        $this->assertStringContainsString(e('+ Yıldız, Ece (TR), '.$other->display_name), $report);

        // Çıkış zamanı, çıkışın geri alınması
        ReservationGuestService::stamp($r->id, 'check_out');
        $this->assertSame(2, DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->whereNotNull('checked_out_at')->count());
        ReservationGuestService::stamp($r->id, 'undo_check_out');
        $this->assertSame(0, DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->whereNotNull('checked_out_at')->count());

        // Çıkar
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->delete("/reservations/{$r->id}/guests/{$row->id}")->assertSessionHas('status', __('pms.companion.removed'));
        $this->assertFalse(DB::table('pms_reservation_guests')->where('id', $row->id)->exists());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'companion_removed')->exists());
    }

    public function test_new_companion_by_name_offers_existing_profile(): void
    {
        // SORU-30, Varsayılan (Suite8): adla yeni refakatçide kopya araması (SORU-29 ad eşleşmesi, harf / aksan duyarsız)
        $r = Reservation::where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->firstOrFail();
        $existing = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Öztürk', 'first_name' => 'Işık',
            'display_name' => 'Öztürk, Işık', 'nationality_code' => 'TR', 'status' => 'active']);
        $form = ['last_name' => 'OZTURK', 'first_name' => 'isik', 'nationality_code' => 'DE', 'role' => 'accompanying'];
        $before = DB::table('pms_profiles')->count();

        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", $form)
            ->assertRedirect("/reservations/{$r->id}")->assertSessionHas('companion_duplicates')->assertSessionHasInput('last_name', 'OZTURK');
        $this->assertSame($before, DB::table('pms_profiles')->count());
        $this->assertFalse(DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->exists());
        $card = $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-companion-use="'.$existing->id.'"', $card);
        $this->assertStringContainsString('value="OZTURK"', $card);   // girilenler formda kalır

        // Var olanı kullan: yeni profil açılmaz
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", $form + ['use_profile_id' => $existing->id])
            ->assertSessionHas('status', __('pms.companion.added'));
        $this->assertSame($before, DB::table('pms_profiles')->count());
        $this->assertTrue(DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->where('profile_id', $existing->id)->exists());

        // Yine de kaydet: yeni profil
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", $form + ['duplicates_confirmed' => 1])
            ->assertSessionHas('status', __('pms.companion.added'));
        $this->assertSame($before + 1, DB::table('pms_profiles')->count());

        // Ad eşleşmesi kapalıysa yalnız adla aday çıkmaz (SORU-29 ayarı)
        GlobalSettings::save($this->property, 'profile', ['duplicate_search_name_only' => false], null);
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'Öztürk', 'first_name' => 'Işık'])
            ->assertSessionMissing('companion_duplicates')->assertSessionHas('status');
    }

    public function test_closed_reservation_takes_no_companions_and_check_in_stamps_them(): void
    {
        $r = Reservation::where('property_id', $this->property)->where('status', 'confirmed')->orderBy('id')->firstOrFail();
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'Ay'])->assertSessionHas('status');
        $this->assertNull(DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->value('checked_in_at'));   // beklenen rezervasyon: giriş yok
        ReservationGuestService::stamp($r->id, 'check_in');
        $this->assertNotNull(DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->value('checked_in_at'));

        $r->update(['status' => 'cancelled']);
        $this->actingAs($this->user)->from("/reservations/{$r->id}")->post("/reservations/{$r->id}/guests", ['last_name' => 'Gün'])
            ->assertSessionHas('error', __('pms.companion.err_closed'));
    }
}
