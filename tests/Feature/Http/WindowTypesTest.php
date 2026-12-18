<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19 / 6: folyo pencere tipleri (Suite8 Billing Window Types) — varsayılanlar, pencere tipi ve ödeyen, ekranlar. */
class WindowTypesTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
    }

    public function test_new_window_gets_type_and_payee_from_type(): void
    {
        $this->assertSame(['GST' => 1, 'CMP' => 2, 'EXT' => 3, 'AGT' => 4], DB::table('pms_window_types')->where('property_id', $this->property)
            ->orderBy('window')->pluck('window', 'code')->map(fn ($w) => (int) $w)->all());
        $company = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'display_name' => 'Kıbrıs Ltd', 'company_name' => 'Kıbrıs Ltd']);
        $this->res->update(['company_profile_id' => $company, 'agent_profile_id' => null]);
        $folios = app(FolioService::class);

        $w2 = $folios->window($this->res->fresh(), 2);
        $w3 = $folios->window($this->res->fresh(), 3);
        $w4 = $folios->window($this->res->fresh(), 4);
        $type = fn ($f) => DB::table('pms_window_types')->where('id', $f->window_type_id)->value('code');
        $this->assertSame(['CMP', $company], [$type($w2), (int) $w2->payee_profile_id]);
        $this->assertSame(['EXT', (int) $this->res->profile_id], [$type($w3), (int) $w3->payee_profile_id]);
        $this->assertSame(['AGT', (int) $this->res->profile_id], [$type($w4), (int) $w4->payee_profile_id]);   // acente yok: misafir
        $this->assertSame('GST', $type($this->res->folios()->where('window', 1)->first()));                     // girişte açılan 1. pencere

        // Ekranlar: kod tablosu, kasa pencere sekmeleri, kartta yönlendirme hedefi
        $this->actingAs($this->admin)->get('/settings/codes/window_types')->assertOk()->assertSee('CMP')->assertSee('Company');
        $this->actingAs($this->admin)->get("/folios/reservations/{$this->res->id}?window=2")->assertOk()->assertSee('data-window-type', false);
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->assertOk()->assertSee('Window 4 · ', false);
    }

    public function test_system_window_type_names_follow_the_user_language_unless_renamed(): void
    {
        // Düşük m: sistemin kurduğu tip adı (Türkçe) değiştirilmediyse kullanıcının dilinde; otelin verdiği ad olduğu gibi
        $this->app->setLocale('en');
        $this->assertSame([1 => 'Guest', 2 => 'Company', 3 => 'Extra', 4 => 'Agent'], FolioService::windowTypeNames($this->property)->all());
        $this->assertStringContainsString('Window 2 · Company', $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->getContent());
        $this->assertMatchesRegularExpression('/data-window-type>Company</', $this->actingAs($this->admin)->get("/folios/reservations/{$this->res->id}")->getContent());
        $this->app->setLocale('tr');
        $this->assertSame('Şirket', FolioService::windowTypeNames($this->property)[2]);
        DB::table('pms_window_types')->where('property_id', $this->property)->where('code', 'CMP')->update(['name' => 'Firma hesabı']);
        $this->app->setLocale('en');
        $this->assertSame('Firma hesabı', FolioService::windowTypeNames($this->property)[2]);
    }
}
