<?php

namespace Tests\Feature\Domain;

use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;

/**
 * SORU-31 (Varsayılan (Suite8)): çıkışı kapanan gün ya da daha önce olup çıkışı yapılmamış içerideki misafir (günübirlik dahil) kapanışı
 * durdurur; amir onayı bir gece uzatır ve geceyi normal yoldan yazar. auto_extend_due_outs açıkken kapanış kendiliğinden uzatır.
 * Olay: günübirlik 1820 odada (1102) ücretsiz iki gece kaldı, gelecek 1817 odaya giremedi.
 */
class NightAuditDueOutTest extends DomainTestCase
{
    private ReservationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ReservationService::class);
        $this->roomType('DUS', 3);
        $this->rateCode('DAY');
        $this->flatRate('DAY', 1500, '2026-11-01', '2026-12-31');
    }

    private function book(string $arrival, string $departure, bool $dayUse): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Gunubirlik, Misafir', 'nationality_code' => 'TR']);

        return $this->service->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'adults' => 2, 'is_day_use' => $dayUse,
            'room_type_id' => (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'DUS')->value('id'),
            'rate_code_id' => (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAY')->value('id'),
            'arrival_date' => $arrival, 'departure_date' => $departure,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'IND', 'name' => 'Bireysel']),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'DIR', 'name' => 'Doğrudan']),
        ]);
    }

    private function inHouse(string $arrival, string $departure, bool $dayUse, string $room = 'DUS1'): Reservation
    {
        $r = $this->book($arrival, $departure, $dayUse);
        $this->service->assignRoom($r, Room::query()->where('number', $room)->firstOrFail());

        return $this->service->checkIn($r->fresh());
    }

    private function roomCharges(Reservation $r): array
    {
        return DB::table('pms_postings as p')->join('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')->where('p.reservation_id', $r->id)
            ->where('p.kind', 'charge')->orderBy('n.stay_date')->pluck('n.stay_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    public function test_due_out_day_use_blocks_audit_until_override_which_extends_and_posts_the_night(): void
    {
        $r = $this->inHouse('2026-12-01', '2026-12-01', true);
        $preview = app(NightAuditService::class)->preview($this->property)['departures_pending'];
        $this->assertSame('block', $preview['severity']);
        $this->assertContains($r->id, $preview['items']->pluck('id')->all());

        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('Çıkışı yapılmamış günübirlik kapanışı durdurmadı');
        } catch (NightAuditException $e) {
            $this->assertStringContainsString(__('pms.audit.check.departures_pending'), $e->getMessage());
        }
        $this->assertSame(['2026-12-01', true], [$r->fresh()->departure_date->toDateString(), (bool) $r->fresh()->is_day_use]);
        $this->assertSame([], $this->roomCharges($r));

        $runId = app(NightAuditService::class)->run($this->property, null, ['departures_pending' => 'Misafir bir gece daha kalıyor']);
        $fresh = $r->fresh();
        $this->assertSame(['in_house', '2026-12-02', false], [$fresh->status, $fresh->departure_date->toDateString(), (bool) $fresh->is_day_use]);
        $this->assertSame(['2026-12-01'], $this->roomCharges($r), 'kapanan günün gecesi oda ücretiyle yazılır');
        $this->assertSame(1500.0, (float) DB::table('pms_folios')->where('reservation_id', $r->id)->sum('balance'));
        $result = json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'checks')->value('result'), true);
        $this->assertSame([$r->confirmation_number], $result['due_outs_extended']);
        $this->assertSame('Misafir bir gece daha kalıyor', DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)
            ->where('action', 'night_audit_extended')->value('note'));
        $stats = DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertSame(1, (int) $stats->rooms_sold, 'gece kalan eski günübirlik satılan odadır');
    }

    public function test_overdue_day_use_from_earlier_day_posts_every_unposted_night(): void
    {
        // 1820: günübirlik dün (30.11) girdi, çıkış yapılmadan 30.11 kapanışı (eski davranış) geçti
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-11-30']);
        $r = $this->inHouse('2026-11-30', '2026-11-30', true);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);

        app(NightAuditService::class)->run($this->property, null, ['departures_pending' => 'Gece kaldı']);
        $this->assertSame('2026-12-02', $r->fresh()->departure_date->toDateString());
        $this->assertSame(['2026-11-30', '2026-12-01'], $this->roomCharges($r), 'ücretsiz kalan geceler yazılır');
        $this->assertSame(3000.0, (float) DB::table('pms_folios')->where('reservation_id', $r->id)->sum('balance'));
    }

    public function test_setting_on_extends_automatically_without_override(): void
    {
        GlobalSettings::save($this->property, 'night_audit', ['auto_extend_due_outs' => true] + GlobalSettings::get($this->property, 'night_audit'), null);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-11-30']);
        $r = $this->inHouse('2026-11-30', '2026-12-01', false);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);
        $this->assertSame('warn', app(NightAuditService::class)->preview($this->property)['departures_pending']['severity']);

        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2026-12-02', $r->fresh()->departure_date->toDateString());
        $this->assertContains('2026-12-01', $this->roomCharges($r));
        $this->assertSame(__('pms.audit.due_out_auto_extended'), DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'night_audit_extended')->value('note'));
    }

    public function test_day_use_extension_refused_when_same_day_arrival_holds_the_room(): void
    {
        $r = $this->inHouse('2026-12-01', '2026-12-01', true);
        // 1817: aynı gün aynı odaya gelip geceleyecek (HATA-117: günübirlik odasına uyarıyla verilir); günübirlik uzarsa oda çakışır
        $next = $this->book('2026-12-01', '2026-12-03', false);
        $this->service->assignRoom($next, Room::query()->where('number', 'DUS1')->firstOrFail());

        try {
            app(NightAuditService::class)->run($this->property, null, ['departures_pending' => 'Kalıyor', 'arrivals_pending' => 'Gelmedi']);
            $this->fail('Aynı gün başka misafire verilmiş oda uzatıldı');
        } catch (NightAuditException $e) {
            $this->assertStringContainsString((string) $r->confirmation_number, $e->getMessage());
        }
        $this->assertSame(['2026-12-01', true], [$r->fresh()->departure_date->toDateString(), (bool) $r->fresh()->is_day_use]);
        $this->assertSame('held', DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('status'));
        $this->assertSame('2026-12-01', DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
    }

    /** Düşük a: amir onayı hepsi ya da hiçbiri — biri uzatılamıyorsa (oda çakışması) önce denetlenir, hiçbiri uzatılmaz. */
    public function test_override_is_all_or_nothing_when_one_reservation_clashes(): void
    {
        $free = $this->inHouse('2026-12-01', '2026-12-01', true, 'DUS2');
        $blocked = $this->inHouse('2026-12-01', '2026-12-01', true, 'DUS1');
        $next = $this->book('2026-12-01', '2026-12-03', false);   // aynı gün DUS1'e gelecek
        $this->service->assignRoom($next, Room::query()->where('number', 'DUS1')->firstOrFail());

        try {
            app(NightAuditService::class)->run($this->property, null, ['departures_pending' => 'Kalıyorlar', 'arrivals_pending' => 'Gelmedi']);
            $this->fail('Çakışmaya rağmen kapanış geçti');
        } catch (NightAuditException $e) {
            $this->assertStringContainsString((string) $blocked->confirmation_number, $e->getMessage());
            $this->assertStringNotContainsString((string) $free->confirmation_number, $e->getMessage());

        }
        foreach ([$free, $blocked] as $r) {
            $this->assertSame(['2026-12-01', true], [$r->fresh()->departure_date->toDateString(), (bool) $r->fresh()->is_day_use], 'kimse uzatılmamalı');
            $this->assertSame([], $this->roomCharges($r));
        }
        $this->assertSame(0, DB::table('pms_audit_logs')->where('action', 'night_audit_extended')->count());
        $this->assertSame('held', DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('status'));
    }

    /** Düşük g: birden çok çakışmada hepsi iletide, yol gösterici cümle ("çıkışını yapın ya da taşıyın") bir kez ve sonda. */
    public function test_several_clashes_are_listed_with_the_hint_once(): void
    {
        $guests = [];
        foreach (['DUS1', 'DUS3'] as $room) {
            $guests[] = $this->inHouse('2026-12-01', '2026-12-01', true, $room);
            $this->service->assignRoom($this->book('2026-12-01', '2026-12-03', false), Room::query()->where('number', $room)->firstOrFail());
        }
        try {
            app(NightAuditService::class)->run($this->property, null, ['departures_pending' => 'Kalıyorlar', 'arrivals_pending' => 'Gelmedi']);
            $this->fail('Çakışmaya rağmen kapanış geçti');
        } catch (NightAuditException $e) {
            foreach ($guests as $r) {
                $this->assertStringContainsString((string) $r->confirmation_number, $e->getMessage());
            }
            $this->assertSame(1, substr_count($e->getMessage(), __('pms.audit.err_extend_hint')));
            $this->assertStringEndsWith(__('pms.audit.err_extend_hint'), $e->getMessage());
        }
    }
}
