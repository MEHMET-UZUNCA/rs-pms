<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** docs/eksikler.md parti 5 ve 6 "✅": satırda adı geçen her ekran açılır (yetkili kullanıcı). */
class PartyScreensTest extends DomainTestCase
{
    public function test_party_five_and_six_screens_open(): void
    {
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        $screens = [
            // Parti 5: finans ayarları
            'commissions.index', 'setup.commission-codes.index', 'setup.tax-exemptions.index', 'setup.policies.index', 'vouchers.index',
            'setup.voucher-types.index', 'setup.rebate-codes.index',
            // Parti 6: fiyat ekleri
            'setup.promotions.index', 'setup.occupancy-rates.index', 'setup.rate-guardrails.index', 'setup.day-types.index', 'setup.rate-restrictions.index',
        ];
        foreach ($screens as $name) {
            $this->actingAs($admin)->get(route($name))->assertOk();
        }
        $this->assertTrue(app('router')->has('ar.withholding.certificate'));   // stopaj: cari hesap tahsilatında, belge basımı
    }
}
