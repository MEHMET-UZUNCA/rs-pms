<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** Düşük 2: tutarı 0 olan oda satırı gece kapanışında yazılmaz — Varsayılan (Suite8); post_zero_room_charges ile yazılır. */
class NightAuditZeroRoomChargeTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026, 1102 Yılmaz içeride
    }

    private function zeroNight(): object
    {
        $night = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.status', 'in_house')->where('n.stay_date', '2026-12-01')->where('n.status', 'expected')
            ->where('n.is_complimentary', false)->where('n.is_house_use', false)->orderBy('n.id')->first(['n.id', 'n.reservation_id']);
        $this->assertNotNull($night);
        DB::table('pms_reservation_nights')->where('id', $night->id)->update(['amount' => 0, 'package_id' => null]);
        DB::table('pms_rate_codes')->where('id', DB::table('pms_reservation_nights')->where('id', $night->id)->value('rate_code_id'))->update(['package_id' => null]);

        return $night;
    }

    private function audit(): void
    {
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
    }

    public function test_zero_room_line_is_not_posted_by_default(): void
    {
        $night = $this->zeroNight();
        $this->audit();
        $row = DB::table('pms_reservation_nights')->where('id', $night->id)->first();
        $this->assertSame(['posted', null], [$row->status, $row->posted_posting_id]);
        $this->assertSame(0, DB::table('pms_postings')->where('reservation_night_id', $night->id)->count());
        $this->assertGreaterThan(0, DB::table('pms_postings')->where('source', 'night_audit')->count());   // diğer geceler yazıldı
    }

    public function test_setting_posts_zero_room_line(): void
    {
        GlobalSettings::save($this->property, 'night_audit', ['post_zero_room_charges' => true], null);
        $night = $this->zeroNight();
        $this->audit();
        $posting = DB::table('pms_postings')->where('reservation_night_id', $night->id)->first();
        $this->assertNotNull($posting);
        $this->assertEqualsWithDelta(0.0, (float) $posting->amount, 0.001);
        $this->assertSame((int) $posting->id, (int) DB::table('pms_reservation_nights')->where('id', $night->id)->value('posted_posting_id'));
    }
}
