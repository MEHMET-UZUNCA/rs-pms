<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** QA (tester): rate code rules on the reservation card (Suite8: inactive / out-of-sell-period / min-stay rate codes are refused or need override). */
class RateCodeScenarioTest extends DomainTestCase
{
    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // business date 01.12.2026
        $this->flatRate('BAR', 5000);   // HATA-95: kart elle fiyatı yetki ister; fiyat koddan
        $this->clerk = User::create(['username' => 'KATIP', 'name' => 'KATIP', 'email' => 'katip@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function book(array $extra = [])
    {
        return $this->actingAs($this->clerk)->post('/reservations', array_merge([
            'last_name' => 'Fiyat', 'first_name' => 'Kural', 'arrival_date' => '05.12.2026', 'departure_date' => '06.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YSU'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ], $extra));
    }

    public function test_inactive_rate_code_is_not_offered_or_accepted(): void
    {
        DB::table('pms_rate_codes')->where('id', $this->id('pms_rate_codes', 'BAR'))->update(['is_active' => false]);
        $html = $this->actingAs($this->clerk)->get('/reservations/new')->getContent();
        $offered = str_contains($html, '>BAR — ');   // fiyat kodu listesindeki seçenek (aynı id başka listelerde de geçebilir)
        $this->book();
        $saved = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Fiyat')->exists();
        $this->assertFalse($offered || $saved, 'inactive rate code BAR: offered in the card list='.var_export($offered, true).', booking saved='.var_export($saved, true));
    }

    public function test_min_stay_of_rate_code_is_enforced_on_card(): void
    {
        DB::table('pms_rate_codes')->where('id', $this->id('pms_rate_codes', 'BAR'))->update(['min_los' => 3]);
        $this->book();
        $saved = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Fiyat')->exists();
        $this->assertFalse($saved, 'BAR has min stay 3 nights; a 1-night booking was saved on the card without warning or override');
    }

    /** EKSIK-29: uyarı; yetkili (FOM) "yine de kaydet" ile kaydeder; HATA-28: mevcut rezervasyon pasif kodunu korur. */
    public function test_rate_rule_override_and_existing_inactive_code(): void
    {
        DB::table('pms_rate_codes')->where('id', $this->id('pms_rate_codes', 'BAR'))->update(['min_los' => 3]);
        $this->book()->assertSessionHasErrors(['reservation' => '⚑ Rate code BAR is not available: min. 3 nights. Only an authorised user can save anyway.']);
        $fom = User::create(['username' => 'AMIR', 'name' => 'AMIR', 'email' => 'amir@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $fom->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);
        $this->clerk = $fom;
        $this->book()->assertSessionHas('rate_rule', true);
        $this->actingAs($fom)->get('/reservations/new')->assertOk();
        $this->book(['rate_override' => '1'])->assertSessionHasNoErrors();
        $r = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Fiyat')->first(['r.id']);
        $this->assertNotNull($r);
        DB::table('pms_rate_codes')->where('id', $this->id('pms_rate_codes', 'BAR'))->update(['is_active' => false]);
        $this->actingAs($fom)->get("/reservations/{$r->id}")->assertOk()->assertSee('>BAR — ', false);
        app()->setLocale('tr');
        $this->assertSame('en az 3 gece', __('pms.rules.min_los', ['n' => 3]));
    }
}
