<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Services\ProfileService;
use App\Http\Controllers\Setup\CodeTableController;
use App\Models\User;
use App\Support\Defaults\MarketCodes;
use App\Support\Defaults\VipLevels;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class CodeTableTest extends DomainTestCase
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

    public function test_market_codes_reset_to_fidelio_list(): void
    {
        DB::table('pms_market_segments')->where('property_id', $this->property)->where('code', 'IND')->update(['name' => 'Bireysel', 'is_active' => false]);
        MarketCodes::reset($this->property);
        $seg = fn (string $c) => DB::table('pms_market_segments')->where('property_id', $this->property)->where('code', $c)->first();
        $this->assertSame('INDIVIDUAL', $seg('IND')->name);
        $this->assertTrue((bool) $seg('IND')->is_active);
        $this->assertSame('CASINO', DB::table('pms_market_groups')->where('id', $seg('DAK')->market_group_id)->value('name'));
        $this->assertFalse((bool) $seg('TA')->is_active);   // listede yok: pasif, silinmez
        $this->assertSame(count(MarketCodes::SEGMENTS), DB::table('pms_market_segments')->where('property_id', $this->property)->where('is_active', true)->count());
        MarketCodes::seed($this->property);   // tekrar: kopya yok
        $this->assertSame(1, DB::table('pms_market_segments')->where('property_id', $this->property)->where('code', 'CAS')->count());
    }

    public function test_vip_levels_reset_to_fidelio_codes_with_own_colours(): void
    {
        $old = DB::table('pms_vip_levels')->insertGetId(['property_id' => $this->property, 'code' => 'CIP', 'name' => 'Commercially Important Person']);
        VipLevels::reset($this->property);
        $this->assertFalse(DB::table('pms_vip_levels')->where('id', $old)->exists());   // kullanılmamış: silinir
        $levels = DB::table('pms_vip_levels')->where('property_id', $this->property)->where('is_active', true)->orderBy('sort')->get();
        $this->assertSame(['1', '2', '3', '4', '5', '6'], $levels->pluck('code')->all());
        $this->assertCount(6, $levels->pluck('color')->unique());
    }

    public function test_profile_types_drive_profile_tabs_and_names(): void
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        ProfileService::forgetTypeNames();
        DB::table('pms_profile_types')->where('code', 'V')->update(['name' => 'Tedarikçi firma']);
        $this->actingAs($this->user)->get('/profiller?tur=vendor')->assertOk()->assertSee('Tedarikçi firma')->assertSee('Meeting Planner');
        $this->actingAs($this->user)->get('/profiller/yeni/contact')->assertOk()->assertSee('name="last_name"', false);
        $this->actingAs($this->user)->get('/profiller/yeni/vendor')->assertOk()->assertSee('name="company_name"', false);
    }

    public function test_every_code_table_opens(): void
    {
        foreach (array_keys(CodeTableController::TABLES) as $key) {
            $this->actingAs($this->user)->get('/ayarlar/kodlar/'.$key)->assertOk()->assertSee('data-code-table="'.$key.'"', false);
        }
        $this->actingAs($this->user)->get('/ayarlar/kodlar/yok')->assertNotFound();
    }

    public function test_create_edit_and_protected_delete(): void
    {
        // Pazar grubu → segmente bağlanır
        $this->actingAs($this->user)->post('/ayarlar/kodlar/market_groups', ['code' => 'lei', 'name' => 'Leisure', 'is_active' => 1])->assertSessionHas('status');
        $group = DB::table('pms_market_groups')->where('code', 'LEI')->value('id');
        $seg = DB::table('pms_market_segments')->where('property_id', $this->property)->where('code', 'IND')->first();
        $this->actingAs($this->user)->put("/ayarlar/kodlar/market_segments/{$seg->id}", ['code' => 'IND', 'name' => $seg->name, 'market_group_id' => $group, 'is_active' => 1])->assertSessionHas('status');
        $this->assertSame((int) $group, (int) DB::table('pms_market_segments')->where('id', $seg->id)->value('market_group_id'));

        // Rezervasyonlarda kullanılan segment silinmez; grubu segment kullandığı için o da silinmez
        $used = DB::table('pms_reservations')->value('market_segment_id');
        $this->actingAs($this->user)->delete("/ayarlar/kodlar/market_segments/{$used}")->assertSessionHas('error');
        $this->actingAs($this->user)->delete("/ayarlar/kodlar/market_groups/{$group}")->assertSessionHas('error');

        // Rezervasyon tipi: bayraklar
        $this->actingAs($this->user)->post('/ayarlar/kodlar/reservation_types', ['code' => '6pm', 'name' => '6 PM Release', 'deducts_inventory' => 1, 'release_hour' => '18:00', 'is_active' => 1]);
        $t = DB::table('pms_reservation_types')->where('code', '6PM')->first();
        $this->assertSame([1, 0, '18:00'], [(int) $t->deducts_inventory, (int) $t->is_guaranteed, substr((string) $t->release_hour, 0, 5)]);

        // Sebep kodu: kategori + kod benzersiz; aynı kod başka kategoride olabilir
        $this->actingAs($this->user)->post('/ayarlar/kodlar/reason_codes', ['category' => 'cancellation', 'code' => 'zz', 'name' => 'Test', 'is_active' => 1])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/ayarlar/kodlar/reason_codes', ['category' => 'cancellation', 'code' => 'zz', 'name' => 'Tekrar'])->assertSessionHasErrors('code');
        $this->actingAs($this->user)->post('/ayarlar/kodlar/reason_codes', ['category' => 'room_move', 'code' => 'zz', 'name' => 'Oda'])->assertSessionHas('status');

        // Kullanılmayan kod silinir; kat hizmetleri kodu hiç silinmez
        $vip = DB::table('pms_vip_levels')->insertGetId(['property_id' => $this->property, 'code' => 'V9', 'name' => 'Test']);
        $this->actingAs($this->user)->delete("/ayarlar/kodlar/vip_levels/{$vip}")->assertSessionHas('status');
        $hk = DB::table('pms_hk_status_codes')->where('property_id', $this->property)->value('id');
        $this->actingAs($this->user)->delete("/ayarlar/kodlar/hk_status_codes/{$hk}")->assertNotFound();
    }

    public function test_code_length_follows_the_database_column(): void
    {
        // Kanal kodu 3 karakter (Fidelio CHANNELCODE): uzun kod 500 değil doğrulama hatası verir
        $this->actingAs($this->user)->post('/ayarlar/kodlar/channel_codes', ['code' => 'MAIL', 'name' => 'E-mail', 'type' => 'email', 'is_active' => 1])
            ->assertSessionHasErrors('code');
        $this->actingAs($this->user)->post('/ayarlar/kodlar/channel_codes', ['code' => 'EML', 'name' => 'E-mail', 'type' => 'email', 'is_active' => 1])
            ->assertSessionHas('status');
        $this->actingAs($this->user)->get('/ayarlar/kodlar/channel_codes')->assertSee('maxlength="3"', false);
    }
}
