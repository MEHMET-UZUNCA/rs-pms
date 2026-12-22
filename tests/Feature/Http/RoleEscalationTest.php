<?php

namespace Tests\Feature\Http;

use App\Domain\Users\Services\UserAdminException;
use App\Domain\Users\Services\UserAdminService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Kullanıcı ve rol ekranından kendi yetkisini yükseltme yolları; sistem rollerinin kodu değişmez. */
class RoleEscalationTest extends ReservationFixtureTestCase
{
    private function role(string $code): int
    {
        return (int) DB::table('pms_roles')->where('code', $code)->value('id');
    }

    /** @return list<int> */
    private function permissions(int $role): array
    {
        return DB::table('pms_role_permissions')->where('role_id', $role)->pluck('permission_id')->map(fn ($v) => (int) $v)->all();
    }

    private function saveRole(int $role, string $code, array $permissions)
    {
        return $this->put(route('setup.roles.update', $role), ['code' => $code, 'name' => $code, 'permissions' => $permissions]);
    }

    public function test_renaming_roles_does_not_give_unlimited_rights(): void
    {
        [$it, $sup] = [$this->role('IT1'), $this->role('SUP')];
        $before = $this->permissions($it);
        $all = DB::table('pms_permissions')->pluck('id')->all();
        $this->actingAs($this->user('IT1'));
        $this->saveRole($sup, 'SUPX', $this->permissions($sup))->assertSessionHasErrors('permissions');
        DB::table('pms_roles')->where('id', $sup)->update(['code' => 'ESKI']);   // kod boşta olsa da alınamaz
        foreach (['SUP', 'sup', 'ADMIN'] as $code) {
            $this->saveRole($it, $code, $before)->assertSessionHasErrors();
            $this->post(route('setup.roles.store'), ['code' => $code, 'name' => 'x', 'permissions' => []])->assertSessionHasErrors();
        }
        $this->saveRole($it, 'IT1', $all)->assertSessionHasErrors('permissions');
        $this->assertSame('IT1', DB::table('pms_roles')->where('id', $it)->value('code'));
        $this->assertEqualsCanonicalizing($before, $this->permissions($it));
    }

    /** Sınırsız rol, izin satırları azaltılmış olsa da yalnız sınırsız kullanıcı tarafından verilir. */
    public function test_a_stripped_system_role_cannot_be_assigned(): void
    {
        $me = $this->user('IT1');
        DB::table('pms_role_permissions')->where('role_id', $this->role('SUP'))->whereNotIn('permission_id', $this->permissions($this->role('IT1')))->delete();
        $this->expectException(UserAdminException::class);
        app(UserAdminService::class)->save($this->property, ['username' => 'QIT1', 'name' => 'Q', 'email' => null, 'initials' => null, 'title' => null, 'locale' => 'en',
            'is_active' => true, 'role_id' => $this->role('SUP')], $me, $me->id);
    }

    /** Hesap bütün tesislerde ortaktır: başka tesiste daha yetkili olan kullanıcının şifresi sıfırlanamaz. */
    public function test_user_with_more_rights_in_another_property_is_protected(): void
    {
        $me = $this->user('IT1');
        $target = $this->user('FOA');
        DB::table('pms_role_permissions')->where('role_id', $this->role('FOA'))->whereNotIn('permission_id', $this->permissions($this->role('IT1')))->delete();
        $service = app(UserAdminService::class);
        $this->assertTrue($service->canManage($target->id, $me->id, $this->property));
        $row = (array) DB::table('pms_properties')->where('id', $this->property)->first();
        unset($row['id']);
        $other = DB::table('pms_properties')->insertGetId(['code' => 'OTH'] + $row);
        DB::table('pms_user_properties')->insert(['user_id' => $target->id, 'property_id' => $other, 'role_id' => $this->role('admin')]);
        $this->assertFalse($service->canManage($target->id, $me->id, $this->property));
    }

