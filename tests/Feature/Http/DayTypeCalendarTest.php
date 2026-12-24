<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19/3a: gün tipleri, gün tipi takvimi; gün tipine bağlı fiyat satırı yalnız takvimdeki günlerde, Calculate day type rates açıkken ve öncelikli geçerlidir. */
class DayTypeCalendarTest extends DomainTestCase
{
    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_day_type_calendar_drives_the_rate_row(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $admin = $this->user('ADMIN', 'admin');
        $this->actingAs($this->user('KATIP', 'FOA'))->get('/settings/day-types')->assertForbidden();

        $this->actingAs($admin)->post('/settings/day-types', ['code' => 'ev', 'name' => 'Etkinlik günü', 'color' => '#dc2626'])->assertSessionHas('status');
        $this->actingAs($admin)->post('/settings/day-types', ['code' => 'EV', 'name' => 'Çift'])->assertSessionHasErrors('code');
        $ev = (int) DB::table('pms_day_types')->where('property_id', $this->property)->where('code', 'EV')->value('id');

        // 04–13.12.2026 arasında cuma (4) ve cumartesi (5): 04, 05, 11, 12 Aralık
        $this->actingAs($admin)->post('/settings/day-types/calendar', ['date_from' => '04.12.2026', 'date_to' => '13.12.2026', 'days' => [4, 5], 'day_type_id' => $ev])
            ->assertRedirect(route('setup.day-types.index', ['year' => 2026]))->assertSessionHas('status');
        $this->assertSame(['2026-12-04', '2026-12-05', '2026-12-11', '2026-12-12'],
            DB::table('pms_day_type_calendar')->where('property_id', $this->property)->orderBy('date')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $this->actingAs($admin)->post('/settings/day-types/calendar', ['date_from' => '01.01.2026', 'date_to' => '31.12.2028', 'days' => [0], 'day_type_id' => $ev])->assertSessionHas('error');
        $this->actingAs($admin)->post('/settings/day-types/calendar', ['date_from' => '04.12.2026', 'date_to' => '05.12.2026', 'day_type_id' => $ev])->assertSessionHasErrors('days');

        // BAR'a gün tipine özel satır (ekrandan)
        $bar = RateCode::where('property_id', $this->property)->where('code', 'BAR')->firstOrFail();
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->orderBy('id')->value('id');
        $this->actingAs($admin)->post("/settings/rate-codes/{$bar->id}/details", ['date_from' => '01.12.2026', 'date_to' => '31.12.2026', 'days' => range(0, 6),
            'day_type_id' => $ev, 'price_default' => '9.999,00', 'room_types' => [$type]])->assertSessionHas('status');
        $this->assertSame($ev, (int) DB::table('pms_rate_amounts')->where('rate_code_id', $bar->id)->where('price_default', 9999)->value('day_type_id'));

        $calc = app(RateCalculator::class);
        $price = fn (string $d) => $calc->quote($bar->fresh(), $type, CarbonImmutable::parse($d), 2)->amount;
        // Suite8 Calculate day type rates kapalı (varsayılan): takvim düzenlenir ama fiyata uygulanmaz; ekranda uyarı ve ayara bağlantı
        $this->assertNotEquals(9999.0, $price('2026-12-05'));
        $this->actingAs($admin)->get('/settings/day-types?year=2026')->assertSee('data-day-types-off', false)->assertSee('reservation-options?tab=rates#day_type_rates', false);
        ReservationOptions::save($this->property, ['day_type_rates' => true], null);
        $this->actingAs($admin)->get('/settings/day-types?year=2026')->assertDontSee('data-day-types-off', false);
        $this->assertEquals(9999.0, $price('2026-12-05'));
        $this->assertNotEquals(9999.0, $price('2026-12-06'));

        // takvimden temizlenen gün artık gün tipli satırı almaz
        $this->actingAs($admin)->post('/settings/day-types/calendar', ['date_from' => '12.12.2026', 'date_to' => '12.12.2026', 'days' => range(0, 6), 'day_type_id' => ''])
            ->assertSessionHas('status', __('pms.daytype.calendar_cleared', ['count' => 1]));
        $this->assertNotEquals(9999.0, $price('2026-12-12'));
        $this->assertEquals(9999.0, $price('2026-12-11'));
        $this->assertSame(2, DB::table('pms_audit_logs')->where('action', 'day_type_calendar')->count());

        $this->actingAs($admin)->get('/settings/day-types?year=2026')->assertOk()->assertSee('Etkinlik günü')->assertSee('data-day-type="EV"', false);
        $this->actingAs($admin)->get("/settings/rate-codes/{$bar->id}/edit")->assertOk()->assertSee('· EV', false);

        // fiyat satırında kullanılan gün tipi silinmez; satır silinince takvim günleriyle birlikte silinir
        $this->actingAs($admin)->delete("/settings/day-types/{$ev}")->assertSessionHas('error');
        DB::table('pms_rate_amounts')->where('day_type_id', $ev)->delete();
        $this->actingAs($admin)->delete("/settings/day-types/{$ev}")->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_day_type_calendar')->count());
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'day_type_deleted')->count());
    }
}
