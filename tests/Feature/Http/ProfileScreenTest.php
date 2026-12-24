<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Profiles\Services\ProfileStatistics;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ProfileScreenTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->makeUser('admin');
    }

    private function makeUser(string $role): User
    {
        $user = User::create(['username' => 'U'.$role, 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    public function test_navigator_tabs_search_and_summary_with_history(): void
    {
        $html = $this->actingAs($this->user)->get('/profiles')->assertOk()->getContent();
        foreach (['Profiles', 'Individual', 'Company', 'Travel Agent', 'Yılmaz, Ahmet'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->actingAs($this->user)->get('/profiles?name=yılmaz')->assertSee('Yılmaz, Ahmet')->assertDontSee('Smith, John');
        $this->actingAs($this->user)->get('/profiles?contact=533 000 00 11')->assertSee('Yılmaz, Ahmet');   // telefonla
        $this->actingAs($this->user)->get('/profiles?type=company')->assertSee('Örnek Holding A.Ş.');

        $yilmaz = Profile::where('last_name', 'Yılmaz')->firstOrFail();
        $this->actingAs($this->user)->get("/profiles/{$yilmaz->id}/summary")->assertOk()->assertSee('Stay history')->assertSee('In House');
        $company = Profile::where('display_name', 'Örnek Holding A.Ş.')->firstOrFail();
        $this->actingAs($this->user)->get("/profiles/{$company->id}/summary")->assertOk()->assertSee('Stay history');
    }

    /** Suite8 profil istatistiği: konaklama, gece, oda / toplam gelir, iptal ve no-show; firma kendi rezervasyonlarıyla. */
    public function test_profile_statistics_on_summary(): void
    {
        $yilmaz = Profile::where('last_name', 'Yılmaz')->firstOrFail();
        $r = Reservation::where('profile_id', $yilmaz->id)->where('status', 'in_house')->firstOrFail();
        $before = ProfileStatistics::for($yilmaz->id);
        $this->assertSame([1, (int) $r->nights], [$before['stays'], $before['nights']]);

        $folio = app(FolioService::class)->window($r, 1);
        $code = fn (string $c) => TransactionCode::where('property_id', $this->property)->where('code', $c)->firstOrFail();
        app(PostingService::class)->charge($folio, $code('100'), 1000, 1, 'Room');
        $other = TransactionCode::where('property_id', $this->property)->where('type', 'revenue')->where(fn ($q) => $q->whereNull('revenue_bucket')->orWhere('revenue_bucket', '<>', 'room'))->firstOrFail();
        app(PostingService::class)->charge($folio, $other, 50, 1, 'Other');
        $cancelled = Reservation::where('status', 'confirmed')->where('profile_id', '<>', $yilmaz->id)->firstOrFail();
        $cancelled->update(['profile_id' => $yilmaz->id, 'status' => 'cancelled']);

        $after = ProfileStatistics::for($yilmaz->id);
        $this->assertSame([round($before['room_revenue'] + 1000, 2), round($before['total_revenue'] + 1050, 2), $before['cancellations'] + 1, 1],
            [$after['room_revenue'], $after['total_revenue'], $after['cancellations'], $after['stays']]);
        $this->assertSame($r->arrival_date->toDateString(), $after['first_stay']);
        $this->actingAs($this->user)->get("/profiles/{$yilmaz->id}/summary")->assertOk()->assertSee('data-profile-stats', false)
            ->assertSee(number_format($after['total_revenue'], 2, ',', '.'))->assertSee('Cancellations');
    }

    /** H2-6 — Varsayılan (Suite8): geçmişte oda geliri kaydedilmiş tutar (istatistik satırıyla aynı kaynak), gelecekte planlanan tutar. */
    public function test_stay_history_room_revenue_matches_statistics(): void
    {
        $yilmaz = Profile::where('last_name', 'Yılmaz')->firstOrFail();
        $r = Reservation::where('profile_id', $yilmaz->id)->where('status', 'in_house')->firstOrFail();
        $r->update(['total_room_amount' => 9999]);   // planlanan tutar kaydedilenden farklı
        $folio = app(FolioService::class)->window($r, 1);
        $room = TransactionCode::where('property_id', $this->property)->where('code', '100')->firstOrFail();
        app(PostingService::class)->charge($folio, $room, 1234.5, 1, 'Room');
        $future = Reservation::where('status', 'confirmed')->where('profile_id', '<>', $yilmaz->id)->firstOrFail();
        $future->update(['profile_id' => $yilmaz->id, 'total_room_amount' => 777]);

        $stats = ProfileStatistics::for($yilmaz->id);
        $html = $this->actingAs($this->user)->get("/profiles/{$yilmaz->id}/summary")->assertOk()->getContent();
        $money = fn (float $v) => number_format($v, 2, ',', '.');
        $this->assertMatchesRegularExpression('#data-room-revenue="posted"[^>]*>'.preg_quote($money($stats['room_revenue'])).'<#', $html);   // içerideki: kaydedilen
        $this->assertStringNotContainsString($money(9999), $html);
        $this->assertMatchesRegularExpression('#data-room-revenue="planned"[^>]*>'.preg_quote($money(777)).'<#', $html);   // gelecek: planlanan
        $rows = ProfileStatistics::withRoomRevenue(DB::table('pms_reservations')->where('profile_id', $yilmaz->id)->get(['id', 'property_id', 'status', 'arrival_date', 'currency_code', 'total_room_amount']));
        $this->assertSame($stats['room_revenue'], round($rows->where('revenue_posted', true)->sum('room_revenue'), 2));
    }

    /** EKSIK-51: TC kimlik / pasaport no ile tam eşleşme (özet üzerinden); kısmi numara bulmaz. */
    public function test_search_by_identity_document_number(): void
    {
        $ahmet = Profile::query()->where('property_id', $this->property)->where('display_name', 'Yılmaz, Ahmet')->firstOrFail();
        DB::table('pms_profile_identities')->insert(['profile_id' => $ahmet->id, 'document_type' => 'passport', 'document_number' => encrypt('U12345678'),
            'document_number_hash' => ProfileService::documentHash('U12345678'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user)->get('/profiles?name='.urlencode('u 12345678'))->assertOk()->assertSee('Yılmaz, Ahmet')->assertDontSee('Smith, John');
        $this->actingAs($this->user)->get('/profiles?name=12345678')->assertOk()->assertDontSee('Yılmaz, Ahmet');

        // EKSIK-54: rezervasyon kartının misafir kutusu ve bağlantı araması da tam numarayla bulur
        $this->actingAs($this->user)->getJson('/reservations/profiles?q='.urlencode('U12345678'))->assertOk()->assertJsonFragment(['display_name' => 'Yılmaz, Ahmet']);
        $this->actingAs($this->user)->getJson('/reservations/profiles?q=12345678')->assertOk()->assertJsonMissing(['display_name' => 'Yılmaz, Ahmet']);
        $this->actingAs($this->user)->getJson('/profiles/search?q='.urlencode('u 1234 5678'))->assertOk()->assertJsonFragment(['id' => $ahmet->id]);

        // HATA-77: % ve _ joker değil, düz karakter
        $this->assertSame([], $this->actingAs($this->user)->getJson('/reservations/profiles?q=%25%25')->assertOk()->json());
        $this->assertSame([], $this->actingAs($this->user)->getJson('/reservations/profiles?q=Y_lmaz')->assertOk()->json());
        $this->actingAs($this->user)->get('/profiles?name=%25')->assertOk()->assertDontSee('Yılmaz, Ahmet');
    }

    public function test_new_profile_asks_type_first(): void
    {
        $html = $this->actingAs($this->user)->get('/profiles?type=company')->assertOk()->getContent();
        $this->assertStringContainsString('Select Profile Type', $html);
        $this->assertMatchesRegularExpression('/<option value="company" selected>Company</', $html);
        $this->actingAs($this->user)->get('/profiles/new?type=travel_agent')->assertRedirect('/profiles/new/travel_agent');
        $this->actingAs($this->user)->get('/profiles/new?type=yok')->assertNotFound();

        $form = $this->actingAs($this->user)->get('/profiles/new/individual')->assertOk()->getContent();
        foreach (['Position', 'Department', 'Letter greeting', 'Active?', 'Birthday / Place', 'More Fields', 'VIP Code', 'Wedding day', 'Personal Documents'] as $label) {
            $this->assertStringContainsString($label, $form);
        }
        $this->assertStringContainsString('Blacklist reason', $form);
        $this->assertStringNotContainsString('Marketing consent', $form);
        $this->assertStringNotContainsString('Occupation', $form);
        // Düşük y: tarih ipucu dile göre (EN dd.mm.yyyy, TR gg.aa.yyyy)
        $this->assertStringContainsString('placeholder="dd.mm.yyyy"', $form);
        $this->assertStringNotContainsString('gg.aa.yyyy', $form);
        app()->setLocale('tr');
        $this->assertSame('gg.aa.yyyy', __('pms.common.date_placeholder'));
    }

    public function test_new_individual_profile_with_contact_address_and_documents(): void
    {
        $this->actingAs($this->user)->post('/profiles/new/individual', [
            'last_name' => 'Özcan', 'first_name' => 'Murat Serdar', 'title' => 'Bay', 'gender' => 'male', 'birth_date' => '15.04.1980', 'birth_place' => 'Lefkoşa',
            'marital_status' => 'widowed', 'position' => 'Director', 'department' => 'Sales', 'salutation' => 'Mr. Özcan', 'letter_greeting' => 'Dear Mr. Özcan', 'wedding_date' => '20.06.2010',
            'nationality_code' => 'TR', 'language_code' => 'tr', 'mobile' => '+90 533 123 45 67', 'email' => 'murat@example.com',
            'address' => ['line1' => 'Kordonboyu 20', 'city' => 'Girne', 'country_code' => 'CY'], 'active' => '1', 'store_private_data' => '1',
            'documents_sent' => '1', 'documents' => [['type' => 'passport', 'number' => 'U 1234567'], ['type' => '', 'number' => '']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $p = Profile::where('last_name', 'Özcan')->firstOrFail();
        $this->assertSame(['Özcan, Murat Serdar', 'individual', '1980-04-15', 'tr', 'active', 'Director', 'Sales', 'Lefkoşa', '2010-06-20'],
            [$p->display_name, $p->type, $p->birth_date->toDateString(), $p->language_code, $p->status, $p->position, $p->department, $p->birth_place, $p->wedding_date->toDateString()]);
        $this->assertSame('widowed', $p->marital_status);
        $this->actingAs($this->user)->get(route('profiles.edit', $p))->assertOk()->assertSee('<option value="widowed" selected>'.__('pms.prof.marital.widowed'), false);
        $this->actingAs($this->user)->put('/profiles/'.$p->id, ['last_name' => 'Özcan', 'marital_status' => 'engaged'])->assertSessionHasErrors('marital_status');
        $this->assertSame('Girne', $p->addresses()->value('city'));
        $this->assertSame('+905331234567', $p->communications()->where('type', 'mobile')->value('value_normalized'));
        $doc = DB::table('pms_profile_identities')->where('profile_id', $p->id)->sole();
        $this->assertSame('passport', $doc->document_type);
        $this->assertSame('U 1234567', $doc->document_number);   // düz (otel kararı, docs/27 §27.9)
        $this->assertSame(ProfileService::documentHash('u1234567'), $doc->document_number_hash);
        $this->assertNotSame(hash('sha256', 'U1234567'), $doc->document_number_hash);   // Güvenlik G-4: anahtarlı özet (HMAC)
        $this->actingAs($this->user)->get("/profiles/{$p->id}/edit")->assertOk()->assertSee('U 1234567')->assertSee('Lefkoşa');

        // Düzenle: pasif, belge numarası değişir, e-posta ve adres silinir; belge tipi zorunlu
        $this->actingAs($this->user)->put("/profiles/{$p->id}", ['last_name' => 'Özcan', 'documents_sent' => '1', 'documents' => [['number' => '123']]])
            ->assertSessionHasErrors('documents.0.type');
        $this->actingAs($this->user)->put("/profiles/{$p->id}", ['last_name' => 'Özcan', 'first_name' => 'Murat', 'active' => '0',
            'documents_sent' => '1', 'documents' => [['id' => $doc->id, 'type' => 'kktc_id', 'number' => '999']]])->assertSessionHasNoErrors();
        $p->refresh();
        $this->assertSame(['Özcan, Murat', 'inactive', 0, 0], [$p->display_name, $p->status, $p->communications()->count(), $p->addresses()->count()]);
        $this->assertSame([$doc->id, 'kktc_id'], [(int) DB::table('pms_profile_identities')->where('profile_id', $p->id)->value('id'), DB::table('pms_profile_identities')->where('profile_id', $p->id)->value('document_type')]);

        // Kara liste: neden zorunlu; belgelerin hepsi kaldırılırsa silinir
        $this->actingAs($this->user)->put("/profiles/{$p->id}", ['last_name' => 'Özcan', 'active' => '1', 'blacklisted' => '1'])->assertSessionHasErrors('blacklist_reason');
        $this->actingAs($this->user)->put("/profiles/{$p->id}", ['last_name' => 'Özcan', 'active' => '1', 'blacklisted' => '1', 'blacklist_reason' => 'Unpaid bill', 'documents_sent' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['blacklisted', 'Unpaid bill', 0], [$p->fresh()->status, $p->fresh()->blacklist_reason, DB::table('pms_profile_identities')->where('profile_id', $p->id)->count()]);
        $this->actingAs($this->user)->get('/profiles?name=Özcan')->assertSee('Blacklisted');
        $this->actingAs($this->user)->get("/profiles/{$p->id}/edit")->assertSee('value="Unpaid bill"', false);
        $this->actingAs($this->user)->get("/profiles/{$p->id}/summary")->assertSee('Unpaid bill');

        // Rezervasyonda profil aramasında kara liste ve nedeni gelir; rezervasyon kartında uyarı
        $found = $this->actingAs($this->user)->getJson('/reservations/profiles?q=Özcan')->assertOk()->json();
        $this->assertSame(['blacklisted', 'Unpaid bill'], [$found[0]['status'], $found[0]['blacklist_reason']]);
        $res = Reservation::query()->where('property_id', $this->property)->firstOrFail();
        $res->update(['profile_id' => $p->id]);
        $this->actingAs($this->user)->get(route('reservations.edit', $res))->assertOk()->assertSee('Blacklisted:')->assertSee('Unpaid bill');

        // Kara listeden çıkınca neden silinir
        $this->actingAs($this->user)->put("/profiles/{$p->id}", ['last_name' => 'Özcan', 'active' => '1', 'blacklisted' => '0', 'blacklist_reason' => 'Unpaid bill'])->assertSessionHasNoErrors();
        $this->assertSame(['active', null], [$p->fresh()->status, $p->fresh()->blacklist_reason]);
    }

    public function test_new_company_and_validation(): void
    {
        $this->actingAs($this->user)->post('/profiles/new/travel_agent', ['company_name' => 'Kıbrıs Tur', 'tax_number' => '1234567890', 'iata_code' => '12345678',
            'commission_pct' => '10,5', 'default_market_segment_id' => DB::table('pms_market_segments')->where('code', 'TA')->value('id'), 'active' => '1'])->assertSessionHasNoErrors();
        $agent = Profile::where('display_name', 'Kıbrıs Tur')->firstOrFail();
        $this->assertSame(['travel_agent', '10.50', 'active'], [$agent->type, (string) $agent->commission_pct, $agent->status]);
        $this->actingAs($this->user)->get('/profiles?type=travel_agent&name=12345678')->assertSee('Kıbrıs Tur');   // IATA ile

        $this->actingAs($this->user)->post('/profiles/new/company', ['status' => 'active'])->assertSessionHasErrors('company_name');
        $this->actingAs($this->user)->post('/profiles/new/individual', ['status' => 'active', 'email' => 'x'])->assertSessionHasErrors(['last_name', 'email']);
        $this->actingAs($this->user)->get('/profiles/new/nope')->assertNotFound();
    }

    public function test_permissions(): void
    {
        $acc = $this->makeUser('ACC');   // görür, düzenleyemez
        $this->actingAs($acc)->get('/profiles')->assertOk()->assertDontSee('Select Profile Type');
        $this->actingAs($acc)->get('/profiles/new/individual')->assertForbidden();
        $this->actingAs($this->makeUser('HKS'))->get('/profiles')->assertForbidden();
    }

    /** SORU-48: birleştirme ayrı yetki; cari hesaplı profilde A/R hakkı da gerekir; onay penceresi taşınacakları sayar. */
    public function test_merge_needs_its_own_permission_and_ar_right(): void
    {
        $roles = fn (string $permission) => DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')
            ->where('p.code', $permission)->orderBy('r.code')->pluck('r.code')->all();
        $this->assertEqualsCanonicalizing(['admin', 'SUP', 'IT1', 'FOM'], $roles('profiles.merge'));

        $guest = Profile::where('last_name', 'Yılmaz')->firstOrFail();
        $foa = $this->makeUser('FOA');
        $this->actingAs($foa)->get('/profiles')->assertOk()->assertDontSee('data-url-merge', false)->assertDontSee('data-action="merge"', false)->assertSee('data-url-edit', false);
        $this->actingAs($foa)->get("/profiles/{$guest->id}/merge")->assertForbidden();
        $this->actingAs($foa)->post("/profiles/{$guest->id}/merge", ['other_id' => $guest->id, 'keep' => 'this'])->assertForbidden();

        $firm = fn (string $name) => Profile::create(['property_id' => $this->property, 'type' => 'company', 'display_name' => $name, 'company_name' => $name, 'status' => 'active']);
        [$keep, $drop] = [$firm('Mavi Tur'), $firm('Mavi Tur')];
        DB::table('pms_reservations')->where('id', DB::table('pms_reservations')->value('id'))->update(['company_profile_id' => $drop->id]);
        $fom = $this->makeUser('FOM');
        $fomRole = DB::table('pms_roles')->where('code', 'FOM')->value('id');
        $ar = DB::table('pms_permissions')->where('code', 'cashiering.ar')->value('id');
        DB::table('pms_role_permissions')->where('role_id', $fomRole)->where('permission_id', $ar)->delete();
        $this->actingAs($fom)->get("/profiles/{$keep->id}/merge")->assertOk()->assertDontSee('data-merge-ar-blocked', false)
            ->assertSee(__('pms.merge.moves_title'))->assertSee('• '.__('pms.merge.moves.reservations').': 1')->assertSee(__('pms.merge.moves_none'));

        DB::table('pms_ar_accounts')->insert(['property_id' => $this->property, 'profile_id' => $drop->id, 'account_number' => 'AR77', 'name' => 'Mavi Tur', 'status' => 'active', 'currency_code' => 'TRY']);
        $this->get("/profiles/{$keep->id}/merge")->assertOk()->assertSee('data-merge-ar-blocked', false);
        $this->post("/profiles/{$keep->id}/merge", ['other_id' => $drop->id, 'keep' => 'this'])->assertSessionHas('error', __('pms.merge.err_ar'));
        $this->assertNull($drop->fresh()->merged_into_id);

        DB::table('pms_role_permissions')->insert(['role_id' => $fomRole, 'permission_id' => $ar]);
        $this->actingAs($fom->fresh())->get("/profiles/{$keep->id}/merge")->assertSee('• '.__('pms.merge.moves.ar_accounts').': 1');
        $this->post("/profiles/{$keep->id}/merge", ['other_id' => $drop->id, 'keep' => 'this'])->assertSessionHas('status');
        $this->assertSame((int) $keep->id, (int) DB::table('pms_ar_accounts')->where('account_number', 'AR77')->value('profile_id'));
    }

    public function test_merge_duplicate_profiles(): void
    {
        $yilmaz = Profile::where('last_name', 'Yılmaz')->firstOrFail();   // içeride, rezervasyonu var
        $this->actingAs($this->user)->post('/profiles/new/individual', ['last_name' => 'Yılmaz', 'first_name' => 'Ahmet', 'active' => '1', 'duplicates_confirmed' => '1', 'email' => 'ahmet@example.com',
            'birth_date' => '01.02.1975', 'language_code' => 'en', 'documents_sent' => '1', 'documents' => [['type' => 'passport', 'number' => 'P123']]])->assertSessionHasNoErrors();
        $dup = Profile::where('last_name', 'Yılmaz')->where('id', '!=', $yilmaz->id)->firstOrFail();
        $folio = DB::table('pms_folios')->whereNotNull('reservation_id')->value('id');
        DB::table('pms_folios')->where('id', $folio)->update(['payee_profile_id' => $dup->id]);

        $html = $this->actingAs($this->user)->get("/profiles/{$yilmaz->id}/merge")->assertOk()->getContent();
        $this->assertStringContainsString('Possible duplicates', $html);
        $this->assertStringContainsString('#'.$dup->id, $html);
        $this->assertStringContainsString('same name', $html);

        $resCount = DB::table('pms_reservations')->where('profile_id', $yilmaz->id)->count();
        $this->actingAs($this->user)->post("/profiles/{$yilmaz->id}/merge", ['other_id' => $dup->id, 'keep' => 'this'])->assertRedirect()->assertSessionHas('status');

        $dup->refresh();
        $yilmaz->refresh();
        $this->assertSame([(int) $yilmaz->id, 'merged'], [(int) $dup->merged_into_id, $dup->status]);
        $this->assertSame('1975-02-01', $yilmaz->birth_date->toDateString());   // boş alan dolduruldu
        $this->assertSame($yilmaz->id, (int) DB::table('pms_profile_communications')->where('value', 'ahmet@example.com')->value('profile_id'));
        $this->assertSame($yilmaz->id, (int) DB::table('pms_profile_identities')->where('document_type', 'passport')->value('profile_id'));
        $this->assertSame($yilmaz->id, (int) DB::table('pms_folios')->where('id', $folio)->value('payee_profile_id'));
        $this->assertSame($resCount, DB::table('pms_reservations')->where('profile_id', $yilmaz->id)->count());
        $this->actingAs($this->user)->get('/profiles?name=Yılmaz')->assertDontSee('#'.$dup->id);

        // Tekrar ya da farklı tip birleştirilemez
        $this->actingAs($this->user)->post("/profiles/{$yilmaz->id}/merge", ['other_id' => $dup->id, 'keep' => 'this'])->assertSessionHas('error');
        $company = Profile::where('type', 'company')->firstOrFail();
        $this->actingAs($this->user)->post("/profiles/{$yilmaz->id}/merge", ['other_id' => $company->id, 'keep' => 'this'])->assertSessionHas('error');

        // Düşük w (Varsayılan (Suite8)): birleştirilmiş profil salt okunur, yaşayan profile bağlantı; yazma 403, seçilemez (422)
        $html = $this->actingAs($this->user)->get("/profiles/{$dup->id}/edit")->assertOk()->assertSee('data-profile-merged', false)
            ->assertSee('data-profile-survivor="'.$yilmaz->id.'"', false)->assertDontSee('data-hotkey="f10 ctrl+enter"', false)->getContent();
        $this->assertMatchesRegularExpression('/<fieldset class="contents"\s+disabled/', $html);
        $this->actingAs($this->user)->put("/profiles/{$dup->id}", ['last_name' => 'Değişti', 'active' => '1'])->assertForbidden();
        $this->assertSame('Yılmaz', $dup->fresh()->last_name);
        $this->actingAs($this->user)->post("/profiles/{$dup->id}/extras/preference", ['code' => 'X'])->assertForbidden();
        $r = Reservation::where('profile_id', $yilmaz->id)->firstOrFail();
        $this->actingAs($this->user)->put("/reservations/{$r->id}", [
            'profile_id' => $dup->id, 'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults,
            'children' => $r->children, 'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none', 'company_profile_id' => $dup->id,
        ])->assertSessionHasErrors(['profile_id', 'company_profile_id']);
        $this->assertSame($yilmaz->id, (int) $r->fresh()->profile_id);
    }

    /** Güvenlik G-4: APP_KEY değişince pms:rehash-documents özetleri yeniden hesaplar; belge numarasıyla arama yine bulur. */
    public function test_rehash_documents_after_key_change(): void
    {
        $p = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Anahtar', 'display_name' => 'Anahtar', 'status' => 'active']);
        DB::table('pms_profile_identities')->insert(['profile_id' => $p->id, 'document_type' => 'passport', 'document_number' => Crypt::encryptString('K7654321'),
            'document_number_hash' => hash('sha256', 'K7654321'), 'created_at' => now(), 'updated_at' => now()]);   // göç öncesi düz özet
        $this->artisan('pms:rehash-documents')->assertSuccessful();
        $this->assertSame(ProfileService::documentHash('K7654321'), DB::table('pms_profile_identities')->where('profile_id', $p->id)->value('document_number_hash'));
        $this->actingAs($this->user)->getJson('/reservations/profiles?q=K7654321')->assertOk()->assertJsonFragment(['id' => $p->id]);
    }

    /** SORU-39: adres boşaltılıp kaydedilince silinir (ülke seçili kalsa da metni gider), eski hâli izde; Fidelio aktarımı geri getirmez. */
    public function test_an_emptied_address_is_removed_traced_and_not_restored_by_the_import(): void
    {
        $row = ['PROFILE_ID' => '7001', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00',
            'STREET1' => 'Eski Sokak 1', 'STREET3' => 'Kat 3', 'CITY' => 'Girne', 'ZIPCODE' => '99300', 'COUNTRY' => 'TR'];
        $import = fn () => app(FidelioImporter::class)->importFrom('profiles', $this->property, [$row], 'test');
        $import();
        $id = (int) DB::table('pms_profiles')->where('legacy_id', '7001')->value('id');
        $address = fn () => (array) DB::table('pms_profile_addresses')->where('profile_id', $id)->first(['line1', 'line3', 'city', 'postal_code', 'country_code']);
        $traces = fn () => DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $id)->where('action', 'row_deleted')->orderBy('id')->pluck('old_values')
            ->map(fn ($v) => json_decode($v, true)['pms_profile_addresses'][0])->all();
        $save = fn (array $a) => $this->actingAs($this->user)->put(route('profiles.update', $id), ['type' => 'individual', 'last_name' => 'KAYA', 'first_name' => 'AYSE', 'address' => $a])
            ->assertSessionHasNoErrors()->assertRedirect();
        $empty = ['line1' => '', 'line2' => '', 'postal_code' => '', 'city' => '', 'state' => '', 'country_code' => ''];

        // Bir alan boşaltılır: yalnız o boşalır
        $save(['line1' => 'Eski Sokak 1', 'city' => 'Girne', 'country_code' => 'TR'] + $empty);
        $this->assertSame(['line1' => 'Eski Sokak 1', 'line3' => 'Kat 3', 'city' => 'Girne', 'postal_code' => null, 'country_code' => 'TR'], $address());
        $this->assertSame(['99300'], array_column($traces(), 'postal_code'));
        // Metin boşaltılır, ülke seçili kalır: ekranda görünmeyen üçüncü satır da gider
        $save(['country_code' => 'TR'] + $empty);
        $this->assertSame(['line1' => null, 'line3' => null, 'city' => null, 'postal_code' => null, 'country_code' => 'TR'], $address());
        $this->assertSame(['Eski Sokak 1', 'Kat 3', 'Girne'], [$traces()[1]['line1'], $traces()[1]['line3'], $traces()[1]['city']]);
        $import();
        $this->assertNull($address()['line1'], 'aktarım boşaltılan adresi geri getirmez');
        // Hepsi boş: adres silinir
        $save($empty);
        $this->assertSame([], $address());
        $this->assertCount(3, $traces());
        $import();
        $this->assertSame([], $address(), 'aktarım silinen adresi geri getirmez');
        $save($empty);
        $this->assertCount(3, $traces(), 'boş adres iz bırakmaz');
    }
}
