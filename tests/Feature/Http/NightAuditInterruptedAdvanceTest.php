<?php

namespace Tests\Feature\Http;

use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * HATA-128: iş günü ilerledikten sonra kesilen gece kapanışı (ör. biten OOO işlenirken). Suite8: devralma / yeniden çalıştırma kesilen günün
 * kalan adımlarını sürdürür, yeni günü kapatmaz; ekran takılı / yarıda kalan kapanışı gösterir; yeni günün kayıtları kapanmaz.
 */
class NightAuditInterruptedAdvanceTest extends DomainTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->manager = User::create(['username' => 'MUDUR', 'name' => 'Müdür', 'email' => 'mudur@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->manager->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        NightAuditAnswers::save($this->property, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'continue'), null);
        $this->travelTo('2026-12-02 02:00:00');
    }

    private function ack(): array
    {
        return array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test');
    }

    private function businessDate(): string
    {
        return substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
    }

    /** Kapanış iş günü ilerledikten sonra (new_day adımında, biten OOO işlenirken) hata verir. */
    private function crashAfterTheDateMove(): int
    {
        $this->partialMock(HousekeepingService::class, fn ($m) => $m->shouldReceive('expireOutages')->once()->andThrow(new \RuntimeException('süreç öldürüldü')));
        try {
            app(NightAuditService::class)->run($this->property, $this->manager->id, $this->ack(), '2026-12-01');
            $this->fail('crash expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('süreç öldürüldü', $e->getMessage());
        }
        $this->forgetMock(HousekeepingService::class);

        return (int) DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('id');
    }

    public function test_rerun_after_crash_resumes_the_interrupted_day_and_never_closes_the_new_one(): void
    {
        $runId = $this->crashAfterTheDateMove();
        // advance_date tek işlemde bitti: tarih ilerledi, kapanan gün "closed"; sonraki işler (new_day) yarıda
        $this->assertSame('2026-12-02', $this->businessDate());
        $this->assertSame('closed', DB::table('pms_business_dates')->where('business_date', '2026-12-01')->value('status'));
        $steps = DB::table('pms_night_audit_steps')->where('run_id', $runId)->pluck('status', 'code')->all();
        $this->assertSame(['done', 'failed'], [$steps['advance_date'], $steps['new_day']]);
        $this->assertSame($runId, (int) NightAuditService::interrupted($this->property)?->id);
        // yeni günün kayıtları kapanmaz
        $this->assertFalse(NightAuditGate::blocksPostings($this->property, '2026-12-02'));

        // ekran yarıda kalan günü gösterir, kesilen günle çalıştırır
        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('data-audit-interrupted="2026-12-01"', $html);
        $this->assertStringContainsString('name="business_date" value="2026-12-01"', $html);
        $this->assertStringContainsString('data-step="new_day" data-status="failed"', $html);

        $this->actingAs($this->manager)->post('/night-audit', ['business_date' => '2026-12-01'])->assertSessionHas('status');
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->where('id', $runId)->value('status'));
        $this->assertSame('done', DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'new_day')->value('status'));
        $this->assertSame('2026-12-02', $this->businessDate());   // ikinci kez ilerlemedi
        $this->assertFalse(DB::table('pms_night_audit_runs')->where('business_date', '2026-12-02')->exists());   // yeni gün kapanmadı
        $this->assertNull(NightAuditService::interrupted($this->property));
        $this->assertNotNull(DB::table('pms_night_audit_runs')->where('id', $runId)->value('report_pack'));
    }

    public function test_killed_run_at_new_day_shows_stuck_banner_and_takeover_resumes_its_own_date(): void
    {
        $runId = $this->crashAfterTheDateMove();
        // süreç öldürülmüş gibi: "running", başka sunucu, sinyal 15 dakika önce; advance_date adımı da "running" (işlem bitmiş, adım işaretlenmemiş)
        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'running', 'current_step' => 'new_day', 'host' => 'other-server', 'pid' => 123,
            'heartbeat_at' => now()->subMinutes(15), 'updated_at' => now()->subMinutes(15)]);
        DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'advance_date')->update(['status' => 'running']);

        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('data-audit-stale="no_heartbeat"', $html);
        $this->assertStringContainsString('data-audit-interrupted="2026-12-01"', $html);
        $this->assertFalse(NightAuditGate::blocksPostings($this->property, '2026-12-02'));

        // eski sekme yeni günü gönderse de devralma kesilen günü sürdürür
        $this->actingAs($this->manager)->post('/night-audit', ['business_date' => '2026-12-02', 'do_takeover' => 1, 'takeover' => 'Sunucu yeniden başladı'])
            ->assertSessionHas('status');
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->where('id', $runId)->value('status'));
        $this->assertSame('2026-12-02', $this->businessDate());
        $this->assertFalse(DB::table('pms_night_audit_runs')->where('business_date', '2026-12-02')->exists());
        $advance = json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'advance_date')->value('result'), true);
        $this->assertTrue($advance['already_advanced']);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'night_audit_takeover')->count());

        // sonraki gün normal kapanır
        $this->travelTo('2026-12-03 02:00:00');
        $next = app(NightAuditService::class)->run($this->property, $this->manager->id, $this->ack(), '2026-12-02');
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_night_audit_runs')->where('id', $next)->value('business_date'), 0, 10));
        $this->assertSame('2026-12-03', $this->businessDate());
    }

    /**
     * HATA-130: eski bir kırık çalışma (28.11, iş günü ilerletme adımında süreç gitmiş) sonraki günler kapandıktan sonra "yarıda kaldı"
     * sayılmaz: kapanış bugünü (01.12) kapatır, eski çalışma "yerine geçildi" olur, ileti boş değildir.
     */
    public function test_old_broken_run_is_not_resumed_after_later_days_closed_and_gets_superseded(): void
    {
        $old = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-11-28', 'status' => 'running',
            'current_step' => 'advance_date', 'pid' => 999999, 'host' => gethostname(), 'started_at' => now()->subDays(3), 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
        DB::table('pms_night_audit_steps')->insert(['run_id' => $old, 'code' => 'advance_date', 'sequence' => 6, 'status' => 'running', 'started_at' => now()->subDays(3)]);
        foreach (['2026-11-29', '2026-11-30'] as $day) {
            DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => $day, 'status' => 'completed',
                'started_at' => now()->subDay(), 'finished_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        }
        $this->assertNull(NightAuditService::interrupted($this->property));
        $this->actingAs($this->manager)->get('/night-audit')->assertOk()->assertDontSee('data-audit-interrupted', false);

        $r = $this->actingAs($this->manager)->post('/night-audit', ['business_date' => '2026-12-01', 'override' => $this->ack()]);
        $r
            ->assertSessionHas('status', fn ($m) => str_contains($m, '01.12.2026') && str_contains($m, '02.12.2026'));
        $this->assertSame('2026-12-02', $this->businessDate());
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('status'));
        $row = DB::table('pms_night_audit_runs')->where('id', $old)->first();
        $this->assertSame('superseded', $row->status);
        $this->assertStringContainsString('01.12.2026', (string) $row->notes);
        $this->assertTrue(DB::table('pms_audit_logs')->where('action', 'superseded')->exists());
        // eski gün yeniden işlenmedi (istatistik / new_day adımı yazılmadı)
        $this->assertSame(1, DB::table('pms_night_audit_steps')->where('run_id', $old)->count());
    }

    /** HATA-130: boş iletili kapanış hatası ekranda genel bir ileti gösterir. */
    public function test_empty_audit_error_message_is_replaced(): void
    {
        $this->mock(NightAuditService::class, fn ($m) => $m->shouldReceive('run')->andThrow(new NightAuditException('')));
        $this->actingAs($this->manager)->post('/night-audit', ['business_date' => '2026-12-01'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, __('pms.audit.failed_unknown')));
    }
}
