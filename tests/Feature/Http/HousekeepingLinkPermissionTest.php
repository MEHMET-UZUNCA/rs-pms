<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\RouteAccess;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Kat hizmetleri, oda ve gece kapanışı ekranları bağlantıları `<x-route-link>` / RouteAccess ile verir: kullanıcının açamayacağı
 * ekrana bağlantı yok (metin düz kalır ya da gezinme düğmesi gizlenir); yetkili kullanıcıda bağlantılar yerinde.
 */
class HousekeepingLinkPermissionTest extends DomainTestCase
{
    /** @return list<string> */
    private function forbiddenLinks(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"#]+)/i', $html, $m);
        $base = rtrim(config('app.url'), '/');

        return array_values(array_filter(array_unique(array_map(fn ($h) => html_entity_decode($h), $m[1])),
            fn ($h) => (str_starts_with($h, '/') || str_starts_with($h, $base)) && ! RouteAccess::allowsUrl($h)));
    }

    private function userWithRole(string $username, int $roleId): User
    {
        $u = User::create(['username' => $username, 'name' => $username, 'email' => strtolower($username).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $roleId]);

        return $u;
    }

    private function role(string $code, array $permissions): int
    {
        $role = DB::table('pms_roles')->insertGetId(['code' => $code, 'name' => $code]);
        foreach ($permissions as $p) {
            DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', $p)->value('id')]);
        }

        return $role;
    }

    public function test_housekeeping_and_audit_screens_link_only_to_permitted_screens(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $room = (string) DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('r.property_id', $this->property)->whereIn('r.status', ['in_house', 'confirmed', 'checked_out'])->value('rm.number');
        $this->assertNotSame('', $room);

        // Kat hizmetleri kullanıcısı: rezervasyon düzenleme, minibar, folyo yok
        $hk = $this->userWithRole('QHK', $this->role('QHK', ['housekeeping.view', 'housekeeping.status']));
        $pages = ['/housekeeping', '/housekeeping/mobile', '/room-discrepancies', '/house-status', '/room-history?room='.$room];
        // Gece kapanışı kullanıcısı: folyo ekranı yok, kat hizmetleri ekranı yok
        $na = $this->userWithRole('QNA', $this->role('QNA', ['night_audit.view', 'reservations.view']));
        $naPages = ['/night-audit', '/queue-rooms', '/house-status'];

        $bad = [];
        foreach ([[$hk, $pages], [$na, $naPages]] as [$user, $list]) {
            foreach ($list as $page) {
                $res = $this->actingAs($user)->get($page);
                $this->assertSame(200, $res->status(), $user->username.' '.$page);
                foreach ($this->forbiddenLinks($res->getContent()) as $href) {
                    $bad[] = $user->username.' '.$page.' → '.$href;
                }
            }
        }
        $this->assertSame([], $bad);

        // Oda geçmişindeki onay numarası düz metin; masaüstü / minibar / kuyruk düğmeleri gizli
        $this->actingAs($hk)->get('/room-history?room='.$room)->assertSee('data-no-access', false);
        $this->actingAs($hk)->get('/housekeeping')->assertDontSee('data-minibar-link', false);
        $this->actingAs($na)->get('/queue-rooms')->assertDontSee('data-queue-hk-link', false);

        // Yönetici: bağlantılar yerinde
        $admin = $this->userWithRole('QADM', (int) DB::table('pms_roles')->where('code', 'admin')->value('id'));
        $history = $this->actingAs($admin)->get('/room-history?room='.$room)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/reservations/\d+" class="text-brand-600 hover:underline"#', $history);
        $this->assertStringNotContainsString('data-no-access', $history);
        $this->actingAs($admin)->get('/housekeeping')->assertSee('data-minibar-link', false);
        $this->actingAs($admin)->get('/queue-rooms')->assertSee('data-queue-hk-link', false);
    }
}
