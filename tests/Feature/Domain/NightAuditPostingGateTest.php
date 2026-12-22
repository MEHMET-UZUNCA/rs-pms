<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Pos\Simphony\Frame;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Domain\Rates\Models\TransactionCode;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** HATA-106: gece kapanışı çalışırken folyo kaydı alınmaz (eski tarihe, gelir hesaplandıktan sonra kayıt düşmesin); arayüzler yeniden dener. */
class NightAuditPostingGateTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026, 1102 Yılmaz içeride
    }

    private function running(string $status = 'running'): int
    {
        return DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => $status,
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function folio(): Folio
    {
        return Folio::query()->whereHas('reservation.room', fn ($q) => $q->where('number', '1102'))->where('window', 1)->firstOrFail();
    }

    public function test_posting_refused_while_audit_runs_and_allowed_for_the_audit_itself(): void
    {
        $code = TransactionCode::query()->where('property_id', $this->property)->where('code', '400')->firstOrFail();
        $runId = $this->running();
        try {
            app(PostingService::class)->charge($this->folio(), $code, 10);
            $this->fail('posting accepted while night audit is running');
        } catch (NightAuditRunningException $e) {
            $this->assertStringContainsString('01.12.2026', $e->getMessage());
        }
        // kapanışın kendi kayıtları (oda ücreti, no-show cezası) geçer
        $posting = NightAuditGate::during($this->property, fn () => app(PostingService::class)->charge($this->folio(), $code, 10));
        $this->assertSame('2026-12-01', $posting->business_date->toDateString());

        // yarıda kalan (failed) kapanış kayıtları kilitlemez
        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'failed']);
        $this->assertNotNull(app(PostingService::class)->charge($this->folio(), $code, 10)->id);
    }

    public function test_crashed_or_blocked_audit_does_not_stay_running(): void
    {
        $audit = fn () => app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        // kontrolde durdu: "held"
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('demo departures should block');
        } catch (NightAuditException) {
        }
        $this->assertSame('held', DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('status'));

        // bir adımda beklenmeyen hata: kapanış "failed" olur, adım hatasıyla; kayıtlar yeniden açılır
        NightAuditAnswers::save($this->property, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'continue'), null);
        $this->mock(PostingService::class, function ($m) {
            $m->shouldReceive('routedFolio')->andReturn(null);
            $m->shouldReceive('charge')->andThrow(new \RuntimeException('disk dolu'));
        });
        try {
            $audit();
            $this->fail('crash expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('disk dolu', $e->getMessage());
        }
        $run = DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->first();
        $this->assertSame('failed', $run->status);
        $this->assertSame(['failed', 'disk dolu'], array_values((array) DB::table('pms_night_audit_steps')->where('run_id', $run->id)->where('status', 'failed')->first(['status', 'error'])));
        NightAuditGate::assertPostingAllowed($this->property, '2026-12-01');   // istisna yok
    }

    public function test_pbx_gets_na_and_retry_posts_after_audit(): void
    {
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['is_active' => true]);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
        $ps = new FiasRecord('PS', ['RN' => '1102', 'TA' => '1250', 'DD' => '05331234567', 'DU' => '000215', 'DA' => '261201', 'TI' => '101500', 'P#' => '55']);
        $before = (float) $this->folio()->balance;

        $runId = $this->running();
        $this->assertSame('NA', app(PbxService::class)->handle($interface, $ps)[0]->get('AS'));
        $this->assertSame($before, (float) $this->folio()->balance);

        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'failed']);
        $this->assertSame('OK', app(PbxService::class)->handle($interface, $ps)[0]->get('AS'));   // aynı P# yeniden: bu kez yazılır
        $this->assertSame($before + 12.5, (float) $this->folio()->balance);
        $this->assertSame(['posted'], DB::table('pms_pbx_calls')->pluck('status')->all());
    }

    public function test_simphony_check_declined_with_retry_text_then_posted_on_resend(): void
    {
        $interface = (int) DB::table('pms_pos_interfaces')->where('system', 'simphony')->value('id');
        $pad = fn (array $v, int $n) => array_map(fn ($i) => number_format((float) ($v[$i] ?? 0), 2, '.', ''), range(1, $n));
        $fields = ['1102', str_pad('1102/YILMAZ', 40), 'S1', '601', '100.00', '16', ...$pad([1 => 100], 16), '16', ...$pad([], 16), '14', ...$pad([], 14),
            '63', ...$pad([1 => 100], 63), '9201', '1010', '1', '15', '2', '20261201', '11:36:46', '0.00'];
        $send = fn (string $seq) => Frame::decode(app(MessageHandler::class)->handleRaw($interface,
            (new Frame('000000006MF_ENH          ', $seq, false, 'IFC_CHG_PST', $fields))->encode()));
        $before = (float) $this->folio()->balance;

        $runId = $this->running();
        $declined = $send('01');
        $this->assertNotSame(['N', 'P'], array_slice($declined->fields, 0, 2));
        $this->assertStringContainsString(MessageHandler::AUDIT_RETRY_TEXT, implode('|', $declined->fields));
        $this->assertSame('night_audit_running', DB::table('pms_pos_postings')->where('check_number', '9201')->value('reject_reason'));

        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'failed']);
        $this->assertSame(['N', 'P'], array_slice($send('02')->fields, 0, 2));
        $this->assertSame($before + 100, (float) $this->folio()->balance);
        $this->assertSame(['accepted'], DB::table('pms_pos_postings')->where('check_number', '9201')->pluck('status')->all());
    }
}
