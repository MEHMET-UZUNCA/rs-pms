<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 4 — profil ekleri: Tercihler, Bağlantılar, Üyelikler, Anlaşmalı fiyatlar, Pazarlama; anlaşmalı fiyat rezervasyonda. */
class ProfileExtrasTest extends DomainTestCase
{
    private User $user;

    private Profile $guest;

    private Profile $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->makeUser('admin');
        $this->guest = Profile::where('property_id', $this->property)->where('display_name', 'Yılmaz, Ahmet')->firstOrFail();
        $this->company = Profile::where('property_id', $this->property)->where('display_name', 'Örnek Holding A.Ş.')->firstOrFail();
    }

    private function makeUser(string $role): User
    {
        $user = User::create(['username' => 'U'.$role, 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function ext(Profile $p, string $kind, ?int $id = null): string
    {
        return "/profiles/{$p->id}/extras/{$kind}".($id ? "/{$id}/delete" : '');
    }

    public function test_tabs_preferences_relations_memberships_and_marketing(): void
    {
        $as = $this->actingAs($this->user);
        $html = $as->get("/profiles/{$this->guest->id}/edit")->assertOk()->getContent();
        foreach (['data-tab-button="preference"', 'data-tab-button="relation"', 'data-tab-button="membership"', 'data-tab-button="negotiated"', 'data-tab-button="marketing"', 'Alt+5', 'data-hotkey="alt+5"'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $as->get('/profiles/new/individual')->assertOk()->assertDontSee('data-tab-button="preference"', false);   // yeni profilde sekme yok

        // Tercih: özel istek kodu + not; aynısı tekrar eklenince güncellenir; rezervasyona "Profilden al" ile gelir
        $special = (int) DB::table('pms_special_requests')->where('property_id', $this->property)->where('is_active', true)->orderBy('id')->value('id');
        $as->post($this->ext($this->guest, 'preference'), ['special_request_id' => $special, 'note' => 'Yüksek kat'])->assertRedirect("/profiles/{$this->guest->id}/edit?tab=preference");
        $as->post($this->ext($this->guest, 'preference'), ['special_request_id' => $special, 'note' => 'En üst kat']);
        $this->assertSame(['En üst kat'], DB::table('pms_profile_preferences')->where('profile_id', $this->guest->id)->pluck('note')->all());
        $as->get("/profiles/{$this->guest->id}/edit?tab=preference")->assertSee('data-tabs-initial="preference"', false)->assertSee('En üst kat');
        $r = Reservation::where('profile_id', $this->guest->id)->firstOrFail();
        $as->post("/reservations/{$r->id}/options/special", ['from_profile' => 1]);
        $this->assertTrue(DB::table('pms_reservation_special_requests')->where('reservation_id', $r->id)->where('special_request_id', $special)->exists());

        // Bağlantı: firmaya "çalıştığı firma"; iki profilde de görünür; kişi profiline firma bağlantısı ve kendine bağlantı reddedilir
        $as->post($this->ext($this->guest, 'relation'), ['relation' => 'employee_of', 'related_profile_id' => $this->company->id])->assertSessionHas('status');
        $as->post($this->ext($this->company, 'relation'), ['relation' => 'employee_of', 'related_profile_id' => $this->guest->id])->assertSessionHas('error', __('pms.pext.err_firm_relation'));
        $as->post($this->ext($this->guest, 'relation'), ['relation' => 'family', 'related_profile_id' => $this->guest->id])->assertSessionHas('error', __('pms.pext.err_related'));
        $as->post($this->ext($this->company, 'relation'), ['relation' => 'employee_of', 'related_profile_id' => $this->guest->id]);
        $as->get("/profiles/{$this->company->id}/edit")->assertSee('Employee')->assertSee('Yılmaz, Ahmet');
        $as->get('/profiles/search?q=Örnek')->assertOk()->assertJsonFragment(['id' => $this->company->id]);
        // H2-7: firma isteyen bağlantı türünde (çalışanı, rezervasyon yapan) seçici kişi profili önermez; aile türünde önerir
        $ids = fn (string $q, string $rel) => collect($as->getJson('/profiles/search?q='.urlencode($q).'&relation='.$rel)->assertOk()->json())->pluck('id')->all();
        $this->assertNotContains($this->guest->id, $ids('Yılmaz', 'employee_of'));
        $this->assertNotContains($this->guest->id, $ids('Yılmaz', 'booker_for'));
        $this->assertContains($this->company->id, $ids('Örnek', 'employee_of'));
        $this->assertContains($this->guest->id, $ids('Yılmaz', 'family'));
        $this->assertContains($this->guest->id, $ids('Yılmaz', ''));
        $as->get("/profiles/{$this->company->id}/edit")->assertSee('data-profile-pick-relation', false)->assertSee('data-relation-select', false);

        // Üyelik: kart tipi kod tablosundan; aynı numara iki kez eklenmez; özet ekranında görünür
        $as->post('/settings/codes/membership_types', ['code' => 'RCL', 'name' => 'Rocks Club', 'role' => 'loyalty'])->assertSessionHasNoErrors();
        $type = (int) DB::table('pms_membership_types')->where('code', 'RCL')->value('id');
        $as->post($this->ext($this->guest, 'membership'), ['membership_type_id' => $type, 'number' => 'RC-1001', 'level' => 'Gold', 'valid_until' => '31.12.2027'])->assertSessionHas('status');
        $as->post($this->ext($this->guest, 'membership'), ['membership_type_id' => $type, 'number' => 'RC-1001'])->assertSessionHas('error', __('pms.pext.err_duplicate'));
        $this->assertSame('2027-12-31', DB::table('pms_profile_memberships')->where('profile_id', $this->guest->id)->value('valid_until'));
        $as->get("/profiles/{$this->guest->id}/summary")->assertSee('RCL RC-1001')->assertSee('data-summary-preferences', false);
        $as->post('/settings/codes/membership_types/'.$type, ['_method' => 'DELETE'])->assertSessionHas('error');   // kullanılıyor

        // Pazarlama: işaretlenenler kaydedilir, işaret kaldırılınca silinir
        $as->post('/settings/codes/marketing_codes', ['code' => 'GOLF', 'name' => 'Golf', 'group' => 'İlgi alanları'])->assertSessionHasNoErrors();
        $as->post('/settings/codes/marketing_codes', ['code' => 'NEWS', 'name' => 'Bülten', 'group' => 'Listeler'])->assertSessionHasNoErrors();
        $golf = $this->id('pms_marketing_codes', 'GOLF');
        $news = $this->id('pms_marketing_codes', 'NEWS');
        $as->post($this->ext($this->guest, 'marketing'), ['marketing_code_ids' => [$golf, $news]]);
        $as->post($this->ext($this->guest, 'marketing'), ['marketing_code_ids' => [$golf]]);
        $this->assertSame([$golf], DB::table('pms_profile_marketing_codes')->where('profile_id', $this->guest->id)->pluck('marketing_code_id')->map(fn ($v) => (int) $v)->all());
        $as->get("/profiles/{$this->guest->id}/edit?tab=marketing")->assertSee('Golf')->assertSee('İlgi alanları');

        // Silme: yalnız kendi satırı
        $pref = (int) DB::table('pms_profile_preferences')->where('profile_id', $this->guest->id)->value('id');
        $as->post($this->ext($this->company, 'preference', $pref))->assertSessionHas('error');
        $as->post($this->ext($this->guest, 'preference', $pref))->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_profile_preferences')->where('profile_id', $this->guest->id)->count());

        // Türkçe
        $this->user->update(['locale' => 'tr']);
        $as->get("/profiles/{$this->guest->id}/edit")->assertSee('Anlaşmalı fiyatlar')->assertSee('Bağlantılar')->assertSee('Çalıştığı firma');
    }

    public function test_negotiated_rate_is_offered_on_card_and_required_for_negotiated_only_code(): void
    {
        $as = $this->actingAs($this->user);
        $bar = $this->id('pms_rate_codes', 'BAR');
        DB::table('pms_rate_codes')->where('id', $bar)->update(['is_negotiated' => true]);
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');

        // Çakışan tarih ve ters tarih reddedilir
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2026', 'valid_to' => '31.12.2027'])->assertSessionHas('status');
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.06.2027', 'valid_to' => ''])->assertSessionHas('error', __('pms.pext.err_overlap'));
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2029', 'valid_to' => '01.01.2028'])->assertSessionHas('error', __('pms.pext.err_dates'));
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('action', 'negotiated_rate_added')->count());

        $payload = fn (array $o = []) => array_merge([
            'last_name' => 'Kara', 'first_name' => 'Deniz', 'arrival_date' => '+3', 'departure_date' => '+6', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YMF'), 'rate_code_id' => $bar, 'manual_amount' => '4500', 'manual_reason_code_id' => $this->rateReason(),
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'credit_card',
        ], $o);
        // Anlaşması olmayan rezervasyonda "yalnız anlaşmalı" kod: uyarı (yetkili yine de kaydedebilir)
        $as->post('/reservations', $payload())->assertSessionHasErrors('reservation')->assertSessionHas('rate_rule', true);
        $this->assertStringContainsString(__('pms.rules.negotiated'), session('errors')->first('reservation'));
        $as->post('/reservations', $payload(['company_profile_id' => $this->company->id]))->assertSessionHasNoErrors();
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Kara'))->latest('id')->firstOrFail();
        $this->assertSame($this->company->id, (int) $r->company_profile_id);

        // Firma kaldırılınca (kod aynı) yeniden denetlenir
        $put = $payload(['arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'company_profile_id' => '', 'profile_id' => $r->profile_id]);
        $as->put("/reservations/{$r->id}", $put + ['_lock' => \App\Support\RecordLock::token($r)])->assertSessionHasErrors('reservation');
        $this->assertSame($this->company->id, (int) $r->fresh()->company_profile_id);

        // Kart: anlaşma haritası ve "Anlaşmalı fiyatlar" grubu metni sayfada
        $html = $as->get("/reservations/{$r->id}")->assertOk()->getContent();
        $this->assertStringContainsString('data-negotiated=\'{"'.$this->company->id.'":['.$bar.']', $html);
        $this->assertStringContainsString('data-negotiated-group="Negotiated rates"', $html);

        // Profil sekmesi ve özet
        $as->get("/profiles/{$this->company->id}/edit?tab=negotiated")->assertSee('BAR')->assertSee('Current');
        $as->get("/profiles/{$this->company->id}/summary")->assertSee('data-summary-negotiated', false);
        $this->assertNotNull($bd);
    }
    /** HATA-59: Collection::each geri çağrısı false dönünce döngü durur; ikinci bağlantı / ikinci anlaşma özelliği almaz → 500. */
    public function test_card_opens_with_two_links_and_a_non_current_first_agreement(): void
    {
        $as = $this->actingAs($this->user);
        $other = Profile::where('property_id', $this->property)->where('type', 'individual')->where('id', '!=', $this->guest->id)->firstOrFail();
        $as->post($this->ext($this->guest, 'relation'), ['relation' => 'employee_of', 'related_profile_id' => $this->company->id])->assertSessionHas('status');
        $as->post($this->ext($this->guest, 'relation'), ['relation' => 'spouse', 'related_profile_id' => $other->id])->assertSessionHas('status');

        $bar = $this->id('pms_rate_codes', 'BAR');
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2020', 'valid_to' => '31.12.2020'])->assertSessionHas('status');
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2021', 'valid_to' => ''])->assertSessionHas('status');

        foreach ([$this->guest, $this->company, $other] as $p) {
            $as->get("/profiles/{$p->id}/edit")->assertOk();
            $as->get("/profiles/{$p->id}/summary")->assertOk();
        }
    }

    public function test_lookup_escapes_like_wildcards(): void
    {
        $as = $this->actingAs($this->user);
        Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'A_b', 'first_name' => 'X', 'display_name' => 'A_b, X']);
        Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Acb', 'first_name' => 'Y', 'display_name' => 'Acb, Y']);
        Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => '50%off', 'first_name' => 'Z', 'display_name' => '50%off, Z']);
        Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Ba\\ck', 'first_name' => 'W', 'display_name' => 'Ba\\ck, W']);

        $names = fn (string $q) => collect($as->getJson('/profiles/search?q='.urlencode($q))->assertOk()->json())->pluck('display_name')->implode('|');
        $this->assertStringContainsString('A_b, X', $names('A_'));
        $this->assertStringNotContainsString('Acb', $names('A_'));            // _ joker değil
        $this->assertSame('', $names('%%'));                                   // % joker değil
        $this->assertStringContainsString('50%off', $names('50%'));
        $this->assertStringContainsString('Ba\\ck', $names('Ba\\'));       // ters bölü düz karakter
        $this->assertStringContainsString('Yılmaz', $names('Yıl'));
    }
}
