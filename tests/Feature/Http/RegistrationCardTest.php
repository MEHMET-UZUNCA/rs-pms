<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** EKSIK-68: kayıt kartı — tek rezervasyon ve günün gelişleri, şablon (dil, yer tutucu, kaçışlama), belge numarası maskesi, basım kaydı. */
class RegistrationCardTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
    }

    public function test_unreadable_document_number_prints_a_marker_not_an_empty_field(): void
    {
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['language_code' => 'tr']);
        DB::table('pms_profile_identities')->insert(['profile_id' => $this->res->profile_id, 'document_type' => 'passport',
            'document_number' => (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('U12345678'),
            'document_number_hash' => 'eski', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card")->assertOk()
            ->assertSee('data-doc-unreadable', false)->assertSee(__('pms.prof.doc_unreadable', [], 'tr'));
        $this->actingAs($this->admin)->get("/profiles/{$this->res->profile_id}/edit")->assertOk()->assertSee('data-doc-unreadable', false);
    }

    public function test_single_card_uses_template_with_fields_and_document_number_setting(): void
    {
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['language_code' => 'tr']);
        DB::table('pms_profile_identities')->insert(['profile_id' => $this->res->profile_id, 'document_type' => 'passport', 'document_number' => Crypt::encryptString('U12345678'),
            'document_number_hash' => ProfileService::documentHash('U12345678'), 'created_at' => now(), 'updated_at' => now()]);
        // varsayılan şablon kaydı: HTML işlenmez, yer tutucu dolar
        $this->actingAs($this->admin)->post('/settings/document-templates', ['type' => 'registration_card', 'language_code' => 'tr', 'name' => 'Standart',
            'is_default' => '1', 'body' => "Sayın {guest_name}, oda {room} <script>x</script>\nİkinci satır"])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/settings/document-templates')->assertOk()->assertSee('data-document-templates', false)->assertSee('Standart');

        $html = $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card")->assertOk()->getContent();
        $this->assertStringContainsString('data-registration-card="'.$this->res->id.'"', $html);
        $this->assertStringContainsString('Sayın '.e($this->res->profile->display_name), $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;<br>', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
        // SORU-30, Varsayılan (Suite8): basılı kartta belge numarası tam; ayarla yalnız son 4 hane
        $this->assertStringContainsString('U12345678', $html);
        $this->assertSame(1, DB::table('pms_documents')->where('documentable_id', $this->res->id)->where('type', 'registration_card')->count());
        GlobalSettings::save($this->property, 'registration_card', ['mask_document_no' => true], null);
        $masked = $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card")->assertOk()->getContent();
        $this->assertStringContainsString('•••••5678', $masked);
        $this->assertStringNotContainsString('U12345678', $masked);

        // istenen dilde şablon yoksa Türkçe şablon, o da yoksa yerleşik metin
        DB::table('pms_document_templates')->where('language_code', 'en')->delete();   // ModuleDefaultsSeeder'in standart EN şablonu
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card?lang=en")->assertOk()->assertSee('Sayın', false)->assertSee('Guest signature');
        DB::table('pms_document_templates')->delete();
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card?lang=en")->assertOk()->assertSee('I confirm that the details above are correct.');
        $this->actingAs($this->admin)->get('/reservations/'.$this->res->id)->assertOk()->assertSee('data-registration-card-link', false);
    }

    public function test_title_follows_card_language_and_unknown_placeholders_print_empty(): void
    {
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['language_code' => 'en']);
        $this->actingAs($this->admin)->post('/settings/document-templates', ['type' => 'registration_card', 'language_code' => 'en', 'name' => 'Std',
            'is_default' => '1', 'body' => 'Dear {guest_name} {unknown_field} end'])->assertSessionHasNoErrors();

        $html = $this->actingAs($this->admin)->withSession(['locale' => 'tr'])->get("/reservations/{$this->res->id}/registration-card")->assertOk()->getContent();
        $this->assertStringContainsString('REGISTRATION CARD', $html);
        $this->assertStringNotContainsString('{unknown_field}', $html);
        $this->assertStringContainsString(e($this->res->profile->display_name).'  end', $html);
    }

    /** Standart metin (ödeme sorumluluğu, kurallar, kişisel veriler) TR / EN şablon olarak açılır; düzenlenmiş şablona dokunulmaz. */
    public function test_module_defaults_seed_standard_templates_once(): void
    {
        $this->seed(ModuleDefaultsSeeder::class);
        $this->seed(ModuleDefaultsSeeder::class);
        $rows = DB::table('pms_document_templates')->where('property_id', $this->property)->where('type', 'registration_card')->orderBy('language_code')->get();
        $this->assertSame(['en', 'tr'], $rows->pluck('language_code')->all());

        $hotel = (string) DB::table('pms_properties')->where('id', $this->property)->value('name');
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card?lang=tr")->assertOk()
            ->assertSee('KİŞİSEL VERİLER')->assertSee('ÖDEME')->assertSee($hotel.' tarafından işlenir', false)->assertDontSee('{hotel}', false);
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/registration-card?lang=en")->assertOk()->assertSee('PERSONAL DATA')->assertSee('Guest signature');

        DB::table('pms_document_templates')->where('language_code', 'tr')->update(['body' => 'Otelin kendi metni']);
        $this->seed(ModuleDefaultsSeeder::class);
        $this->assertSame('Otelin kendi metni', DB::table('pms_document_templates')->where('type', 'registration_card')->where('language_code', 'tr')->sole()->body);
    }

    public function test_batch_prints_confirmed_arrivals_of_the_date(): void
    {
        $date = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'confirmed')->orderBy('arrival_date')->value('arrival_date');
        $this->assertNotNull($date);
        $expected = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'confirmed')->whereDate('arrival_date', $date)->pluck('id');
        $day = Carbon::parse($date)->format('d.m.Y');
        $html = $this->actingAs($this->admin)->get('/registration-cards?date='.$day)->assertOk()->getContent();
        $this->assertSame($expected->count(), substr_count($html, 'data-registration-card="'));
        $this->assertGreaterThan(1, $expected->count());
        $this->assertSame($expected->count(), substr_count($html, 'data-doc-logo'));   // her kart ayrı misafire verilir: logo hepsinde
        $this->assertSame($expected->count(), DB::table('pms_documents')->where('type', 'registration_card')->count());
        $this->assertStringNotContainsString('data-registration-card="'.$this->res->id.'"', $html);   // içerideki misafir gelişler listesinde yok
        $this->actingAs($this->admin)->get('/registration-cards?date=01.01.2030')->assertOk()->assertSee(__('pms.regc.none'));
    }
}
