<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Exceptions\NightAuditStaleException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-112: çöken / öldürülen gece kapanışının kilidi ve "running" kaydı: takılı olarak tanınır, yetkiliyle gerekçeli devralınıp sürdürülür. */
class NightAuditStaleRunTest extends DomainTestCase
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
        $codes = array_keys(NightAuditAnswers::get($this->property));
        NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);
    }

    /** Ölü süreçten kalan kapanış: kontroller bitmiş, no-show adımında kalmış. */
    private function crashed(array $process, int $minutesAgo): int
    {
        $id = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running',
            'current_step' => 'no_shows', 'started_at' => now()->subMinutes($minutesAgo + 1), 'heartbeat_at' => now()->subMinutes($minutesAgo),
            'created_at' => now(), 'updated_at' => now()->subMinutes($minutesAgo)] + $process);
        DB::table('pms_night_audit_steps')->insert([['run_id' => $id, 'code' => 'checks', 'sequence' => 1, 'status' => 'done', 'started_at' => now()],
            ['run_id' => $id, 'code' => 'no_shows', 'sequence' => 2, 'status' => 'running', 'started_at' => now()]]);

        return $id;
    }

    private function ack(): array
    {
        return array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test');
    }

    public function test_live_run_on_another_server_is_not_stale_and_blocks(): void
    {
        $this->crashed(['host' => 'other-server', 'pid' => 123], 1);
        try {
            app(NightAuditService::class)->run($this->property, null, $this->ack(), null, 'gerekçe');
            $this->fail('running audit must block');
        } catch (NightAuditException $e) {
            $this->assertNotInstanceOf(NightAuditStaleException::class, $e);
        }
        $this->expectException(NightAuditRunningException::class);
        NightAuditGate::assertPostingAllowed($this->property, '2026-12-01');
    }

    public function test_no_heartbeat_run_needs_reasoned_takeover_then_resumes_and_is_logged(): void
    {
        $id = $this->crashed(['host' => 'other-server', 'pid' => 123], 15);   // varsayılan 10 dakika
        Cache::lock('pms:night-audit:'.$this->property, 3600)->get();   // ölü sürecin kilidi
        try {   // SORU-28: Varsayılan (Suite8) takılı kapanış da kayıtları kilitler
            NightAuditGate::assertPostingAllowed($this->property, '2026-12-01');
            $this->fail('stale run keeps the business date locked');
        } catch (NightAuditRunningException) {
        }
        \App\Support\GlobalSettings::save($this->property, 'night_audit', ['stale_allows_postings' => true], null);
        NightAuditGate::assertPostingAllowed($this->property, '2026-12-01');   // ayarla takılı kapanış kayıtları kilitlemez

        try {
            app(NightAuditService::class)->run($this->property, $this->manager->id, $this->ack());
            $this->fail('stale run needs a takeover');
        } catch (NightAuditStaleException $e) {
            $this->assertSame([$id, 'no_heartbeat'], [$e->runId, $e->reason]);
            $this->assertStringContainsString('01.12.2026', $e->getMessage());
        }

        $runId = app(NightAuditService::class)->run($this->property, $this->manager->id, $this->ack(), '2026-12-01', 'Sunucu yeniden başladı — MUDUR');
        $this->assertSame($id, $runId);
        $run = DB::table('pms_night_audit_runs')->find($id);
        $this->assertSame('completed', $run->status);
        $this->assertSame(getmypid(), (int) $run->pid);
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));
        $log = DB::table('pms_audit_logs')->where('action', 'night_audit_takeover')->first();
        $this->assertSame($id, (int) $log->auditable_id);
        $this->assertStringContainsString('Sunucu yeniden başladı', $log->note);
        $this->assertSame('other-server', json_decode($log->old_values, true)['host']);
    }

    /** SORU-28: istatistik adımı bitmiş, kapanış takılı. Aradaki kayıt reddedilir (ayarla alınır); devralınca gelir / istatistik yeniden hesaplanır. */
    public function test_gap_posting_and_takeover_keep_statistics_equal_to_postings(): void
    {
        $id = $this->crashed(['host' => 'other-server', 'pid' => 123], 15);
        DB::table('pms_night_audit_steps')->where('run_id', $id)->where('code', 'no_shows')->update(['status' => 'done']);
        foreach (['accounts' => 3, 'room_charges' => 4, 'statistics' => 5] as $code => $seq) {
            DB::table('pms_night_audit_steps')->insert(['run_id' => $id, 'code' => $code, 'sequence' => $seq, 'status' => 'done', 'started_at' => now()]);
        }
        DB::table('pms_night_audit_runs')->where('id', $id)->update(['current_step' => 'advance_date']);
        $folio = \App\Domain\Cashiering\Models\Folio::query()->whereHas('reservation.room', fn ($q) => $q->where('number', '1102'))->where('window', 1)->firstOrFail();
        $code = \App\Domain\Rates\Models\TransactionCode::query()->where('property_id', $this->property)->where('code', '400')->firstOrFail();
        $revenue = fn () => (float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $this->property)->where('p.business_date', '2026-12-01')->where('t.type', 'revenue')->sum('p.net_amount');

        try {   // Varsayılan (Suite8): kapanış takılıyken de kayıt geri çevrilir (arayüzlere yeniden denenir cevabı)
            app(\App\Domain\Cashiering\Services\PostingService::class)->charge($folio, $code, 25);
            $this->fail('posting accepted while a stuck audit holds the date');
        } catch (NightAuditRunningException) {
        }
        \App\Support\GlobalSettings::save($this->property, 'night_audit', ['stale_allows_postings' => true], null);
        $gap = app(\App\Domain\Cashiering\Services\PostingService::class)->charge($folio, $code, 25);   // ayar açık: arada kayıt
        $this->assertSame('2026-12-01', $gap->business_date->toDateString());

        app(NightAuditService::class)->run($this->property, $this->manager->id, $this->ack(), '2026-12-01', 'Takıldı');
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->where('id', $id)->value('status'));
        $this->assertEqualsWithDelta($revenue(), (float) DB::table('pms_daily_revenue')->where('property_id', $this->property)->where('business_date', '2026-12-01')->sum('net_amount'), 0.001);
        $this->assertGreaterThan(0, (int) DB::table('pms_daily_revenue')->where('business_date', '2026-12-01')->where('transaction_code_id', $code->id)->count());
        $this->assertSame(1, DB::table('pms_daily_statistics')->where('property_id', $this->property)->where('business_date', '2026-12-01')->where('dimension', 'total')->count());
    }

    public function test_dead_process_on_same_host_is_stale_at_once(): void
    {
        $proc = proc_open(['true'], [], $pipes);
        $pid = proc_get_status($proc)['pid'];
        proc_close($proc);
        $this->crashed(['pid' => $pid] + NightAuditGate::process(), 0);
        $this->assertSame('process_gone', NightAuditGate::staleReason(DB::table('pms_night_audit_runs')->first()));
    }

    public function test_screen_offers_takeover_only_with_override_and_reason(): void
    {
        $this->crashed(['host' => 'other-server', 'pid' => 123], 30);
        $this->actingAs($this->manager)->get('/night-audit')->assertOk()->assertSee('data-audit-stale="no_heartbeat"', false)->assertSee('data-takeover', false);

        $form = ['business_date' => '2026-12-01', 'override' => array_fill_keys(array_keys($this->ack()), 'test')];
        $this->actingAs($this->manager)->post('/night-audit', $form)->assertSessionHas('error', fn ($m) => str_contains($m, '01.12.2026'));
        $this->actingAs($this->manager)->post('/night-audit', $form + ['do_takeover' => 1, 'takeover' => ' '])->assertSessionHas('error', __('pms.audit.takeover_reason_required'));
        $this->assertSame('running', DB::table('pms_night_audit_runs')->value('status'));
        $this->actingAs($this->manager)->post('/night-audit', $form + ['do_takeover' => 1, 'takeover' => 'Kapanış çöktü'])->assertSessionHas('status');
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->value('status'));
        $this->assertStringContainsString('Kapanış çöktü — MUDUR', DB::table('pms_audit_logs')->where('action', 'night_audit_takeover')->value('note'));
    }
}
