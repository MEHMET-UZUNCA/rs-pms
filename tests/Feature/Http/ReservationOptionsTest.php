<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ReservationOptionsTest extends DomainTestCase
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

    private function hk(string $room): string
    {
        return (string) DB::table('pms_rooms')->where('number', $room)->value('hk_status');
    }

    public function test_defaults_follow_rocks_fidelio_settings(): void
    {
        $o = ReservationOptions::get($this->property);
        // Otelin Fidelio Reservation 1 değerleri (kullanıcı talimatı 24.12.2026): giriş / gece kapanışı / çıkış Dirty, no-show değişmez
        $this->assertSame(['14:00', '12:00', 'dirty', 'dirty', 'dirty', 'none'], [$o['check_in_time'], $o['check_out_time'],
            $o['status_after_check_in'], $o['status_after_check_out'], $o['status_after_audit_occupied'], $o['status_after_no_show']]);
        $this->assertSame('dirty', $this->hk('1102'));   // demo verisinde içerideki misafirin odası girişte Dirty olur
        $this->assertTrue($o['meals_departure_day']['breakfast']);
        $this->assertFalse($o['meals_first_day']['breakfast']);
        // Reservation 2 / 4 / Rates: otelin değerleri
        $this->assertSame([true, false, false, true, true, 'CCCMMYY', true, false], [$o['multiple_guest_profile'], $o['adults_match_linked_guests'], $o['show_guest_age'],
            $o['meal_forecast_guests'], $o['copy_guests_to_add_on'], $o['block_code_format'], $o['calculate_rate_promotions'], $o['day_type_rates']]);
    }

    public function test_night_audit_sets_occupied_rooms_by_option(): void
    {
        DB::table('pms_rooms')->where('number', '1102')->update(['hk_status' => 'inspected']);
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue'], null);
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $this->assertSame('dirty', $this->hk('1102'));   // otelin değeri: gece kapanışında dolu oda Dirty

        ReservationOptions::save($this->property, ['status_after_audit_occupied' => 'none'], null);
        DB::table('pms_rooms')->where('number', '1102')->update(['hk_status' => 'inspected']);
        $this->travel(1)->days();
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $this->assertSame('inspected', $this->hk('1102'));
    }

    public function test_options_screen_saves_one_tab_without_touching_others(): void
    {
        $this->actingAs($this->user)->get('/settings/reservation-options')->assertOk()
            ->assertSee('data-options-tab="general"', false)->assertSee('data-options-tab="room_status"', false)->assertSee('Default Check In Time');
        $this->actingAs($this->user)->get('/settings/reservation-options?tab=room_status')->assertOk()
            ->assertSee('Room Status after N/A if occupied')->assertSee('No Action');
        $this->actingAs($this->user)->get('/settings/reservation-options?tab=meal_plan')->assertOk()->assertSee('Meal Plan defaults')->assertSee('Display guests on mealplan forecast screen');
        $this->actingAs($this->user)->get('/settings/reservation-options?tab=nope')->assertOk()->assertSee('data-options-tab="general"', false);

        ReservationOptions::save($this->property, ['status_after_check_in' => 'clean', 'meal_forecast_guests' => false], null);
        $this->actingAs($this->user)->put('/settings/reservation-options', [
            'tab' => 'general', 'check_in_time' => '15:00', 'check_out_time' => '11:00', 'day_use_check_in_time' => '10:00', 'day_use_check_out_time' => '18:00', 'queue_rooms' => '1',
        ])->assertRedirect('/settings/reservation-options?tab=general')->assertSessionHasNoErrors();
        $o = ReservationOptions::get($this->property);
        $this->assertSame(['15:00', 'clean', false], [$o['check_in_time'], $o['status_after_check_in'], $o['meal_forecast_guests']]);   // öteki sekmeler kaldı

        $this->actingAs($this->user)->put('/settings/reservation-options', [
            'tab' => 'room_status', 'status_after_check_in' => 'none', 'status_after_check_out' => 'dirty', 'status_after_audit_occupied' => 'none', 'status_after_no_show' => 'none', 'dirty_room_check_in' => 'block',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->user)->put('/settings/reservation-options', ['tab' => 'meal_plan', 'meal_plan' => '1', 'meals_first_day' => ['dinner' => '1']])->assertSessionHasNoErrors();
        $o = ReservationOptions::get($this->property);
        $this->assertSame(['15:00', 'none', 'none', 'block'], [$o['check_in_time'], $o['status_after_check_in'], $o['status_after_audit_occupied'], $o['dirty_room_check_in']]);
        $this->assertSame(['breakfast' => false, 'lunch' => false, 'dinner' => true], $o['meals_first_day']);
        $this->assertFalse($o['meals_departure_day']['breakfast']);
        $this->assertFalse($o['meal_forecast_guests']);   // kutusu işaretsiz gönderildi

        $this->actingAs($this->user)->put('/settings/reservation-options', ['tab' => 'general', 'check_in_time' => '25:00'])->assertSessionHasErrors('check_in_time');
        $this->actingAs($this->user)->put('/settings/reservation-options', ['tab' => 'block', 'block_code_format' => 'CCC/MM'])->assertSessionHasErrors('block_code_format');
        $this->actingAs($this->user)->put('/settings/reservation-options', ['tab' => 'block', 'block_code_format' => 'nnnyy'])->assertSessionHasNoErrors();
        $this->assertSame('NNNYY', ReservationOptions::get($this->property)['block_code_format']);
        $this->actingAs($this->user)->put('/settings/reservation-options', ['tab' => 'x'])->assertNotFound();
    }

    public function test_every_tab_renders_in_both_languages(): void
    {
        foreach (['tr', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (array_keys(ReservationOptions::TABS) as $tab) {
                $html = $this->actingAs($this->user)->withSession(['locale' => $locale])->get('/settings/reservation-options?tab='.$tab)->assertOk()->getContent();
                $this->assertStringNotContainsString('pms.options.', $html, $tab.' '.$locale);
                $this->assertStringNotContainsString('pms.global.', $html, $tab.' '.$locale);
            }
        }
    }

    public function test_setting_search_finds_option_fields(): void
    {
        $html = $this->actingAs($this->user)->get('/')->getContent();
        $this->assertMatchesRegularExpression('/<a[^>]*data-search-only[^>]*reservation-options\?tab=block[^>]*>|<a[^>]*reservation-options\?tab=block[^>]*data-search-only/', $html);
        $this->assertStringContainsString('Block code format', $html);
    }

    public function test_block_code_from_format(): void
    {
        $d = CarbonImmutable::parse('2009-07-17');
        $this->assertSame('BBC0709', ReservationOptions::blockCode('CCCMMYY', 'BBC Ltd', 'x', null, $d));
        $this->assertSame('BBC170709', ReservationOptions::blockCode('CCCDDMMYY', 'BBC Ltd', 'x', null, $d));
        $this->assertSame('CAGT2027', ReservationOptions::blockCode('NNNNYYYY', null, 'Çağ Turizm', null, CarbonImmutable::parse('2027-01-01')));
        $this->assertSame('BBC-07', ReservationOptions::blockCode('CCC-MM', 'BBC', '', null, $d));
    }
}
