<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\RouteAccess;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Düşük q: kullanıcının açamayacağı ekrana bağlantı verilmez (düz metin). Muhasebe kullanıcısı (ACC, test kullanıcısı QACC gibi) ana ekranı,
 * değişiklik kaydını ve finans ayarlarını gezer; sayfalardaki hiçbir uygulama içi bağlantı 403 veren rotaya gitmez.
 */
class LinkPermissionTest extends DomainTestCase
{
    /** @return list<string> sayfadaki uygulama içi GET bağlantıları */
    private function links(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"#]+)"/i', $html, $m);
        $base = rtrim(config('app.url'), '/');

        return array_values(array_unique(array_filter(array_map(fn ($h) => html_entity_decode($h), $m[1]),
            fn ($h) => str_starts_with($h, '/') || str_starts_with($h, $base))));
    }

    /** Düşük x (Varsayılan (Suite8)): yetkisi olmayan menü maddesi gizlenir ("Sırası gelince açılacak" yazmaz); maddesi kalmayan menü de. */
    public function test_menu_hides_entries_without_permission(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $u = User::create(['username' => 'QACC', 'name' => 'QA muhasebe', 'email' => 'qacc@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($u);
        $html = $this->get('/settings/commission-codes')->assertOk()->getContent();
        preg_match('/<nav[^>]*aria-label="Menu".*?<\/nav>/s', $html, $nav);
        $this->assertNotEmpty($nav);
        $this->assertStringNotContainsString('Not available yet', $nav[0]);
        $this->assertStringNotContainsString('Sırası gelince', $nav[0]);
        $this->assertStringNotContainsString('<span title=', $nav[0]);
        $this->assertStringNotContainsString('>'.__('pms.menu.users').'<', $nav[0]);   // Ayarlar → Kullanıcılar yetkisi yok
        foreach ($this->links($nav[0]) as $href) {
            $this->assertTrue(RouteAccess::allowsUrl($href), $href);
        }
    }

    public function test_accounting_user_sees_no_link_to_a_forbidden_screen(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $u = User::create(['username' => 'QACC', 'name' => 'QA muhasebe', 'email' => 'qacc@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($u);

        // Ana ekran, değişiklik kaydı ve finans ayarları: ayar ağacındaki (Ayarlar) parametresiz ekranlardan kullanıcının açabildikleri
        $pages = ['/', '/settings/audit-log'];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), 'settings/') && ! str_contains($route->uri(), '{')
                && RouteAccess::permissions($route) !== [] && RouteAccess::allowsUrl('/'.$route->uri())) {
                $pages[] = '/'.$route->uri();
            }
        }
        $this->assertContains('/settings/commission-codes', $pages);   // finans ayarları
        // Rezervasyona bağlantı veren ön büro / blok / kasa listeleri (HATA: uyandırma ve blok üye listesi 403 veren karta gidiyordu)
        $stay = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->whereNotNull('room_id')->first();
        DB::table('pms_wakeup_calls')->insert(['property_id' => $this->property, 'reservation_id' => $stay->id, 'room_id' => $stay->room_id,
            'call_at' => '2026-12-02 07:00:00', 'status' => 'pending', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'code' => 'QBLK', 'name' => 'QA blok', 'profile_id' => $stay->profile_id,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-05', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_reservations')->where('id', $stay->id)->update(['block_id' => $block]);
        $pages = array_merge($pages, ['/wake-up?date=02.12.2026', "/blocks/{$block}", '/room-moves', '/cashier/credit-limits', '/room-rack']);
        $bad = [];
        foreach ($pages as $page) {
            $res = $this->get($page);
            if ($res->status() !== 200) {
                continue;   // dosya / yönlendirme
            }
            foreach ($this->links($res->getContent()) as $href) {
                if (! RouteAccess::allowsUrl($href)) {
                    $bad[] = $page.' → '.$href;
                }
            }
        }
        $this->assertSame([], $bad);
        $this->get('/wake-up?date=02.12.2026')->assertOk()->assertSee('data-no-access', false);
        $this->get("/blocks/{$block}")->assertOk()->assertSee($stay->confirmation_number)->assertSee('data-no-access', false);
        $this->assertStringNotContainsString('"card":', $this->get('/room-rack')->assertOk()->assertSee('data-actions', false)->getContent());   // oda planı menüsünde "Kart" yok
        // Bağlantı düz metne döner; yetkili kullanıcıda bağlantı kalır
        $this->get('/settings/audit-log')->assertSee('data-no-access', false);
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($admin)->get('/settings/audit-log')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/reservations/\d+"#', $html);
        $this->assertStringNotContainsString('data-no-access', $html);
    }
}
