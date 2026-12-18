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
        // Bağlantı düz metne döner; yetkili kullanıcıda bağlantı kalır
        $this->get('/settings/audit-log')->assertSee('data-no-access', false);
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($admin)->get('/settings/audit-log')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/reservations/\d+"#', $html);
        $this->assertStringNotContainsString('data-no-access', $html);
    }
}
