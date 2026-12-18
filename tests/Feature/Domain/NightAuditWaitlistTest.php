<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Reservation;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** HATA-123: gelişi geçen bekleme listesi rezervasyonu gece kapanışında iptal edilir (Varsayılan (Suite8): açık). */
class NightAuditWaitlistTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
    }

    /** İki bekleme listesi: biri gelişi geçmiş (bugün), biri ileride. */
    private function waitlist(): array
    {
        $rows = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-01')
            ->whereNull('room_id')->orderBy('id')->limit(2)->get();
        $this->assertCount(2, $rows);
        DB::table('pms_reservations')->where('id', $rows[0]->id)->update(['status' => 'waitlist', 'arrival_date' => '2026-12-01']);
        DB::table('pms_reservations')->where('id', $rows[1]->id)->update(['status' => 'waitlist']);

        return [$rows[0]->fresh(), $rows[1]->fresh()];
    }

    private function audit(): int
    {
        return app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
    }

    public function test_past_arrival_waitlist_is_cancelled_with_reason_and_listed(): void
    {
        [$past, $future] = $this->waitlist();
        $runId = $this->audit();

        $past->refresh();
        $this->assertSame('cancelled', $past->status);
        $this->assertSame('WLX', DB::table('pms_reason_codes')->where('id', $past->cancel_reason_code_id)->value('code'));
        $this->assertSame('waitlist', $future->fresh()->status);
        $this->assertSame(0, (int) DB::table('pms_postings')->whereIn('folio_id', DB::table('pms_folios')->where('reservation_id', $past->id)->pluck('id'))->count());   // ceza yok
        $result = json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'no_shows')->value('result'), true);
        $this->assertSame([$past->confirmation_number ?: '#'.$past->id], $result['waitlist_cancelled']);
        $this->assertSame('waitlist', DB::table('pms_reservation_status_logs')->where('reservation_id', $past->id)->where('to_status', 'cancelled')->value('from_status'));
    }

    public function test_setting_off_keeps_waitlist(): void
    {
        GlobalSettings::save($this->property, 'night_audit', ['cancel_expired_waitlist' => false], null);
        [$past] = $this->waitlist();
        $this->audit();
        $this->assertSame('waitlist', $past->fresh()->status);
    }
}
