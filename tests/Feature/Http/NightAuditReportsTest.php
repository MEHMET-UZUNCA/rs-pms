<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Gece kapanışı raporları (SORU-18 A serisi): no-show listesi, kalan geliş / çıkış, Room & Rate Check, kapanış paketi. */
class NightAuditReportsTest extends DomainTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; bugün gelmesi gereken 4 rezervasyon henüz gelmedi
        $this->manager = User::create(['username' => 'MUDUR', 'name' => 'Müdür', 'email' => 'mudur@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->manager->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    /** Bütün kontroller "devam" cevabıyla gece kapanışı; kapanan günün paketi döner. */
    private function audit(): array
    {
        $bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
        $codes = array_keys(NightAuditAnswers::get($this->property));
        NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);
        app(NightAuditService::class)->run($this->property, $this->manager->id, array_fill_keys($codes, 'test'));

        return json_decode((string) DB::table('pms_night_audit_runs')->where('business_date', $bd)->value('report_pack'), true);
    }

    public function test_no_show_report_live_and_in_night_audit_pack(): void
    {
        $expected = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('r.property_id', $this->property)
            ->whereIn('r.status', ['confirmed', 'tentative'])->where('r.arrival_date', '2026-12-01')->pluck('p.display_name')->sort()->values()->all();
        $this->assertNotEmpty($expected);

        $pack = $this->audit();
        $rows = $pack['reports']['no_shows']['rows'];
        $this->assertSame($expected, collect($rows)->pluck('guest')->sort()->values()->all());
        $this->assertSame(count($expected), $pack['reports']['no_shows']['totals']['guest']);
        $this->assertNotEmpty($rows[0]['res_type']);

        // canlı rapor: tarih süzgeciyle aynı liste; başka günde boş
        $html = $this->actingAs($this->manager)->get('/reports?r=no_shows&show=1&from=01.12.2026')->assertOk()->getContent();
        foreach ($expected as $guest) {
            $this->assertStringContainsString(e($guest), $html);
        }
        $csv = $this->actingAs($this->manager)->get('/reports?r=no_shows&format=csv&from=30.11.2026')->assertOk()->streamedContent();
        $this->assertStringNotContainsString($expected[0], $csv);
        // arşivden kapanan günün haliyle açılır
        $this->actingAs($this->manager)->get('/reports?r=no_shows&archive=01.12.2026')->assertOk()->assertSee('data-archive-banner', false)->assertSee(e($expected[0]), false);
    }
}
