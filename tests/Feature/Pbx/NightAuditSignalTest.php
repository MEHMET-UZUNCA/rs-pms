<?php

namespace Tests\Feature\Pbx;

use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Gece kapanışı arayüzlere FIAS NS (başladı) / NE (bitti) gönderir — Suite8 / IFC8. docs/16-arayuzler.md */
class NightAuditSignalTest extends DomainTestCase
{
    private object $interface;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['is_active' => true]);
        $this->interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
    }

    /** Santral bağlantıda NS / NE'yi LR ile bildirir (IFC8: LR|RINS|FLDATI|). */
    private function declare(array $types = ['NS', 'NE']): void
    {
        $pbx = app(PbxService::class);
        foreach ($types as $type) {
            $pbx->handle($this->interface, FiasRecord::decode('LR|RI'.$type.'|FLDATI|'));
        }
    }

    private function audit(): int
    {
        return app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
    }

    /** @return list<string> */
    private function signals(): array
    {
        return DB::table('pms_pbx_messages')->where('direction', 'out')->whereIn('record_type', ['NS', 'NE'])->orderBy('id')->pluck('payload')->all();
    }

    public function test_declared_interface_gets_ns_and_ne_around_the_audit(): void
    {
        $this->declare();
        $before = (int) DB::table('pms_pbx_messages')->max('id');
        $this->audit();

        $signals = $this->signals();
        $this->assertCount(2, $signals);
        $this->assertMatchesRegularExpression('/^NS\|DA\d{6}\|TI\d{6}\|$/', $signals[0]);
        $this->assertMatchesRegularExpression('/^NE\|DA\d{6}\|TI\d{6}\|$/', $signals[1]);
        // NS kapanışın kuyruğa yazdığı ilk, NE son mesaj (arada kapanışın yaptığı no-show vb. mesajlar)
        $out = DB::table('pms_pbx_messages')->where('direction', 'out')->where('id', '>', $before)->orderBy('id')->pluck('record_type')->all();
        $this->assertSame('NS', $out[0]);
        $this->assertSame('NE', end($out));
        $this->assertSame(['pending', 'pending'], DB::table('pms_pbx_messages')->whereIn('record_type', ['NS', 'NE'])->pluck('status')->all());
    }

    public function test_ne_is_sent_when_the_audit_stops_at_the_checks(): void
    {
        $this->declare();
        try {
            app(NightAuditService::class)->run($this->property);   // demo verisinde çıkışı geçmiş misafir: kontrolde durur
            $this->fail('demo departures should block');
        } catch (NightAuditException) {
        }
        $this->assertSame('held', DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('status'));
        $this->assertSame(['NS', 'NE'], array_map(fn ($p) => substr($p, 0, 2), $this->signals()));
    }

    public function test_interface_that_did_not_declare_ns_ne_gets_nothing_by_default(): void
    {
        $this->declare(['GI']);   // LR var ama NS / NE yok (iPECS logundaki gibi)
        $this->audit();
        $this->assertSame([], $this->signals());
    }

    public function test_setting_always_and_off(): void
    {
        GlobalSettings::save($this->property, 'night_audit', ['interface_signal' => 'always'], null);
        $this->assertSame(1, app(PbxService::class)->nightAudit($this->property, true));
        $this->assertSame(['NS'], array_map(fn ($p) => substr($p, 0, 2), $this->signals()));

        GlobalSettings::save($this->property, 'night_audit', ['interface_signal' => 'off'], null);
        $this->declare();
        $this->assertSame(0, app(PbxService::class)->nightAudit($this->property, false));
        $this->assertCount(1, $this->signals());
    }

    public function test_declared_fields_are_conformed_and_posting_during_audit_still_gets_na(): void
    {
        $this->declare();
        $this->assertSame('NS|DA261201|TI235900|', PbxService::conform(new FiasRecord('NS', ['DA' => '261201', 'TI' => '235900', 'XX' => '1']),
            json_decode((string) DB::table('pms_pbx_interfaces')->where('id', $this->interface->id)->value('link_records'), true))->text());

        // HATA-106 korunur: kapanış "running" iken ücret AS=NA
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $ps = new FiasRecord('PS', ['RN' => '1102', 'TA' => '1250', 'DD' => '05331234567', 'DU' => '000215', 'DA' => '261201', 'TI' => '101500', 'P#' => '77']);
        $this->assertSame('NA', app(PbxService::class)->handle($this->interface, $ps)[0]->get('AS'));
    }
}