    public function test_admin_role_keeps_its_code_when_saved(): void
    {
        $admin = $this->user('admin');
        $id = $this->role('admin');
        $this->actingAs($admin)->get(route('setup.roles.edit', $id))->assertOk()->assertSee('data-system-role', false)->assertSee('value="admin"', false);
        $this->put(route('setup.roles.update', $id), ['code' => 'admin', 'name' => 'Sistem yöneticisi', 'permissions' => $this->permissions($id)])->assertSessionHasNoErrors();
        $this->assertSame(['admin', 'Sistem yöneticisi'], array_values((array) DB::table('pms_roles')->where('id', $id)->first(['code', 'name'])));
        foreach (['admin', 'SUP'] as $code) {
            $this->delete(route('setup.roles.destroy', $this->role($code)))->assertSessionHas('error', __('pms.roles.err_admin'));
        }

        // Eskiden bozulmuş kod göçle geri gelir
        DB::table('pms_roles')->where('id', $id)->update(['code' => 'ADMIN']);
        $this->assertTrue(app(UserAdminService::class)->canManage($this->user('IT1')->id, $admin->id, $this->property));
        (require database_path('migrations/2026_12_28_110000_restore_system_role_codes.php'))->up();
        $this->assertSame('admin', DB::table('pms_roles')->where('id', $id)->value('code'));
        $this->assertInstanceOf(User::class, $admin);
    }

    /** Sistem rolünün izinlerini yalnız sınırsız kullanıcı değiştirir: IT1 kendinde olan izni de ekleyemez / kaldıramaz. */
    public function test_only_unlimited_users_change_system_role_permissions(): void
    {
        $it = $this->permissions($this->role('IT1'));
        $users = ['IT1' => $this->user('IT1'), 'SUP' => $this->user('SUP')];
        foreach (['SUP', 'admin'] as $code) {
            $role = $this->role($code);
            $before = $this->permissions($role);
            $less = array_values(array_diff($before, [array_values(array_intersect($before, $it))[0]]));
            $this->actingAs($users['IT1']);
            $this->saveRole($role, $code, $less)->assertSessionHasErrors(['permissions' => __('pms.roles.err_system_permissions', ['code' => $code])]);
            $this->assertEqualsCanonicalizing($before, $this->permissions($role));
            $this->saveRole($role, $code, $before)->assertSessionHasNoErrors();   // ad düzenleme serbest
        }
        $this->actingAs($users['SUP']);
        $this->saveRole($this->role('admin'), 'admin', $less)->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing($less, $this->permissions($this->role('admin')));
    }

    /** Yetkisi olmayan sistem rolünü salt okunur görür; kullanıcı formunda veremeyeceği rol seçilemez. Sınırsız kullanıcıda ikisi de açıktır. */
    public function test_screens_show_only_what_can_be_changed(): void
    {
        [$it, $sup] = [$this->user('IT1'), $this->user('SUP')];
        foreach (['admin', 'SUP'] as $code) {
            $edit = route('setup.roles.edit', $this->role($code));
            $html = $this->actingAs($it)->get($edit)->assertOk()->assertSee(__('pms.roles.read_only', ['code' => $code]))->assertDontSee('data-hotkey="f10', false)->getContent();
            $this->assertSame(0, preg_match_all('/<input(?![^>]*\bdisabled\b)[^>]*type="checkbox"/', $html), $code);
            $this->assertStringNotContainsString('name="_method"', $html);
            $this->actingAs($sup)->get($edit)->assertOk()->assertDontSee('data-read-only', false)->assertSee('data-hotkey="f10', false);
        }
        $this->actingAs($it)->get(route('setup.roles.edit', $this->role('IT1')))->assertOk()->assertSee('data-hotkey="f10', false);

        $option = fn (string $html, string $code) => preg_match('/<option value="'.$this->role($code).'"([^>]*)>/', $html, $m) ? $m[1] : null;
        $html = $this->actingAs($it)->get(route('setup.users.create'))->assertOk()->getContent();
        foreach (['admin', 'SUP'] as $code) {
            $this->assertStringContainsString('disabled', (string) $option($html, $code));
        }
        $this->assertStringNotContainsString('disabled', (string) $option($html, 'IT1'));
        $this->assertStringNotContainsString('disabled', (string) $option($this->actingAs($sup)->get(route('setup.users.create'))->getContent(), 'admin'));
        // rolü değişmeyen kullanıcı kaydedilebilir: şimdiki rol hep açıktır
        $html = $this->actingAs($it)->get(route('setup.users.edit', $it))->assertOk()->getContent();
        $this->assertStringContainsString('selected', (string) $option($html, 'IT1'));
        $this->assertStringNotContainsString('disabled', (string) $option($html, 'IT1'));
    }
}
