<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\RouteAccess;
use App\Support\SetupMenu;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class SetupCatalogTest extends DomainTestCase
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

    public function test_screens_open_and_tree_links_are_active(): void
    {
        foreach (['/settings/rate-categories' => 'categories', '/settings/seasons' => 'seasons', '/settings/packages' => 'packages',
            '/settings/department-groups' => 'groups', '/settings/taxes' => 'taxes', '/settings/payment-types' => 'payment-types'] as $url => $key) {
            $html = $this->actingAs($this->user)->get($url)->assertOk()->assertSee('data-catalog="'.$key.'"', false)->getContent();
            $this->assertStringNotContainsString('<span class="is-soon">', $html);   // ağaçta soluk ekran kalmadı
        }
    }

    /** H2-10: fiyat kısıtları Fiyat yönetiminde; promosyon, politikalar, değişiklik kaydı, geçiş merkezi, tarama klasörü ağaçta; yalnız açılabilen ekran. */
    public function test_setup_tree_groups_and_permissions(): void
    {
        $tree = function (User $u): array {
            $html = $this->actingAs($u)->get('/settings/taxes')->getContent();
            $nav = (string) strstr((string) strstr($html, 'data-setup-tree'), '</nav>', true);
            preg_match_all('/<div[^>]*>\s*([^<]+?)\s*<\/div>|data-tree-item="([^"]+)"/', $nav, $m, PREG_SET_ORDER);
            $out = [];
            $group = null;
            foreach ($m as $x) {
                if (($x[2] ?? '') === '') {
                    $group = trim(html_entity_decode($x[1]));
                } else {
                    $out[$x[2]] = $group;
                }
            }

            return [$out, $nav];
        };
        [$items, $nav] = $tree($this->user);
        $this->assertSame(__('pms.setup.rate_management'), $items['setup.rate-restrictions.index']);
        $this->assertSame(__('pms.setup.rate_management'), $items['setup.promotions.index']);
        $this->assertSame(__('pms.setup.reservation'), $items['setup.policies.index']);
        $this->assertSame(__('pms.setup.system'), $items['setup.audit'] ?? null);
        foreach (['setup.migration', 'setup.fidelio-sync', 'setup.simphony', 'setup.scan-inbox'] as $r) {
            $this->assertSame(__('pms.setup.interfaces'), $items[$r] ?? null, $r);
        }
        $this->assertStringNotContainsString('data-no-access', $nav);
        $this->assertStringContainsString('is-current', $nav);   // Vergiler seçili

        // Yalnız vergi / departman yetkisi olan kullanıcı: ağaçta yalnız açabildiği ekranlar
        $role = DB::table('pms_roles')->insertGetId(['code' => 'TXO', 'name' => 'Vergi']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'setup.transaction_codes')->value('id')]);
        $u = User::create(['username' => 'TXO', 'name' => 'TXO', 'email' => 'txo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $role]);
        [$limited, $nav] = $tree($u);
        $this->assertArrayHasKey('setup.taxes.index', $limited);
        foreach (['setup.audit', 'setup.migration', 'setup.promotions.index', 'setup.users.index', 'setup.rate-restrictions.index'] as $r) {
            $this->assertArrayNotHasKey($r, $limited, $r);
        }
        $this->assertStringNotContainsString(__('pms.setup.rate_management'), $nav);   // boş grup başlığı yok
        preg_match_all('/href="([^"]+)"/', $nav, $h);
        foreach ($h[1] as $href) {
            $this->assertTrue(RouteAccess::allowsUrl(html_entity_decode($href)), $href);
        }
    }

    public function test_rate_categories_and_seasons_with_non_overlapping_dates(): void
    {
        $this->actingAs($this->user)->post('/settings/rate-categories', ['code' => 'y2028', 'name' => '2028 Fiyatları'])->assertSessionHas('status');
        $this->assertTrue(DB::table('pms_rate_categories')->where('code', 'Y2028')->exists());
        $used = DB::table('pms_rate_codes')->whereNotNull('rate_category_id')->value('rate_category_id');
        $this->actingAs($this->user)->delete("/settings/rate-categories/{$used}")->assertSessionHas('error');

        $this->actingAs($this->user)->post('/settings/seasons', ['code' => 'high', 'name' => 'Yüksek sezon', 'color' => '#ff0000'])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/settings/seasons', ['code' => 'low', 'name' => 'Düşük sezon'])->assertSessionHas('status');
        $high = DB::table('pms_seasons')->where('code', 'HIGH')->value('id');
        $low = DB::table('pms_seasons')->where('code', 'LOW')->value('id');
        $this->actingAs($this->user)->post("/settings/seasons/{$high}/dates", ['date_from' => '01.06.2027', 'date_to' => '31.08.2027'])->assertSessionHas('status');
        $this->actingAs($this->user)->post("/settings/seasons/{$low}/dates", ['date_from' => '15.08.2027', 'date_to' => '30.09.2027'])->assertSessionHas('error');   // çakışma
        $this->actingAs($this->user)->post("/settings/seasons/{$low}/dates", ['date_from' => '01.09.2027', 'date_to' => '30.09.2027'])->assertSessionHas('status');
        $this->assertSame(2, DB::table('pms_season_dates')->count());
        // Düşük r: çözülemeyen tarih (date kuralını geçen "next monday" gibi) ham olarak kaydedilmez, 422
        $this->actingAs($this->user)->post("/settings/seasons/{$low}/dates", ['date_from' => 'next monday', 'date_to' => '30.10.2027'])->assertSessionHasErrors('date_from');
        $this->assertSame(2, DB::table('pms_season_dates')->count());
        $this->actingAs($this->user)->delete("/settings/seasons/{$low}")->assertSessionHas('status');
        $this->assertSame(1, DB::table('pms_season_dates')->count());
    }

    public function test_packages_and_elements(): void
    {
        $this->actingAs($this->user)->post('/settings/packages', ['code' => 'ubb', 'name' => 'Ultra Breakfast', 'type' => 'board', 'posting_rhythm' => 'every_night',
            'is_included_in_rate' => 1, 'includes_breakfast' => 1])->assertRedirect();
        $pkg = DB::table('pms_packages')->where('code', 'UBB')->first();
        $this->assertSame([1, 0], [(int) $pkg->includes_breakfast, (int) $pkg->includes_dinner]);
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '110')->value('id');
        $this->actingAs($this->user)->post("/settings/packages/{$pkg->id}/elements", ['transaction_code_id' => $code, 'calc' => 'per_person', 'amount_adult' => '17,50', 'amount_child' => '8'])
            ->assertSessionHas('status');
        $this->assertEquals(17.5, (float) DB::table('pms_package_elements')->where('package_id', $pkg->id)->value('amount_adult'));
        $this->actingAs($this->user)->get("/settings/packages?package={$pkg->id}")->assertSee('data-package-elements', false)->assertSee('110 ');
        // Harcama hakkı: outlet ve kullanılmayan kısım (varsayılan: otelde kalır)
        $this->assertSame('forfeit', DB::table('pms_package_elements')->where('package_id', $pkg->id)->value('allowance_unused'));
        $outlet = DB::table('pms_outlets')->insertGetId(['property_id' => $this->property, 'code' => 'ALW', 'name' => 'Alw Bar', 'created_at' => now(), 'updated_at' => now()]);
        $element = DB::table('pms_package_elements')->where('package_id', $pkg->id)->value('id');
        $this->actingAs($this->user)->put("/settings/packages/{$pkg->id}/elements/{$element}", ['transaction_code_id' => $code, 'calc' => 'per_room', 'amount_adult' => '300',
            'amount_child' => '0', 'is_allowance' => 1, 'outlet_id' => $outlet, 'allowance_unused' => 'credit'])->assertSessionHas('status');
        $row = DB::table('pms_package_elements')->where('id', $element)->first();
        $this->assertSame([1, $outlet, 'credit'], [(int) $row->is_allowance, (int) $row->outlet_id, $row->allowance_unused]);
        $this->actingAs($this->user)->get("/settings/packages?package={$pkg->id}")->assertSee('ALW Alw Bar');
        $payment = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->value('id');
        $this->actingAs($this->user)->post("/settings/packages/{$pkg->id}/elements", ['transaction_code_id' => $payment, 'calc' => 'per_room', 'amount_adult' => 1, 'amount_child' => 0])
            ->assertSessionHasErrors('transaction_code_id');   // ödeme kodu paket elemanı olamaz
        $used = DB::table('pms_rate_codes')->whereNotNull('package_id')->value('package_id');
        if ($used) {
            $this->actingAs($this->user)->delete("/settings/packages/{$used}")->assertSessionHas('error');
        }
        $this->actingAs($this->user)->delete("/settings/packages/{$pkg->id}")->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_package_elements')->where('package_id', $pkg->id)->count());
    }

    public function test_groups_taxes_and_payment_types(): void
    {
        $main = DB::table('pms_transaction_code_groups')->where('code', '20')->value('id');
        $this->actingAs($this->user)->post('/settings/department-groups', ['code' => '21', 'name' => 'Restoran yiyecek', 'type' => 'revenue', 'parent_id' => $main])->assertSessionHas('status');
        $this->assertSame((int) $main, (int) DB::table('pms_transaction_code_groups')->where('code', '21')->value('parent_id'));
        $this->actingAs($this->user)->delete("/settings/department-groups/{$main}")->assertSessionHas('error');   // alt grubu var

        // Kayıtlarda kullanılmış vergi: oran değişmez, bitiş tarihi verilebilir
        $tax = DB::table('pms_taxes')->whereIn('id', DB::table('pms_posting_taxes')->select('tax_id'))->first() ?? DB::table('pms_taxes')->where('code', 'VAT5')->first();
        DB::table('pms_posting_taxes')->where('tax_id', $tax->id)->exists() || $this->markTestIncomplete('demo verisinde vergili kayıt yok');
        $base = ['code' => $tax->code, 'name' => $tax->name, 'calc_type' => 'percent', 'is_inclusive' => 1, 'valid_from' => '01.01.2001'];
        $this->actingAs($this->user)->put("/settings/taxes/{$tax->id}", $base + ['rate' => '7'])->assertSessionHas('error');
        $this->actingAs($this->user)->put("/settings/taxes/{$tax->id}", $base + ['rate' => (string) (float) $tax->rate, 'valid_to' => '31.12.2027'])->assertSessionHas('status');
        $this->assertSame('2027-12-31', substr((string) DB::table('pms_taxes')->where('id', $tax->id)->value('valid_to'), 0, 10));
        $this->actingAs($this->user)->post('/settings/taxes', ['code' => 'vat6', 'name' => 'KDV %6', 'calc_type' => 'percent', 'rate' => '6', 'is_inclusive' => 1, 'valid_from' => '01.01.2028'])
            ->assertSessionHas('status');
        $this->actingAs($this->user)->delete("/settings/taxes/{$tax->id}")->assertSessionHas('error');

        $pay = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->first();
        $this->actingAs($this->user)->put("/settings/payment-types/{$pay->id}", ['payment_kind' => 'card', 'cc_commission_pct' => '2,5', 'is_active' => 1])->assertSessionHas('status');
        $this->assertSame(['card', 2.5], [DB::table('pms_transaction_codes')->where('id', $pay->id)->value('payment_kind'), (float) DB::table('pms_transaction_codes')->where('id', $pay->id)->value('cc_commission_pct')]);
    }

    /** Üst menüdeki Ayarlar, soldaki ağaçla aynı gruplarda ve aynı ekranlarla açılır; yetkisi olmayana boş grup görünmez. */
    public function test_top_setup_menu_is_grouped_like_the_tree(): void
    {
        $links = function (string $html, string $from, string $to): array {
            // yalnız aramada görünen alt bağlantılar (Rezervasyon seçenekleri sekmeleri, data-search-only) ağaçta yok
            preg_match_all('/<a\b(?![^>]*data-search-only)[^>]*href="([^"]+)"/', (string) strstr((string) strstr($html, $from), $to, true), $m);

            return $m[1];
        };
        $html = $this->actingAs($this->user)->get('/settings/taxes')->assertOk()->getContent();
        $top = $links($html, 'data-setup-menu', '</nav>');
        $this->assertSame($links($html, 'data-setup-tree', '</nav>'), $top);
        $this->assertContains(route('setup.migration'), $top);
        $this->assertSame(5, substr_count($html, 'menu-group-title'));
        $this->assertStringContainsString('data-menu-search', $html);
        $this->assertStringContainsString(__('pms.exchange.title', [], 'tr'), SetupMenu::searchText('pms.setup.cashiering', 'pms.exchange.title'));
        $this->assertMatchesRegularExpression('#aria-current="page"\s*>'.preg_quote(__('pms.menu.taxes'), '#').'<#', $html);

        $role = DB::table('pms_roles')->insertGetId(['code' => 'TXO', 'name' => 'Vergi']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'setup.transaction_codes')->value('id')]);
        $u = User::create(['username' => 'TXO', 'name' => 'TXO', 'email' => 'txo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $role]);
        $html = $this->actingAs($u)->get('/settings/taxes')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'menu-group-title'));
        $this->assertNotContains(route('setup.users.index'), $links($html, 'data-setup-menu', '</nav>'));
    }
}
