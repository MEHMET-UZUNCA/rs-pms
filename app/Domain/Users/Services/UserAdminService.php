<?php

namespace App\Domain\Users\Services;

use App\Console\Commands\ImportFidelioUsers;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use App\Support\PermissionSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Ayarlar → Kullanıcılar ve Roller (Fidelio Setup → Users / User Groups).
 * Kullanıcı silinmez, pasif yapılır (kayıtlarda kim yaptı bilgisi kalır). Her kullanıcının tesiste tek rolü vardır.
 * Kendi hesabını pasif yapamaz, kendi rolünü yetkisiz bir role çeviremez (kendini kilitlememek için).
 */
class UserAdminService
{
    public const MANAGE_PERMISSION = 'setup.users';

    /** Sınırsız sistem rolleri: yetki sınırı koddan tanınır; kodları değişmez, silinmezler, başka rol bu kodu (harf farkıyla da) alamaz. */
    public const SYSTEM_ROLES = ['admin', 'SUP'];

    public static function isSystemRole(?string $code): bool
    {
        return in_array(mb_strtolower(trim((string) $code)), array_map('mb_strtolower', self::SYSTEM_ROLES), true);
    }

    /**
     * @param  array{username: string, name: string, email: ?string, initials: ?string, title: ?string, locale: string, is_active: bool, role_id: int}  $data
     * @return array{0: User, 1: ?string} kullanıcı ve (yeni kullanıcıysa) geçici şifre
     */
    public function save(int $propertyId, array $data, ?User $user, int $actorId): array
    {
        $roleId = (int) $data['role_id'];
        unset($data['role_id']);
        $data['username'] = Str::upper(trim($data['username']));
        $data['email'] = ($data['email'] ?? null) ?: ($user?->email ?? Str::lower(Str::ascii($data['username'])).'@rocks.local');

        if ($user && $user->id === $actorId) {
            if (! $data['is_active']) {
                throw new UserAdminException(__('pms.users.err_self_inactive'));
            }
            if (! $this->roleHas($roleId, self::MANAGE_PERMISSION)) {
                throw new UserAdminException(__('pms.users.err_self_role'));
            }
        }

        if ($user) {
            $this->assertCanManage($user, $actorId, $propertyId);   // G-9: kendisinden yetkili kullanıcıyı düzenleyemez
        }
        // Yetki yükseltme yok: atanan rolün izinleri atayanınkilerin alt kümesi olmalı (HATA-45; admin / SUP hariç)
        $currentRole = $user ? DB::table('pms_user_properties')->where('user_id', $user->id)->where('property_id', $propertyId)->value('role_id') : null;
        if ((int) $currentRole !== $roleId
            && ($missing = $this->roleBeyondActor($roleId, $actorId, $propertyId))) {
            throw new UserAdminException(__('pms.users.err_role_exceeds', ['codes' => implode(', ', $missing)]));
        }

        return DB::transaction(function () use ($propertyId, $data, $user, $roleId) {
            $password = null;
            if (! $user) {
                $password = ImportFidelioUsers::password();
                $user = User::create($data + ['password' => Hash::make($password), 'must_change_password' => true]);
            } else {
                $user->update($data);
            }
            $oldRole = DB::table('pms_user_properties')->where('user_id', $user->id)->where('property_id', $propertyId)->value('role_id');
            if ((int) $oldRole !== (int) $roleId) {
                Audit::record('user', $user->id, 'role_changed', ['role' => DB::table('pms_roles')->where('id', $oldRole)->value('code')],
                    ['role' => DB::table('pms_roles')->where('id', $roleId)->value('code')], null, $propertyId);
            }
            DB::table('pms_user_properties')->where('user_id', $user->id)->where('property_id', $propertyId)->delete();
            DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $propertyId, 'role_id' => $roleId,
                'created_at' => now(), 'updated_at' => now()]);
            PermissionSet::forget();

            return [$user, $password];
        });
    }

    /**
     * Güvenlik G-9: kişi yalnız rolünün izinleri kendi izinlerinin alt kümesi olan kullanıcıyı düzenler, şifresini sıfırlar ya da kilidini
     * açar (admin / SUP hariç). Yoksa IT yetkilisi yöneticinin şifresini sıfırlayıp onun adıyla girebilirdi.
     */
    public function assertCanManage(User $target, int $actorId, int $propertyId): void
    {
        if ($missing = $this->beyondTarget((int) $target->id, $actorId, $propertyId)) {
            throw new UserAdminException(__('pms.users.err_target_exceeds', ['codes' => implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ' …' : '')]));
        }
    }

    public function canManage(int $targetId, int $actorId, int $propertyId): bool
    {
        return $this->beyondTarget($targetId, $actorId, $propertyId) === [];
    }

    /**
     * Hedef kullanıcının rollerinde olup kişide olmayan izinler. Hesap bütün tesislerde aynıdır (tek şifre): kişinin yetkisi her tesisteki
     * role göre ölçülür. @return list<string>
     */
    private function beyondTarget(int $targetId, int $actorId, int $propertyId): array
    {
        if ($targetId === $actorId) {
            return [];
        }

        return DB::table('pms_user_properties')->where('user_id', $targetId)->get(['role_id', 'property_id'])
            ->flatMap(fn ($m) => $this->roleBeyondActor((int) $m->role_id, $actorId, (int) $m->property_id))->unique()->values()->all();
    }

    /** Kişi bu rolü başkasına verebilir mi (kullanıcı formundaki liste; kayıtta save() ayrıca denetler). */
    public function canAssign(int $roleId, int $actorId, int $propertyId): bool
    {
        return $this->roleBeyondActor($roleId, $actorId, $propertyId) === [];
    }

    /** Sistem rolünü (admin / SUP) yalnız sınırsız kullanıcı düzenler; başkasına ekran salt okunurdur. */
    public function canEditRole(?string $code, int $actorId, int $propertyId): bool
    {
        return ! self::isSystemRole($code) || $this->unlimited($actorId, $propertyId);
    }

    /** Rolün kişide olmayan izinleri; sınırsız (admin / SUP) rol, izin satırları ne olursa olsun yalnız sınırsız role açıktır. @return list<string> */
    private function roleBeyondActor(int $roleId, int $actorId, int $propertyId): array
    {
        $code = DB::table('pms_roles')->where('id', $roleId)->value('code');
        $missing = $this->beyondActor(DB::table('pms_role_permissions')->where('role_id', $roleId)->pluck('permission_id')->all(), $actorId, $propertyId);

        return $missing === [] && self::isSystemRole($code) && ! $this->unlimited($actorId, $propertyId) ? [(string) $code] : $missing;
    }

    private function unlimited(int $actorId, int $propertyId): bool
    {
        return self::isSystemRole(DB::table('pms_roles')->where('id', $this->actorRole($actorId, $propertyId))->value('code'));
    }

    /** Yeni geçici şifre; kullanıcı ilk girişte değiştirmek zorunda. */
    public function resetPassword(User $user, ?int $actorId = null, ?int $propertyId = null): string
    {
        if ($actorId && $propertyId) {
            $this->assertCanManage($user, $actorId, $propertyId);
        }
        $password = ImportFidelioUsers::password();
        $user->forceFill(['password' => Hash::make($password), 'must_change_password' => true])->save();
        Audit::record('user', $user->id, 'password_reset');

        return $password;
    }

    public function unlock(User $user, ?int $actorId = null, ?int $propertyId = null): void
    {
        if ($actorId && $propertyId) {
            $this->assertCanManage($user, $actorId, $propertyId);
        }
        $count = (int) $user->failed_login_count;
        DB::table('pms_users')->where('id', $user->id)->update(['locked_at' => null, 'failed_login_count' => 0]);
        Audit::record('user', $user->id, 'unlocked', ['failed_login_count' => $count], ['failed_login_count' => 0]);
    }

    /** @param array<int> $permissionIds */
    public function saveRole(array $data, array $permissionIds, ?int $roleId, int $actorId, int $propertyId): int
    {
        $data['code'] = Str::upper(trim($data['code']));
        $current = $roleId ? DB::table('pms_roles')->where('id', $roleId)->value('code') : null;
        if (self::isSystemRole($current)) {
            if (mb_strtolower($data['code']) !== mb_strtolower($current)) {
                throw new UserAdminException(__('pms.roles.err_system_code', ['code' => $current]));
            }
            $data['code'] = $current;   // "admin" küçük harflidir: form büyük harfe çevirse de kod aynı kalır
        } elseif (self::isSystemRole($data['code'])) {
            throw new UserAdminException(__('pms.roles.err_reserved_code', ['code' => $data['code']]));
        }
        $manage = (int) DB::table('pms_permissions')->where('code', self::MANAGE_PERMISSION)->value('id');
        if ($roleId && $roleId === $this->actorRole($actorId, $propertyId) && ! in_array($manage, $permissionIds, true)) {
            throw new UserAdminException(__('pms.roles.err_self_permission'));
        }
        // Kendinde olmayan izni ekleyemez / kaldıramaz (HATA-45; admin / SUP hariç)
        $before = $roleId ? DB::table('pms_role_permissions')->where('role_id', $roleId)->pluck('permission_id')->map(fn ($v) => (int) $v)->all() : [];
        $wanted = array_map('intval', $permissionIds);
        if (self::isSystemRole($current) && (array_diff($wanted, $before) || array_diff($before, $wanted)) && ! $this->unlimited($actorId, $propertyId)) {
            throw new UserAdminException(__('pms.roles.err_system_permissions', ['code' => $current]));   // kendinde olan izni de kaldıramaz
        }
        if ($missing = $this->beyondActor(array_merge(array_diff($wanted, $before), array_diff($before, $wanted)), $actorId, $propertyId)) {
            throw new UserAdminException(__('pms.roles.err_exceeds', ['codes' => implode(', ', $missing)]));
        }

        return DB::transaction(function () use ($data, $permissionIds, $roleId) {
            if ($roleId) {
                DB::table('pms_roles')->where('id', $roleId)->update($data + ['updated_at' => now()]);
            } else {
                $roleId = DB::table('pms_roles')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            }
            $before = DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->where('rp.role_id', $roleId)->pluck('p.code')->all();
            DB::table('pms_role_permissions')->where('role_id', $roleId)->delete();
            $valid = DB::table('pms_permissions')->whereIn('id', $permissionIds)->pluck('id');
            $after = DB::table('pms_permissions')->whereIn('id', $valid)->pluck('code')->all();
            if (array_diff($before, $after) || array_diff($after, $before)) {
                Audit::record('role', $roleId, 'permissions_changed', ['removed' => array_values(array_diff($before, $after))], ['added' => array_values(array_diff($after, $before))], $data['code']);
            }
            DB::table('pms_role_permissions')->insert($valid->map(fn ($id) => ['role_id' => $roleId, 'permission_id' => $id])->all());
            PermissionSet::forget();

            return $roleId;
        });
    }

    public function deleteRole(int $roleId): void
    {
        if (self::isSystemRole(DB::table('pms_roles')->where('id', $roleId)->value('code'))) {
            throw new UserAdminException(__('pms.roles.err_admin'));
        }
        if (DB::table('pms_user_properties')->where('role_id', $roleId)->exists()) {
            throw new UserAdminException(__('pms.roles.err_in_use'));
        }
        DeletedRows::record('role', $roleId, null, DB::table('pms_role_permissions')->where('role_id', $roleId), DB::table('pms_roles')->where('id', $roleId));
    }

    private function roleHas(int $roleId, string $permission): bool
    {
        return DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $roleId)->where('p.code', $permission)->exists();
    }

    /**
     * Verilen izinlerden atayanın bu tesisteki rolünde olmayanların kodları. admin / SUP rolleri sınırsızdır.
     *
     * @param  array<int|string>  $permissionIds
     * @return list<string>
     */
    private function beyondActor(array $permissionIds, int $actorId, int $propertyId): array
    {
        $role = $this->actorRole($actorId, $propertyId);
        if (! $permissionIds || self::isSystemRole(DB::table('pms_roles')->where('id', $role)->value('code'))) {
            return [];
        }
        $held = $role ? DB::table('pms_role_permissions')->where('role_id', $role)->pluck('permission_id')->map(fn ($v) => (int) $v)->all() : [];

        return DB::table('pms_permissions')->whereIn('id', array_diff(array_map('intval', $permissionIds), $held))->orderBy('code')->pluck('code')->all();
    }

    private function actorRole(int $actorId, int $propertyId): ?int
    {
        $id = DB::table('pms_user_properties')->where('user_id', $actorId)->where('property_id', $propertyId)->value('role_id');

        return $id ? (int) $id : null;
    }
}
