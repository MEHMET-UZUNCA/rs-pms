<?php

namespace Tests\Feature\Migration;

use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Geçiş Merkezi: paralel dönem canlı eşitlemesi, elle yapılanın korunması, arayüz sessizliği, mutabakat, ayarlar (docs/18). Veriler uydurmadır. */
class MigrationCenterTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

    private int $rate;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->type = $this->roomType('DBL', 8);
        $this->rate = $this->rateCode();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
    }

    /** Fidelio'dan aktarılmış rezervasyon (legacy_id). */
    private function legacy(string $id, string $status, ?string $room = null, string $arrival = '2026-12-01', int $nights = 2): Reservation
    {
        $res = $this->reservation($this->type, $this->rate, $arrival, $nights, $status);
        $roomId = $room ? DB::table('pms_rooms')->where('number', $room)->value('id') : null;
        DB::table('pms_reservations')->where('id', $res)->update(['legacy_system' => 'fidelio', 'legacy_id' => $id, 'room_id' => $roomId]);
        DB::table('pms_reservation_nights')->where('reservation_id', $res)->update(['room_id' => $roomId]);
        if ($status === 'in_house') {
            DB::table('pms_rooms')->where('id', $roomId)->update(['fo_status' => 'occupied', 'current_reservation_id' => $res]);
            DB::table('pms_reservations')->where('id', $res)->update(['checked_in_at' => now(), 'check_in_business_date' => $arrival]);
        }

        return Reservation::query()->findOrFail($res);
    }

    /** Fidelio RESERVATIONINFO satırı (gece başına). */
    private static function row(string $id, int $calc, ?string $room, string $arrival = '2026-12-01', string $departure = '2026-12-03', array $extra = []): array
    {
        return array_merge(['RESERVATION_ID' => $id, 'DETAIL_DATE' => $arrival, 'ARRIVALDATE' => $arrival, 'DEPARTUREDATE' => $departure,
            'ROOMNUMBER' => $room ?? '', 'CALCULATEDSTATUS' => $calc, 'RESERVATIONSTATUS' => 1, 'GUESTNAME' => 'MISAFIR '.$id], $extra);
    }

    private function room(string $number): int
    {
        return (int) DB::table('pms_rooms')->where('number', $number)->value('id');
    }

    public function test_live_sync_applies_check_in_out_move_cancel_keeps_manual_and_stays_silent(): void
    {
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->update(['is_active' => true]);
        $arrival = $this->legacy('5001', 'confirmed');
        $departing = $this->legacy('5002', 'in_house', 'DBL2', '2026-11-30', 2);
        $folio = DB::table('pms_folios')->insertGetId(['property_id' => $this->property, 'folio_number' => 'F5002', 'type' => 'guest', 'reservation_id' => $departing->id,
            'window' => 1, 'status' => 'open', 'balance' => 450, 'opened_business_date' => '2026-11-30', 'created_at' => now(), 'updated_at' => now()]);
        $mover = $this->legacy('5003', 'in_house', 'DBL3', '2026-11-30', 3);
        $cancel = $this->legacy('5004', 'confirmed', null, '2026-12-02');
        // Personel RS PMS'te elle oda atayıp giriş yaptı (deneme); Fidelio henüz giriş yapmadı
        $manual = $this->legacy('5005', 'confirmed');
        $service = app(ReservationService::class);
        $service->checkIn($service->assignRoom($manual, Room::query()->findOrFail($this->room('DBL5')), $this->user->id), $this->user->id);

        $this->source->live = [
            self::row('5001', 3, 'DBL1'),
            self::row('5002', 6, 'DBL2', '2026-11-30', '2026-12-01'),
            self::row('5003', 3, 'DBL4', '2026-11-30', '2026-12-03', ['DETAIL_DATE' => '2026-12-01']),
            self::row('5004', 0, null, '2026-12-02', '2026-12-04', ['RESERVATIONSTATUS' => 3]),
            self::row('5005', 0, 'DBL6'),
        ];
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats);

        $this->assertSame(['in_house', $this->room('DBL1')], [$arrival->fresh()->status, (int) $arrival->fresh()->room_id]);
        $this->assertSame('checked_out', $departing->fresh()->status);
        $f = DB::table('pms_folios')->where('id', $folio)->first();
        // Ödeme istenmedi; bakiye kaldığı için folyo açık kalır ve mutabakat için işaretlenir (HATA-30)
        $this->assertSame(['open', 450.0], [$f->status, (float) $f->balance]);
        $this->assertSame(['flagged'], DB::table('pms_migration_changes')->where('legacy_id', '5002')->where('field', 'folio')->pluck('result')->all());
        $this->assertSame($this->room('DBL4'), (int) $mover->fresh()->room_id);
        $this->assertSame('fidelio_sync', DB::table('pms_reservation_room_moves')->where('reservation_id', $mover->id)->value('source'));
        $this->assertSame('cancelled', $cancel->fresh()->status);
        // Elle yapılan korunur: giriş geri alınmaz, oda değişmez; fark kayda geçer
        $this->assertSame(['in_house', $this->room('DBL5')], [$manual->fresh()->status, (int) $manual->fresh()->room_id]);
        $this->assertSame(['status', 'room'], DB::table('pms_migration_changes')->where('legacy_id', '5005')->where('result', 'kept_manual')->orderBy('id')->pluck('field')->all());

        // Kaynak işaretleri ve değişiklik kaydı
        $this->assertSame('fidelio_sync', DB::table('pms_reservation_status_logs')->where('reservation_id', $arrival->id)->where('to_status', 'in_house')->value('source'));
        $this->assertSame('manual', DB::table('pms_reservation_status_logs')->where('reservation_id', $manual->id)->where('to_status', 'in_house')->value('source'));
        $this->assertEqualsCanonicalizing(['5001', '5002', '5003', '5004'], DB::table('pms_migration_changes')->where('result', 'applied')->distinct()->pluck('legacy_id')->all());
        $this->assertSame(['confirmed', 'in_house'], [DB::table('pms_migration_changes')->where('legacy_id', '5001')->where('field', 'status')->value('old_value'),
            DB::table('pms_migration_changes')->where('legacy_id', '5001')->where('field', 'status')->value('new_value')]);

        // Paralel dönem: santrale hiçbir şey gönderilmez (elle giriş dahil)
        $this->assertGreaterThan(0, DB::table('pms_pbx_messages')->where('status', 'suppressed')->count());
        $this->assertSame(0, DB::table('pms_pbx_messages')->where('status', 'pending')->count());

        // İkinci çalışma: değişiklik yok, kayıt çoğalmaz (elle korunan fark yine yazılır)
        $before = DB::table('pms_migration_changes')->where('result', 'applied')->count();
        app(LiveSyncService::class)->run($this->property);
        $this->assertSame($before, DB::table('pms_migration_changes')->where('result', 'applied')->count());
    }

    public function test_silence_follows_the_switch_and_mode(): void
    {
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->update(['is_active' => true]);
        $service = app(ReservationService::class);
        $a = $this->reservation($this->type, $this->rate, '2026-12-01', 1);
        $service->checkIn($service->assignRoom(Reservation::query()->findOrFail($a), Room::query()->findOrFail($this->room('DBL1')), $this->user->id), $this->user->id);
        $this->assertSame(0, DB::table('pms_pbx_messages')->where('status', 'pending')->count());

        // Santral sessizliği kapatılınca (paralel dönem sürerken) santrale gider, TV hâlâ sessiz
        MigrationSettings::for($this->property)->update(['modules' => ['silence_pbx' => ['enabled' => false]]], $this->user->id);
        $b = $this->reservation($this->type, $this->rate, '2026-12-01', 1);
        $service->checkIn($service->assignRoom(Reservation::query()->findOrFail($b), Room::query()->findOrFail($this->room('DBL2')), $this->user->id), $this->user->id);
        $kinds = DB::table('pms_pbx_messages as m')->join('pms_pbx_interfaces as i', 'i.id', '=', 'm.pbx_interface_id')->where('m.reservation_id', $b)
            ->selectRaw('i.kind, m.status')->distinct()->get()->map(fn ($r) => $r->kind.':'.$r->status)->sort()->values()->all();
        $this->assertSame(['pbx:pending', 'tv:suppressed'], $kinds);

        // Geçiş tamamlandı: hiçbir kanal sessiz değil; gece kapanışı serbest
        MigrationSettings::for($this->property)->update(['mode' => 'done', 'modules' => ['night_audit' => ['enabled' => false]]], $this->user->id);
        $this->assertFalse(MigrationSettings::for($this->property)->silenced('tv'));
        $this->assertTrue(MigrationSettings::for($this->property)->nightAuditAllowed());
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], $this->user->id);
        $this->expectException(NightAuditException::class);
        app(NightAuditService::class)->run($this->property, $this->user->id);
    }

    public function test_reconciliation_lists_differences_and_manual_test_results(): void
    {
        $same = $this->legacy('6001', 'in_house', 'DBL1', '2026-11-30');
        $otherRoom = $this->legacy('6002', 'in_house', 'DBL2', '2026-11-30');
        $onlyRs = $this->legacy('6003', 'in_house', 'DBL3', '2026-11-30');
        DB::table('pms_folios')->insert(['property_id' => $this->property, 'folio_number' => 'F6001', 'type' => 'guest', 'reservation_id' => $same->id,
            'window' => 1, 'status' => 'open', 'balance' => 300, 'opened_business_date' => '2026-11-30', 'created_at' => now(), 'updated_at' => now()]);
        // Elle giriş (deneme): Fidelio'da da aynı odada içeride → başarılı
        $manual = $this->legacy('6005', 'confirmed');
        $service = app(ReservationService::class);
        $service->checkIn($service->assignRoom($manual, Room::query()->findOrFail($this->room('DBL5')), $this->user->id), $this->user->id);

        $this->source->live = [
            self::row('6001', 3, 'DBL1', '2026-11-30'), self::row('6002', 3, 'DBL7', '2026-11-30'), self::row('6004', 3, 'DBL4', '2026-11-30'),
            self::row('6005', 3, 'DBL5'),
        ];
        $this->source->postings = [['POSTING_ID' => 1, 'POSTING_RES_ID' => '6001', 'POSTING_WINDOW_ID' => 1, 'CDT' => 1, 'POSTING_SUMUPAMOUNT' => '250', 'POSTING_LEDGERSTATUS' => 0]];
        $r = app(ReconciliationService::class)->run($this->property, '2026-12-01');
        $this->assertNull($r['error']);
        $lines = collect($r['lines']);
        $in = $lines->where('section', 'in_house')->pluck('detail')->all();
        $this->assertContains(__('pms.recon.only_source'), $in);
        $this->assertContains(__('pms.recon.only_rs'), $in);
        $this->assertContains(__('pms.recon.room_differs', ['rs' => 'DBL2', 'source' => 'DBL7']), $in);
        $this->assertSame(3, $r['summary']['in_house']['diff']);
        $this->assertSame(2, $r['summary']['in_house']['ok']);
        $this->assertSame(1, $lines->where('section', 'balances')->where('kind', 'diff')->count());   // 300 ↔ 250
        $this->assertSame('ok', $lines->firstWhere('section', 'manual')['kind']);
        unset($otherRoom, $onlyRs);

        // Ekran: özet ve satırlar
        $this->actingAs($this->user)->get(route('migration.reconciliation', ['tarih' => '01.12.2026']))->assertOk()
            ->assertSee('data-recon-summary', false)->assertSee(__('pms.recon.only_rs'));
    }

    public function test_center_screen_mode_modules_checks_checklist_and_audit(): void
    {
        $this->actingAs($this->user);
        $this->get(route('setup.migration'))->assertOk()->assertSee('data-migration-center', false)
            ->assertSee(__('pms.migration.steps.pos_switch'))->assertSee('data-check="scheduler"', false);

        $this->post(route('setup.migration.modules'), ['transfer_enabled' => 1, 'transfer_every' => 7, 'live_enabled' => 1, 'live_every' => 5, 'live_days' => 2,
            'silence' => ['pbx' => 1, 'tv' => 0, 'lock' => 1, 'email' => 1], 'audit_enabled' => 1,
            'recon_enabled' => 1, 'recon_recipients' => 'gm@rocks.test, fo@rocks.test', 'recon_time' => '07:15'])->assertSessionHas('status');
        $s = MigrationSettings::for($this->property);
        $this->assertSame([5, 2, false, true], [$s->get('live_sync', 'every_minutes'), $s->get('live_sync', 'days_ahead'), $s->silenced('tv'), $s->silenced('pbx')]);
        $this->assertSame(['auto' => true, 'every_minutes' => 7], array_intersect_key(app(FidelioSyncService::class)->settings($this->property), ['auto' => 1, 'every_minutes' => 1]));
        $task = DB::table('pms_scheduled_tasks')->where('report', MigrationCenter::RECON_TASK)->first();
        $this->assertSame(['07:15', 1], [$task->run_time, (int) $task->is_active]);
        $this->assertNotNull($task->next_run_at);
        $audit = DB::table('pms_audit_logs')->where('note', MigrationSettings::KEY)->orderByDesc('id')->first();
        $this->assertStringContainsString('silence_tv.enabled', (string) $audit->new_values);

        $this->post(route('setup.migration.modules'), ['transfer_every' => 7, 'live_every' => 5, 'live_days' => 2, 'recon_enabled' => 1, 'recon_recipients' => 'yanlis', 'recon_time' => '07:15'])
            ->assertSessionHas('error');

        // Kip: veri aktarımı → tamamlandı
        $this->post(route('setup.migration.mode'), ['mode' => 'done', 'pms_source' => 'fidelio_suite8'])->assertSessionHas('status');
        $this->assertSame('done', MigrationSettings::for($this->property)->mode());
        $this->assertSame(0, (int) DB::table('pms_scheduled_tasks')->where('report', MigrationCenter::RECON_TASK)->value('is_active'));   // eşitleme bitti

        // Kontrol listesi: işaretle, kim / ne zaman; elle adım ekle / sil
        $step = DB::table('pms_migration_checklist')->where('step_key', 'last_audit')->first();
        $this->post(route('setup.migration.toggle', $step->id))->assertRedirect();
        $this->assertSame($this->user->id, (int) DB::table('pms_migration_checklist')->where('id', $step->id)->value('done_by'));
        $this->post(route('setup.migration.step'), ['title' => 'Kasa sayımı'])->assertSessionHas('status');
        $extra = DB::table('pms_migration_checklist')->where('title', 'Kasa sayımı')->value('id');
        $this->delete(route('setup.migration.step.delete', $extra))->assertSessionHas('status');
        $this->assertSame(count(MigrationCenter::CHECKLIST), DB::table('pms_migration_checklist')->count());

        // Ön koşullar: ODBC sürücüsü / bağlantı denemesi ekranda ✓ / ✗
        $this->post(route('setup.migration.check'))->assertSessionHas('migration_checks');
        $this->get(route('setup.migration.changes'))->assertOk()->assertSee('data-migration-changes', false);
    }

    public function test_settings_are_per_property_and_need_permission(): void
    {
        $other = DB::table('pms_properties')->insertGetId(['code' => 'OTR', 'name' => 'Diğer Otel', 'country_code' => 'CY', 'base_currency' => 'TRY', 'current_business_date' => '2026-12-01']);
        $this->assertSame('off', MigrationSettings::for($other)->mode());   // Fidelio aktarımı kurulmamış tesis
        MigrationSettings::for($other)->update(['modules' => ['silence_pbx' => ['enabled' => false]]], null);
        $this->assertSame('parallel', MigrationSettings::for($this->property)->mode());
        $this->assertTrue(MigrationSettings::for($this->property)->silenced('pbx'));
        DB::table('pms_migration_checklist')->insert(['property_id' => $other, 'sort' => 1, 'title' => 'X', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(count(MigrationCenter::CHECKLIST), app(MigrationCenter::class)->checklist($this->property)->count());

        $clerk = User::create(['username' => 'FO1', 'name' => 'Resepsiyon', 'email' => 'fo1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($clerk)->get(route('setup.migration'))->assertForbidden();
        $this->actingAs($clerk)->get(route('migration.reconciliation'))->assertForbidden();
    }

    public function test_command_runs_only_in_shadow_mode(): void
    {
        $this->source->live = [];
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNotNull(MigrationSettings::state($this->property, 'live_sync')['last_ok_at'] ?? null);
        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);
        $this->assertNull(app(LiveSyncService::class)->runDue($this->property));
    }
}
