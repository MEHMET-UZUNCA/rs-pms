<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\Budget;
use App\Domain\Reports\ReportBuilder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 7: bütçe, manuel istatistikler, favori raporlar (docs/10 §10.5–10.7). */
class StatisticsModulesTest extends DomainTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->makeUser('ADMIN', 'admin');
    }

    private function makeUser(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** @return array<string, mixed> */
    private function report(string $key, string $from, ?string $to = null): array
    {
        return app(ReportBuilder::class)->run($key, Property::findOrFail($this->property), ['from' => CarbonImmutable::parse($from), 'to' => CarbonImmutable::parse($to ?? $from)]);
    }

    private function row(array $result, string $metric): array
    {
        return collect($result['rows'])->firstWhere('metric', __('pms.reports.metric.'.$metric));
    }

    private function budget(string $date, string $metric): ?float
    {
        $v = DB::table('pms_budgets')->where('property_id', $this->property)->where('date', $date)->where('metric', $metric)->value('value');

        return $v === null ? null : (float) $v;
    }

    public function test_budget_month_is_spread_over_days_edited_daily_and_shown_in_reports(): void
    {
        $rooms = app(Budget::class)->rooms($this->property);
        $this->assertGreaterThan(10, $rooms);
        $this->actingAs($this->admin)->get('/statistics/budget')->assertOk()->assertSee('data-budget-table', false)->assertSee('data-budget-empty', false);
        // Manager raporu bütçe yokken eski kolonlarla
        $this->assertSame(['metric', 'day', 'day_ly', 'mtd', 'mtd_ly', 'ytd', 'ytd_ly'], array_column($this->report('manager', '2026-12-01')['columns'], 0));

        $this->actingAs($this->admin)->post('/statistics/budget/month', ['month' => '2026-12',
            'total' => ['rooms_sold' => '100', 'room_revenue' => '10.000,00', 'fnb_revenue' => '3100', 'other_revenue' => '']])
            ->assertRedirect('/statistics/budget?month=2026-12')->assertSessionHasNoErrors();
        $this->assertSame(31, DB::table('pms_budgets')->where('metric', 'rooms_sold')->count());
        $this->assertSame(100.0, (float) DB::table('pms_budgets')->where('metric', 'rooms_sold')->sum('value'));
        $this->assertSame([4.0, 4.0, 3.0], [$this->budget('2026-12-01', 'rooms_sold'), $this->budget('2026-12-07', 'rooms_sold'), $this->budget('2026-12-08', 'rooms_sold')]);
        $this->assertEqualsWithDelta(10000.0, (float) DB::table('pms_budgets')->where('metric', 'room_revenue')->sum('value'), 0.001);
        $this->assertSame([322.58, 322.6], [$this->budget('2026-12-01', 'room_revenue'), $this->budget('2026-12-31', 'room_revenue')]);
        $this->assertSame(0, DB::table('pms_budgets')->where('metric', 'other_revenue')->count());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'budget')->exists());

        // Günlük düzeltme: 05.12 oda 10, 06.12 F&B silinir; yetersiz değer reddedilir
        $this->actingAs($this->admin)->post('/statistics/budget/days', ['month' => '2026-12', 'd' => ['2026-12-05' => ['rooms_sold' => '10'], '2026-12-06' => ['fnb_revenue' => '']]])
            ->assertSessionHasNoErrors();
        $this->assertSame(10.0, $this->budget('2026-12-05', 'rooms_sold'));
        $this->assertNull($this->budget('2026-12-06', 'fnb_revenue'));
        $this->actingAs($this->admin)->post('/statistics/budget/days', ['month' => '2026-12', 'd' => ['2026-12-05' => ['rooms_sold' => (string) ($rooms + 1)]]])
            ->assertSessionHasErrors('d.2026-12-05.rooms_sold');
        $this->actingAs($this->admin)->post('/statistics/budget/days', ['month' => '2026-12', 'd' => ['2026-12-05' => ['room_revenue' => '-5']]])
            ->assertSessionHasErrors('d.2026-12-05.room_revenue');
        $this->actingAs($this->admin)->post('/statistics/budget/month', ['month' => '2026-13', 'total' => ['rooms_sold' => '1']])->assertSessionHasErrors('month');
        $this->assertSame(10.0, $this->budget('2026-12-05', 'rooms_sold'));
        $this->actingAs($this->admin)->get('/statistics/budget?month=2026-12')->assertOk()->assertSee('data-budget-days', false)->assertSee('name="d[2026-12-05][rooms_sold]" value="10"', false);
        $this->actingAs($this->admin)->get('/statistics/budget?year=2026')->assertOk()->assertDontSee('data-budget-empty', false);

        // Manager raporu: gün / ay / yıl bütçe kolonları
        $manager = $this->report('manager', '2026-12-01');
        $this->assertSame(['metric', 'day', 'day_budget', 'day_ly', 'mtd', 'mtd_budget', 'mtd_ly', 'ytd', 'ytd_budget', 'ytd_ly'], array_column($manager['columns'], 0));
        $this->assertSame(4, $this->row($manager, 'rooms_sold')['day_budget']);
        $this->assertSame(422.58, $this->row($manager, 'total_revenue')['day_budget']);
        $this->assertNull($this->row($manager, 'persons')['day_budget']);
        $this->assertSame(round(4 * 100 / $rooms, 1), $this->row($manager, 'occupancy')['day_budget']);

        // Bütçe / Gerçekleşen: ay toplamı 100 − 4 + 10 = 106 oda; fark ve yüzde
        $ba = $this->report('budget_actual', '2026-12-01', '2026-12-31');
        $sold = $this->row($ba, 'rooms_sold');
        $this->assertSame(106, $sold['budget_value']);
        $this->assertSame($sold['actual_value'] - 106, $sold['variance']);
        $this->assertSame(round(($sold['actual_value'] - 106) * 100 / 106, 1), $sold['variance_pct']);
        $this->assertSame(round(10000 / 106, 2), $this->row($ba, 'adr')['budget_value']);
        $this->assertSame($rooms * 31, $this->row($ba, 'rooms_available')['budget_value']);
        $this->actingAs($this->admin)->get('/reports?r=budget_actual&show=1')->assertOk()->assertSee('value="01.12.2026"', false)->assertSee(__('pms.reports.col.variance_pct'));

        // Yetki: ön büro görevlisi bütçe ekranını açamaz, menüde görmez
        $foa = $this->makeUser('FOA1', 'FOA');
        $this->actingAs($foa)->get('/statistics/budget')->assertForbidden();
        $this->actingAs($foa)->post('/statistics/budget/month', ['month' => '2026-12', 'total' => ['rooms_sold' => '1']])->assertForbidden();
        $this->assertTrue(DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.code', 'ACC')->where('p.code', 'statistics.budget')->exists());
    }
}
