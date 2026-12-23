<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\BackgroundServices;
use App\Support\GlobalSettings;
use App\Support\Heartbeat;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Ayarlar → Genel ayarlar (Fidelio Global Settings) ve etkileri. */
class GlobalSettingsTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_every_tab_opens_with_fidelio_defaults_and_saves(): void
    {
        foreach (['generic', 'billing', 'ar', 'night_audit', 'profile'] as $tab) {
            $this->actingAs($this->user)->get('/settings/general?tab='.$tab)->assertOk()->assertSee('data-global-settings="'.$tab.'"', false);
        }
        $this->assertSame(1000.0, (float) GlobalSettings::value($this->property, 'billing', 'posting_warning_limit'));
        $this->assertSame('COG', GlobalSettings::value($this->property, 'billing', 'fa_default_market'));

        $this->actingAs($this->user)->post('/settings/general/generic', ['name' => 'Rocks Hotel & Casino', 'address' => 'Kordon Boyu', 'city' => 'Girne', 'country_code' => 'CY',
            'phone' => '+90 392 650 0400', 'email' => 'info@rockshotel.com', 'website' => 'www.rockshotel.com', 'tax_office' => 'Girne', 'tax_number' => 'MS 7715',
            'zip' => '9000', 'fax' => '+90 392 650 0404', 'startup_language' => 'en', 'first_day_of_week' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['Kordon Boyu', 'MS 7715'], [DB::table('pms_properties')->where('id', $this->property)->value('address'), DB::table('pms_properties')->where('id', $this->property)->value('tax_number')]);
        $this->assertSame('+90 392 650 0404', GlobalSettings::value($this->property, 'generic', 'fax'));

        $this->actingAs($this->user)->post('/settings/general/billing', ['max_open_windows' => 2, 'fiscal_year_start_month' => 1, 'fiscal_year_start_day' => 1,
            'posting_warning_limit' => '2.500,00', 'fa_default_market' => 'CAS', 'checkout_without_closing_folio' => 1])->assertSessionHasNoErrors();
        $this->assertSame([2500.0, 'CAS', false, true], [(float) GlobalSettings::value($this->property, 'billing', 'posting_warning_limit'),
            GlobalSettings::value($this->property, 'billing', 'fa_default_market'), GlobalSettings::value($this->property, 'billing', 'auto_fa_on_checkout'),
            GlobalSettings::value($this->property, 'billing', 'checkout_without_closing_folio')]);
        $this->actingAs($this->user)->post('/settings/general/billing', ['fa_default_market' => 'XXX'])->assertSessionHasErrors('fa_default_market');
        $this->actingAs($this->user)->get('/financial-accounts/new')->assertOk()->assertSee('value="'.DB::table('pms_market_segments')->where('code', 'CAS')->value('id').'" selected', false);
    }

    public function test_night_audit_stops_for_in_house_guest_without_nationality(): void
    {
        $r = Reservation::where('status', 'in_house')->firstOrFail();
        DB::table('pms_profiles')->where('id', $r->profile_id)->update(['nationality_code' => null]);
        $pre = app(NightAuditService::class)->preview($this->property);
        $this->assertSame('block', $pre['missing_country']['severity']);
        $this->assertContains($r->confirmation_number, $pre['missing_country']['items']->pluck('confirmation_number')->all());
        GlobalSettings::save($this->property, 'night_audit', ['country_mandatory' => false], null);
        $this->assertArrayNotHasKey('missing_country', app(NightAuditService::class)->preview($this->property));
    }

    public function test_profile_defaults_and_cron_lines(): void
    {
        $html = $this->actingAs($this->user)->get('/profiles/new/individual')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="tr" selected>/', $html);
        $this->assertMatchesRegularExpression('/<option value="TR" selected>/', $html);
        $this->actingAs($this->user)->get('/settings/interfaces')->assertOk()->assertSee('pms:interface-listen --kind=pbx')->assertSee('data-cron-line', false);
        $this->actingAs($this->user)->get('/settings/scheduled-tasks')->assertOk()->assertSee('schedule:run');
    }

    public function test_services_page_lists_crontab_and_status(): void
    {
        Heartbeat::beat('scheduler', 0);
        $html = $this->actingAs($this->user)->get('/settings/services')->assertOk()->assertSee('data-crontab', false)->getContent();
        foreach (['schedule:run', 'queue:work database', 'pms:simphony-listen', 'pms:interface-listen --kind=pbx', 'pms:interface-listen --kind=tv'] as $cmd) {
            $this->assertStringContainsString($cmd, $html);
        }
        $this->assertMatchesRegularExpression('/data-service="scheduler" data-state="running"/', $html);
        $this->assertMatchesRegularExpression('/data-service="queue" data-state="stopped"/', $html);
        $this->assertMatchesRegularExpression('/data-service="interface-pbx" data-state="not_needed"/', $html);   // santral arayüzü kapalı
        $this->travel(5)->minutes();
        $this->assertMatchesRegularExpression('/data-service="scheduler" data-state="stopped"/', $this->actingAs($this->user)->get('/settings/services')->getContent());
    }

    /**
     * Canlı: .env QUEUE_CONNECTION=redis, crontab işçisi database dinliyordu. Ekran crontab satırını uygulamanın bağlantısıyla verir ve
     * çalışan işçi başka bağlantıdaysa nedeni ve çözümü yazar.
     */
    public function test_services_page_reports_a_worker_on_the_wrong_queue_connection(): void
    {
        config(['queue.default' => 'redis']);
        $html = $this->actingAs($this->user)->get('/settings/services')->assertOk()->getContent();
        $this->assertStringContainsString('queue:work redis --sleep=3', $html);
        $this->assertStringNotContainsString('data-queue-mismatch', $html);   // işçi sinyali yok: uyuşmazlık denmez

        Heartbeat::beat(BackgroundServices::WORKER.'database', 0);
        $this->actingAs($this->user)->get('/settings/services')->assertOk()
            ->assertSee('data-queue-mismatch', false)
            ->assertSee(__('pms.services.mismatch', ['expected' => 'redis', 'listening' => 'database']))
            ->assertSee('queue:work redis')
            ->assertSee('pkill -u pms -f queue:work');

        Heartbeat::beat(BackgroundServices::WORKER.'redis', 0);   // doğru işçi de var: uyarı yok
        $this->assertStringNotContainsString('data-queue-mismatch', $this->actingAs($this->user)->get('/settings/services')->getContent());
    }
}
