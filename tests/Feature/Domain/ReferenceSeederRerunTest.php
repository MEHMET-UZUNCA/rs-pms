<?php

namespace Tests\Feature\Domain;

use Database\Seeders\ModuleDefaultsSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Denetim 2: scripts/guncelle.sh her güncellemede tanım seeder'ını çalıştırır. Otelin ekrandan yaptığı değişiklik korunmalı,
 * rolden kaldırılan yetki geri gelmemeli; yalnız eksik olan eklenir, yeni yetki yalnız ilk açıldığında rollere verilir.
 */
class ReferenceSeederRerunTest extends DomainTestCase
{
    private function roleHas(string $role, string $permission): bool
    {
        return DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.code', $role)->where('p.code', $permission)->exists();
    }

    private function revoke(string $role, string $permission): void
    {
        DB::table('pms_role_permissions')->where('role_id', DB::table('pms_roles')->where('code', $role)->value('id'))
            ->where('permission_id', DB::table('pms_permissions')->where('code', $permission)->value('id'))->delete();
    }

    public function test_rerun_keeps_hotel_edits_and_removed_permissions(): void
    {
        $p = $this->property;
        $type = DB::table('pms_room_types')->where('property_id', $p)->where('code', 'YMT')->first();
        $other = (int) DB::table('pms_room_types')->where('property_id', $p)->where('code', 'ESU')->value('id');
        DB::table('pms_room_types')->where('id', $type->id)->update(['name' => 'Otelin adı', 'max_occupancy' => 5]);
        DB::table('pms_rooms')->where('property_id', $p)->where('number', '1101')->update(['room_type_id' => $other, 'is_active' => false, 'is_smoking' => true]);
        $room = DB::table('pms_rooms')->where('property_id', $p)->where('number', '1114')->value('id');
        DB::table('pms_room_feature_room')->where('room_id', $room)->delete();
        DB::table('pms_outlets')->where('property_id', $p)->where('code', 'POOL')->update(['name' => 'Havuz', 'is_active' => false]);
        $pool = (int) DB::table('pms_outlets')->where('property_id', $p)->where('code', 'POOL')->value('id');
        DB::table('pms_pos_revenue_mappings')->where('outlet_id', $pool)->where('source_code', '1')->delete();
        DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '100')->update(['name' => 'Konaklama', 'revenue_bucket' => 'other']);
        $tax = DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '320')->value('id');
        DB::table('pms_transaction_code_taxes')->where('transaction_code_id', $tax)->delete();
        DB::table('pms_currencies')->where('code', 'JPY')->update(['is_active' => false]);
        // Fidelio departman numarası bağlanan iki vergi: biri ekrandan değiştirilmiş, öteki eski sürümde boş kalmış (ilk tohumlamada vergiler
        // içe aktarıcıdan sonra açılıyordu)
        [$vat, $unlinked] = DB::table('pms_taxes')->where('property_id', $p)->whereNotNull('legacy_department')->orderBy('id')->limit(2)->pluck('id')->all();
        DB::table('pms_taxes')->where('id', $vat)->update(['legacy_department_number' => 9999]);
        DB::table('pms_taxes')->where('id', $unlinked)->update(['legacy_department_number' => null]);
        DB::table('pms_properties')->where('id', $p)->update(['name' => 'Rocks Hotel & Casino']);
        DB::table('pms_roles')->where('code', 'FOA')->update(['name' => 'Resepsiyon']);
        $this->revoke('FOM', 'setup.rooms');                   // RocksHotelReferenceSeeder'ın sonradan verdiği yetki
        $this->revoke('FOM', 'reports.finance');
        $this->revoke('admin', 'setup.users');
        $this->revoke('HKS', 'housekeeping.inspect');          // ModuleDefaultsSeeder
        $this->revoke('admin', 'housekeeping.inspect');
        DB::table('pms_role_permissions')->where('role_id', DB::table('pms_roles')->where('code', 'RPT')->value('id'))->delete();   // bütün yetkileri alınmış rol

        $this->seed(RocksHotelReferenceSeeder::class);

        $after = DB::table('pms_room_types')->where('id', $type->id)->first();
        $this->assertSame(['Otelin adı', 5], [$after->name, (int) $after->max_occupancy]);
        $r = DB::table('pms_rooms')->where('property_id', $p)->where('number', '1101')->first();
        $this->assertSame([$other, false, true], [(int) $r->room_type_id, (bool) $r->is_active, (bool) $r->is_smoking]);
        $this->assertSame(0, DB::table('pms_room_feature_room')->where('room_id', $room)->count());
        $o = DB::table('pms_outlets')->where('id', $pool)->first();
        $this->assertSame(['Havuz', false], [$o->name, (bool) $o->is_active]);
        $this->assertFalse(DB::table('pms_pos_revenue_mappings')->where('outlet_id', $pool)->where('source_code', '1')->exists());
        $c = DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '100')->first();
        $this->assertSame(['Konaklama', 'other'], [$c->name, $c->revenue_bucket]);
        $this->assertSame(0, DB::table('pms_transaction_code_taxes')->where('transaction_code_id', $tax)->count());
        $this->assertFalse((bool) DB::table('pms_currencies')->where('code', 'JPY')->value('is_active'));
        $this->assertSame(9999, (int) DB::table('pms_taxes')->where('id', $vat)->value('legacy_department_number'));
        $this->assertNotNull(DB::table('pms_taxes')->where('id', $unlinked)->value('legacy_department_number'));   // boşsa doldurulur
        $this->assertSame('Rocks Hotel & Casino', DB::table('pms_properties')->where('id', $p)->value('name'));
        $this->assertSame('Resepsiyon', DB::table('pms_roles')->where('code', 'FOA')->value('name'));
        foreach ([['FOM', 'setup.rooms'], ['FOM', 'reports.finance'], ['admin', 'setup.users'], ['HKS', 'housekeeping.inspect'], ['admin', 'housekeeping.inspect'],
            ['RPT', 'reservations.view']] as [$role, $permission]) {
            $this->assertFalse($this->roleHas($role, $permission), "$role $permission geri verildi");
        }
        $this->assertTrue($this->roleHas('FOM', 'reservations.view'));   // dokunulmayan yetki yerinde
    }

    public function test_missing_rows_and_new_permissions_are_still_added(): void
    {
        $p = $this->property;
        DB::table('pms_room_feature_room')->whereIn('room_id', DB::table('pms_rooms')->where('number', '2410')->pluck('id'))->delete();
        DB::table('pms_rooms')->where('property_id', $p)->where('number', '2410')->delete();
        DB::table('pms_role_permissions')->whereIn('permission_id', DB::table('pms_permissions')->whereIn('code', ['housekeeping.inspect', 'setup.rooms'])->pluck('id'))->delete();
        DB::table('pms_permissions')->whereIn('code', ['housekeeping.inspect', 'setup.rooms'])->delete();   // sistemde henüz olmayan yetki gibi

        $this->seed(RocksHotelReferenceSeeder::class);

        $this->assertTrue(DB::table('pms_rooms')->where('property_id', $p)->where('number', '2410')->exists());
        foreach ([['HKS', 'housekeeping.inspect'], ['admin', 'housekeeping.inspect'], ['FOM', 'setup.rooms'], ['admin', 'setup.rooms']] as [$role, $permission]) {
            $this->assertTrue($this->roleHas($role, $permission), "$role $permission verilmedi");
        }
        $this->assertFalse($this->roleHas('HKA', 'housekeeping.inspect'));

        $this->revoke('HKS', 'housekeeping.inspect');
        $this->seed(ModuleDefaultsSeeder::class);
        $this->assertFalse($this->roleHas('HKS', 'housekeeping.inspect'));
    }
}
