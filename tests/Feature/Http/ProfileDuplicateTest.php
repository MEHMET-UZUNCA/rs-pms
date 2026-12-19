<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use App\Support\Phone;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-122: profil kopya araması (belge no, ad + doğum tarihi, e-posta / telefon) — profil ekranı ve rezervasyondan yeni misafir. */
class ProfileDuplicateTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->flatRate('BAR', 1500, '2026-12-01', '2026-12-31');
    }

    private function create(array $extra = [])
    {
        return $this->actingAs($this->user)->post('/profiles/new/individual', $extra + [
            'last_name' => 'Kopya', 'first_name' => 'Ayşe', 'birth_date' => '01.02.1985', 'email' => 'ayse.kopya@example.com', 'active' => '1',
            'documents_sent' => '1', 'documents' => [['type' => 'passport', 'number' => 'P 7654321']],
        ]);
    }

    public function test_profile_screen_finds_duplicates_and_saves_anyway(): void
    {
        $this->create()->assertSessionHasNoErrors()->assertSessionMissing('duplicates');
        $first = Profile::where('last_name', 'Kopya')->sole();
        $reasons = fn ($response) => collect($response->getSession()->get('duplicates'))->flatMap(fn ($d) => $d['reasons'])->sort()->values()->all();

        // Aynı belge (boşluk farkı), aynı ad + doğum tarihi, aynı e-posta: aday gösterilir, kayıt yapılmaz
        $r = $this->create(['documents' => [['type' => 'passport', 'number' => 'p7654321']]]);
        $this->assertSame(['birth_date', 'contact', 'document', 'name'], $reasons($r));   // H2-2: ad eşleşmesi de
        $this->assertSame(1, Profile::where('last_name', 'Kopya')->count());
        $this->actingAs($this->user)->get('/profiles/new/individual')->assertSee('data-profile-duplicates', false)->assertSee('/profiles/'.$first->id.'/edit');
        $this->assertSame(['contact'], $reasons($this->create(['last_name' => 'Baska', 'birth_date' => '', 'email' => 'AYSE.kopya@example.com', 'documents' => []])));

        // Yine de kaydet
        $this->create(['duplicates_confirmed' => '1'])->assertSessionHasNoErrors()->assertSessionMissing('duplicates');
        $this->assertSame(2, Profile::where('last_name', 'Kopya')->count());

        // Düzenleme: kimlik alanı değişmediyse sorulmaz; e-posta başka profilinkine çevrilirse sorulur
        $other = Profile::where('last_name', 'Kopya')->where('id', '<>', $first->id)->sole();
        $form = ['last_name' => 'Kopya', 'first_name' => 'Ayşe', 'birth_date' => '', 'email' => 'yeni@example.com', 'active' => '1', 'documents_sent' => '1', 'documents' => []];
        $this->actingAs($this->user)->put("/profiles/{$other->id}", $form)->assertSessionMissing('duplicates');   // değişti ama eşleşme yok
        $this->actingAs($this->user)->put("/profiles/{$other->id}", $form + ['title' => 'Bayan'])->assertSessionMissing('duplicates');
        $this->actingAs($this->user)->put("/profiles/{$other->id}", ['email' => 'ayse.kopya@example.com'] + $form)->assertSessionHas('duplicates');

        // Ayar kapalı: aranmaz
        GlobalSettings::save($this->property, 'profile', ['duplicate_search' => false], null);
        $this->create()->assertSessionMissing('duplicates');
        $this->assertSame(3, Profile::where('last_name', 'Kopya')->count());
    }

    public function test_reservation_new_guest_offers_existing_profile(): void
    {
        $this->create()->assertSessionHasNoErrors();
        $existing = Profile::where('last_name', 'Kopya')->sole();
        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
        $payload = [
            'last_name' => 'Kopyaa', 'first_name' => 'A', 'email' => 'ayse.kopya@example.com', 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $id('pms_room_types', 'YSU'), 'rate_code_id' => $id('pms_rate_codes', 'BAR'), 'reservation_type_id' => $id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $id('pms_market_segments', 'IND'), 'source_code_id' => $id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ];
        $count = Reservation::count();
        $this->actingAs($this->user)->post('/reservations', $payload)->assertSessionHas('duplicates');
        $this->assertSame($count, Reservation::count());
        $this->actingAs($this->user)->get('/reservations/new')->assertOk()->assertSee('data-profile-duplicates', false)->assertSee('name="use_profile_id" value="'.$existing->id.'"', false);

        // Var olanı kullan: rezervasyon o profile açılır, yeni profil açılmaz
        $this->actingAs($this->user)->post('/reservations', $payload + ['use_profile_id' => $existing->id])->assertSessionHasNoErrors()->assertSessionMissing('duplicates');
        $this->assertSame($existing->id, (int) Reservation::query()->latest('id')->value('profile_id'));
        $this->assertSame(0, Profile::where('last_name', 'Kopyaa')->count());

        // Yine de kaydet: yeni profil (iletişim bilgisi aranabilir biçimde saklanır)
        $this->actingAs($this->user)->post('/reservations', $payload + ['duplicates_confirmed' => '1'])->assertSessionHasNoErrors();
        $new = Profile::where('last_name', 'Kopyaa')->sole();
        $this->assertSame('ayse.kopya@example.com', $new->communications()->value('value_normalized'));
    }

    /** SORU-29 (Varsayılan (Suite8)): rezervasyonda soyad + ad yazılan yeni misafir, aynı adlı profili (harf / aksan duyarsız) aday gösterir; ayar kapalıysa göstermez. */
    public function test_reservation_new_guest_by_name_shows_candidates(): void
    {
        $existing = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Öztürk', 'first_name' => 'Işıl', 'display_name' => 'Öztürk, Işıl']);
        Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Öztürk', 'first_name' => 'Ayşe', 'display_name' => 'Öztürk, Ayşe']);
        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
        $payload = [
            'last_name' => 'OZTURK', 'first_name' => 'isil', 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $id('pms_room_types', 'YSU'), 'rate_code_id' => $id('pms_rate_codes', 'BAR'), 'reservation_type_id' => $id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $id('pms_market_segments', 'IND'), 'source_code_id' => $id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ];
        $response = $this->actingAs($this->user)->post('/reservations', $payload)->assertSessionHas('duplicates');
        $this->assertSame([[$existing->id, ['name']]], collect($response->getSession()->get('duplicates'))->map(fn ($d) => [$d['id'], $d['reasons']])->all());
        $this->actingAs($this->user)->post('/reservations', ['first_name' => 'Ali'] + $payload)->assertSessionMissing('duplicates');

        // Engellemez: yine de kaydet; ayar kapalıysa ad eşleşmesi sorulmaz
        $this->actingAs($this->user)->post('/reservations', $payload + ['duplicates_confirmed' => '1'])->assertSessionHasNoErrors()->assertSessionMissing('duplicates');
        GlobalSettings::save($this->property, 'profile', ['duplicate_search_name_only' => false], null);
        $this->actingAs($this->user)->post('/reservations', $payload)->assertSessionMissing('duplicates');
    }

    /** H2-2 (Varsayılan (Suite8)): Profiller → Yeni de ad eşleşmesini (Türkçe harf duyarsız) gösterir; şirket profilinde şirket adı. */
    public function test_profile_screen_matches_by_name_for_individuals_and_companies(): void
    {
        $existing = Profile::where('last_name', 'Demir')->where('first_name', 'Ayşe')->first()   // örnek veride var (test bulgusu)
            ?? Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Demir', 'first_name' => 'Ayşe', 'display_name' => 'Demir, Ayşe']);
        $count = Profile::where('last_name', 'Demir')->count();
        $response = $this->actingAs($this->user)->post('/profiles/new/individual', ['last_name' => 'Demir', 'first_name' => 'Ayse', 'active' => '1'])->assertSessionHas('duplicates');
        $this->assertContains([$existing->id, ['name']], collect($response->getSession()->get('duplicates'))->map(fn ($d) => [$d['id'], $d['reasons']])->all());
        $this->assertSame($count, Profile::where('last_name', 'Demir')->count());
        $this->actingAs($this->user)->get('/profiles/new/individual')->assertSee('data-profile-duplicates', false)->assertSee('Demir, Ayşe');
        $this->actingAs($this->user)->post('/profiles/new/individual', ['last_name' => 'Demir', 'first_name' => 'Ayse', 'active' => '1', 'duplicates_confirmed' => '1'])
            ->assertSessionHasNoErrors()->assertSessionMissing('duplicates');
        $this->assertSame($count + 1, Profile::where('last_name', 'Demir')->count());

        $company = Profile::create(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Işık Turizm Ltd', 'display_name' => 'Işık Turizm Ltd']);
        $response = $this->actingAs($this->user)->post('/profiles/new/company', ['company_name' => 'ISIK TURIZM LTD', 'active' => '1'])->assertSessionHas('duplicates');
        $this->assertSame([$company->id], collect($response->getSession()->get('duplicates'))->pluck('id')->all());

        // Tipsiz /profiles/new bireysel profil formuna gider
        $this->actingAs($this->user)->get('/profiles/new')->assertRedirect('/profiles/new/individual');
        $this->actingAs($this->user)->get('/profiles/new?type=xyz')->assertNotFound();

        GlobalSettings::save($this->property, 'profile', ['duplicate_search_name_only' => false], null);
        $this->actingAs($this->user)->post('/profiles/new/individual', ['last_name' => 'Demir', 'first_name' => 'Ayse', 'active' => '1'])->assertSessionMissing('duplicates');
        $this->assertSame($count + 2, Profile::where('last_name', 'Demir')->count());
    }

    /** Düşük (c): telefon yerel ve uluslararası biçimde aynı sayılır (ülke kodu Genel ayarlar → Profil, Varsayılan 90). */
    public function test_phone_formats_are_normalized_for_matching(): void
    {
        $this->assertSame('+905551112233', Phone::normalize('0555 111 22 33', $this->property));
        $this->assertSame('+905551112233', Phone::normalize('+90 (555) 111-22-33', $this->property));
        $this->assertSame('+905551112233', Phone::normalize('0090 555 111 22 33', $this->property));
        $this->assertSame('+905551112233', Phone::normalize('555 111 22 33', $this->property));
        $this->assertSame('+905551112233', Phone::normalize('905551112233', $this->property));
        $this->assertSame('+447700900123', Phone::normalize('+44 7700 900123', $this->property));
        $this->assertSame('1234', Phone::normalize('12-34', $this->property));
        GlobalSettings::save($this->property, 'profile', ['phone_country_code' => '+357'], null);
        $this->assertSame('+35799123456', Phone::normalize('099 123456', $this->property));
        GlobalSettings::save($this->property, 'profile', ['phone_country_code' => '90'], null);

        // Profil ekranında +90 biçimiyle kaydedilen numara, rezervasyonda 0'lı yazılınca kopya adayı; profil aramasında da bulunur
        $this->actingAs($this->user)->post('/profiles/new/individual', ['last_name' => 'Telefon', 'first_name' => 'Deneme', 'phone' => '+90 555 111 22 33', 'active' => '1'])
            ->assertSessionHasNoErrors();
        $existing = Profile::where('last_name', 'Telefon')->sole();
        $this->assertSame('+905551112233', $existing->communications()->where('type', 'phone')->value('value_normalized'));
        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
        $response = $this->actingAs($this->user)->post('/reservations', [
            'last_name' => 'Baska', 'first_name' => 'Kisi', 'phone' => '0555 111 22 33', 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $id('pms_room_types', 'YSU'), 'rate_code_id' => $id('pms_rate_codes', 'BAR'), 'reservation_type_id' => $id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $id('pms_market_segments', 'IND'), 'source_code_id' => $id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ])->assertSessionHas('duplicates');
        $this->assertSame([[$existing->id, ['contact']]], collect($response->getSession()->get('duplicates'))->map(fn ($d) => [$d['id'], $d['reasons']])->all());
        $this->actingAs($this->user)->get('/profiles?contact='.urlencode('0555 111 22 33'))->assertSee('Telefon, Deneme');
        $this->actingAs($this->user)->get('/profiles?contact='.urlencode('111 22 33'))->assertSee('Telefon, Deneme');
    }
}
