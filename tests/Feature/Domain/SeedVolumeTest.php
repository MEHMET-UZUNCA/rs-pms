<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use Illuminate\Support\Facades\DB;

/** Geliştirme aracı pms:seed-volume (hacim / performans ölçümü): canlıda çalışmaz; yüklenen veriyle gece kapanışı ve istatistik geri doldurma çalışır. */
class SeedVolumeTest extends DomainTestCase
{
    public function test_refused_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('pms:seed-volume')->expectsOutputToContain('APP_ENV=production')->assertFailed();
        $this->assertSame(0, DB::table('pms_reservations')->count());
    }

    public function test_small_volume_closes_the_day_and_backfills_dimensions(): void
    {
        $this->artisan('pms:seed-volume', ['--rooms' => 170, '--in-house' => 20, '--days' => 7, '--future' => 5, '--arrivals' => 2])->assertSuccessful();
        $this->assertSame('2026-12-01', substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));
        $this->assertSame(20, DB::table('pms_reservations')->where('status', 'in_house')->count());
        $this->assertSame(170, DB::table('pms_rooms')->where('is_pseudo', false)->where('is_active', true)->count());
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('status', 'posted')->whereNull('posted_posting_id')->count());
        // folyo bakiyeleri kayıtlarla tutarlı: çıkış yapanlar 0, içeridekiler kayıtların toplamı
        $this->assertEqualsWithDelta((float) DB::table('pms_postings')->sum('amount'), (float) DB::table('pms_folios')->sum('balance'), 0.01);
        $this->assertSame(7, DB::table('pms_daily_statistics')->where('dimension', 'total')->count());
        $this->artisan('pms:seed-volume')->expectsOutputToContain('zaten')->assertFailed();   // ikinci kez yüklenmez

        $this->artisan('pms:statistics-backfill', ['--property' => 'RCK'])->assertSuccessful();
        $this->assertTrue(DB::table('pms_daily_statistics')->where('dimension', 'nationality')->exists());

        $runId = app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'perf'));
        $this->assertSame('completed', DB::table('pms_night_audit_runs')->where('id', $runId)->value('status'));
        $this->assertSame(2, DB::table('pms_reservations')->where('status', 'no_show')->count());   // bugünkü gelişler
        $this->assertSame(20, (int) DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->value('rooms_sold'));
    }
}
