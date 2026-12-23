<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Migration\DoubleOccupancy;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\ManualNoShow;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Paralel dönem düzeltmeleri: HATA-30 (ileri olay, dolu oda), HATA-32 (--now), HATA-33 (geçmiş gün), SORU-8 (alan düzeyi koruma). */
class ParallelPeriodFixesTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

    private User $user;

    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([
            ['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-01-15 10:00:00',
                'NATION' => 'TR', 'COUNTRY' => 'TR', 'EMAIL' => 'kaya@example.test', 'ACTIVE_STATUS' => '1', 'MERGEDTO_PROFILE_ID' => null],
        ]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->type = $this->roomType('DBL', 8);
        $rate = $this->rateCode();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->reservation($this->type, $rate, $this->bd, 1);
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    private function rows(string $id, string $arr, string $dep, int $calc, ?string $room = null, array $extra = []): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arr; $n < $dep; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arr,
                'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => $room ?? '', 'ROOMTYPE' => 'DBL', 'RATEROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                'RATECODE' => 'BAR', 'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY',
                'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => $calc,
                'GUESTNAME' => 'KAYA AYSE'], $extra);
        }

        return $out;
    }

    private function sync(): array
    {
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));

        return $stats;
    }

    private function res(string $legacy): ?Reservation
    {
        return Reservation::query()->where('legacy_id', $legacy)->where('property_id', $this->property)->first();
    }

    private function room(string $number): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $number)->value('id');
    }

    private function results(string $legacy, string $field): array
    {
        return DB::table('pms_migration_changes')->where('legacy_id', $legacy)->where('field', $field)->orderBy('id')->pluck('result')->all();
    }

    public function test_later_fidelio_event_after_manual_is_applied_and_logged(): void
    {
        $this->source->live = $this->rows('8601', $this->d(0), $this->d(3), 0, 'DBL3');
        $this->sync();
        app(ReservationService::class)->checkIn($this->res('8601'), $this->user->id);   // deneme girişi
        $this->source->live = $this->rows('8601', $this->d(0), $this->d(3), 12, 'DBL3', ['RESERVATIONSTATUS' => 3]);   // Fidelio iptal etti
        $stats = $this->sync();
        $this->assertSame('cancelled', $this->res('8601')->status, json_encode(DB::table('pms_migration_changes')->get(['field', 'result', 'note'])));
        $this->assertSame(['applied_after_manual'], $this->results('8601', 'status'));
        $this->assertSame(1, $stats['applied_after_manual']);
        $this->assertNotSame('occupied', DB::table('pms_rooms')->where('id', $this->room('DBL3'))->value('fo_status'));
    }

    public function test_sync_never_puts_a_second_in_house_guest_into_an_occupied_room(): void
    {
        $this->source->live = $this->rows('8701', $this->d(0), $this->d(2), 0, 'DBL8');
        $this->sync();
        $trial = app(ReservationService::class)->checkIn($this->res('8701'), $this->user->id);   // RS PMS: deneme girişi, Fidelio hâlâ rezerve
        // Fidelio: aynı odaya walk-in
        $this->source->live = array_merge($this->rows('8701', $this->d(0), $this->d(2), 0, 'DBL8'), $this->rows('8702', $this->d(0), $this->d(1), 3, 'DBL8'));
        $this->sync();
        $this->assertNull($this->res('8702'));
        $this->assertSame(['in_house', $trial->id], ['in_house', (int) DB::table('pms_rooms')->where('id', $this->room('DBL8'))->value('current_reservation_id')]);
        $note = DB::table('pms_migration_changes')->where('legacy_id', '8702')->where('result', 'waiting')->value('note');   // oda dolu: hata değil, bekleme
        // HATA-36: not CLI dilinde metin değil, anahtar + parametre; ekranın dilinde çevrilir
        $this->assertSame(MigrationNote::make('pms.migration.room_occupied', ['res' => $trial->confirmation_number]), $note);
        $this->assertSame(__('pms.migration.room_occupied', ['res' => $trial->confirmation_number]), MigrationNote::render($note));
        app()->setLocale('tr');
        $this->assertSame('Oda dolu: '.$trial->confirmation_number, MigrationNote::render($note));
        app()->setLocale('en');
        $this->assertSame('5: Room occupied: X', MigrationNote::render('5: '.MigrationNote::make('pms.migration.room_occupied', ['res' => 'X'])), 'gömülü not');
        $this->assertSame('eski serbest metin', MigrationNote::render('eski serbest metin'));

        // Mutabakat (bugün): Eşitleme sorunları bölümünde bir kez; aynı hata her turda yeni satır açmaz, sayaç artar
        $this->sync();
        $failed = DB::table('pms_migration_changes')->where('legacy_id', '8702')->where('result', 'waiting')->get();   // oda dolu: bekleme, hata değil
        $this->assertSame([2], $failed->pluck('repeat_count')->map(fn ($v) => (int) $v)->all());
        $this->assertNotNull($failed[0]->last_seen_at);
        $recon = app(ReconciliationService::class)->run($this->property, now()->toDateString());
        $sync = array_values(array_filter($recon['lines'], fn ($l) => $l['section'] === 'sync'));
        $this->assertCount(1, $sync, json_encode($sync));
        $this->assertStringContainsString(MigrationNote::render($note), $sync[0]['detail']);
    }

    /** SORU-14: türetilen kolonların değişmesi yeniden aktarım yapmaz; gece fiyatı değişikliği "applied" sayılır ve günlüğe yazılır */
    public function test_hash_ignores_derived_columns_and_night_changes_are_logged(): void
    {
        $this->source->live = $this->rows('8901', $this->d(2), $this->d(4), 0, null, ['EXCHANGERATE' => '1', 'CURRENT_DETAIL_ID' => '1', 'TOTAL_AMOUNT' => '9000']);
        $this->sync();
        $hash = $this->res('8901')->legacy_hash;
        $this->source->live = $this->rows('8901', $this->d(2), $this->d(4), 0, null, ['EXCHANGERATE' => '35.2', 'CURRENT_DETAIL_ID' => '7', 'TOTAL_AMOUNT' => '9100',
            'CALCULATEDSTATUSTEXT' => 'RESERVED']);
        $this->assertSame(LiveSyncService::hash(['raw' => $this->rows('8901', $this->d(2), $this->d(4), 0)]), LiveSyncService::hash(['raw' => $this->source->live]));
        $stats = $this->sync();
        $this->assertSame($hash, $this->res('8901')->legacy_hash);
        $this->assertSame(0, $stats['applied']);

        $rows = $this->rows('8901', $this->d(2), $this->d(4), 0);
        $rows[0]['RATECODEAMOUNT'] = '5000';
        $this->source->live = $rows;
        $stats = $this->sync();
        $this->assertSame(1, $stats['applied']);
        $log = DB::table('pms_migration_changes')->where('legacy_id', '8901')->where('field', 'nights')->first();
        $this->assertSame(['2 × 9.000,00', '2 × 9.500,00', 'applied'], [$log->old_value, $log->new_value, $log->result]);
    }

    /** HATA-57: kaynakta çıkış yapılınca eşitleme onaylı kart provizyonlarını da bırakır */
    public function test_sync_check_out_releases_card_authorizations(): void
    {
        $this->source->live = $this->rows('8801', $this->d(0), $this->d(1), 3, 'DBL5');
        $this->sync();
        $this->assertSame('in_house', $this->res('8801')->status);
        $auth = DB::table('pms_billing_authorizations')->insertGetId(['reservation_id' => $this->res('8801')->id, 'type' => 'card_preauth', 'amount' => 900,
            'currency_code' => 'TRY', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->source->live = $this->rows('8801', $this->d(0), $this->d(1), 6, 'DBL5');
        $this->sync();
        $this->assertSame('checked_out', $this->res('8801')->status, json_encode(DB::table('pms_migration_changes')->get(['field', 'result', 'note'])));
        $this->assertSame('released', DB::table('pms_billing_authorizations')->where('id', $auth)->value('status'));
    }

    /** HATA-50: kaynağı değişmeyen gelecek rezervasyon yeniden aktarılmaz; değişen gece fark ile yazılır; elle değişiklik özeti siler. */
    public function test_unchanged_future_reservation_is_skipped_and_nights_are_diffed(): void
    {
        $this->source->live = $this->rows('8851', $this->d(2), $this->d(5), 0);
        $this->sync();
        $r = $this->res('8851');
        $this->assertNotNull($r->legacy_hash);
        $nights = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->get(['id', 'stay_date', 'amount', 'updated_at'])
            ->map(fn ($n) => [(int) $n->id, substr((string) $n->stay_date, 0, 10), (float) $n->amount])->all();
        $first = $nights();
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['updated_at' => '2000-01-01 00:00:00']);

        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });
        $this->sync();   // kaynak aynı: dokunulmaz
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('updated_at', '<>', '2000-01-01 00:00:00')->count());
        $this->assertLessThan(40, $queries, 'Değişmeyen tur az sorgu yapmalı');

        // Fidelio bir gecenin fiyatını değiştirdi ve bir gece ekledi: yalnız o gece güncellenir, yenisi eklenir, kimlikler korunur
        $rows = $this->rows('8851', $this->d(2), $this->d(6), 0);
        $rows[1]['RATECODEAMOUNT'] = '5000';
        $this->source->live = $rows;
        $this->sync();
        $after = $nights();
        $this->assertSame(array_column($first, 0), array_slice(array_column($after, 0), 0, 3));
        $this->assertSame([4500.0, 5000.0, 4500.0, 4500.0], array_column($after, 2));
        $this->assertSame(2, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('updated_at', '<>', '2000-01-01 00:00:00')->count());

        // RS PMS'te elle değişiklik: özet silinir, sonraki tur yeniden değerlendirir (elle alan korunur)
        $this->actingAs($this->user);
        $r->refresh()->update(['adults' => 3]);
        $this->assertNull($r->fresh()->legacy_hash);
        $this->sync();
        $this->assertSame(3, (int) $r->fresh()->adults);
        $this->assertNotNull($r->fresh()->legacy_hash);
    }

    /** HATA-150: eşitlemenin sildiği gece ve değişen DETAIL_ID, promosyonlarıyla değişiklik kaydında kalır; süren gece yerinde. */
    public function test_sync_traces_removed_nights_and_changed_detail_ids(): void
    {
        $this->source->live = $this->rows('8852', $this->d(2), $this->d(5), 0);
        $this->sync();
        $r = $this->res('8852');
        $nights = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->get(['id', 'legacy_id'])->map(fn ($n) => [(int) $n->id, (string) $n->legacy_id])->all();
        $first = $nights();
        $promo = DB::table('pms_promotions')->insertGetId(['property_id' => $r->property_id, 'code' => 'FID', 'name' => 'FID', 'rule_type' => 'percent', 'value' => 0, 'is_active' => false]);
        foreach ($first as [$id]) {
            DB::table('pms_reservation_night_promotions')->insert(['reservation_night_id' => $id, 'promotion_id' => $promo, 'rule_code' => 'R1', 'amount' => 245, 'legacy_system' => 'fidelio']);
        }
        $rows = $this->rows('8852', $this->d(2), $this->d(4), 0);   // son gece kalktı, ilk gece Fidelio'da yeniden açılmış
        $rows[0]['DETAIL_ID'] = '990001';
        $this->source->live = $rows;
        $this->sync();
        $this->assertSame([[$first[0][0], '990001'], $first[1]], $nights());
        $this->assertSame(2, DB::table('pms_reservation_night_promotions')->count());
        $logs = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('old_values', 'like', '%pms_reservation_nights%')->orderBy('id')
            ->get(['action', 'old_values'])->mapWithKeys(fn ($l) => [$l->action => json_decode($l->old_values, true)])->all();
        $this->assertSame([$first[0][1]], array_column($logs['updated']['pms_reservation_nights'], 'legacy_id'));
        $this->assertSame([$first[2][1]], array_column($logs['row_deleted']['pms_reservation_nights'], 'legacy_id'));
        $this->assertEquals([245], array_column($logs['row_deleted']['pms_reservation_night_promotions'], 'amount'));
        $this->assertNotContains(true, app(LiveSyncService::class)->manual($r->fresh()), 'iz elle değişiklik sayılmaz');
    }

    /** QA ay: toplu aktarımın sildiği gecenin izi "Fidelio aktarımı" kaynaklıdır (elle değil), ekranda öyle görünür; eşitlemeninki "Fidelio eşitlemesi". */
    public function test_nights_removed_by_the_transfer_are_traced_with_the_transfer_as_source(): void
    {
        $import = fn (array $rows) => app(FidelioImporter::class)->importFrom('reservations', $this->property, $rows, 'test', ['from' => $this->d(-30)]);
        $this->source->live = $this->rows('8853', $this->d(2), $this->d(5), 0);   // profil ve rezervasyon RS PMS'e gelir
        $this->sync();
        $r = $this->res('8853');
        $import($this->rows('8853', $this->d(2), $this->d(5), 0));
        $import($this->rows('8853', $this->d(2), $this->d(4), 0));   // son gece Fidelio'da kalktı
        $this->assertSame(2, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->count());
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'row_deleted')->first();
        $this->assertSame([FidelioImporter::AUDIT_SOURCE, null], [$log->source, $log->user_id]);
        $this->assertNotContains(true, app(LiveSyncService::class)->manual($r->fresh()), 'aktarımın izi elle değişiklik sayılmaz');
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($this->user)->get(route('reservations.edit', $r))->assertOk()->assertSee('<td class="w-24">'.__('pms.audit_log.sources.fidelio_import').'</td>', false);
        $this->actingAs($this->user)->get(route('setup.audit', ['record' => $r->id]))->assertOk()->assertSee('<td>'.__('pms.audit_log.sources.fidelio_import').'</td>', false);

        $this->source->live = $this->rows('8853', $this->d(2), $this->d(3), 0);   // canlı eşitleme kendi kaynağını yazar
        $this->sync();
        $this->assertSame(['fidelio_import', 'fidelio_sync'], DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)
            ->where('action', 'row_deleted')->orderBy('id')->pluck('source')->all());
        $this->assertSame('manual', \App\Support\Audit\Audit::source(), 'aktarımın dışında personel işlemi');
    }

    public function test_manual_pax_is_kept_while_dates_follow_fidelio(): void
    {
        $this->source->live = $this->rows('8801', $this->d(2), $this->d(4), 0);
        $this->sync();
        $r = $this->res('8801');
        $this->actingAs($this->user);
        $r->update(['adults' => 3]);   // personel kartta kişi sayısını değiştirdi
        $this->assertSame(['status' => false, 'room' => false, 'dates' => false, 'pax' => true, 'rate' => false, 'comments' => false, 'share' => false], app(LiveSyncService::class)->manual($r->fresh()));

        $this->source->live = $this->rows('8801', $this->d(2), $this->d(5), 0, null, ['NOOFADULTS' => 1]);   // Fidelio: +1 gece, 1 kişi
        $this->sync();
        $r->refresh();
        $this->assertSame([$this->d(5), 3], [$r->departure_date->toDateString(), (int) $r->adults]);
        $this->assertSame([3], DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->distinct()->pluck('adults')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->count());
    }

    public function test_changes_made_by_the_sync_are_not_counted_as_manual(): void
    {
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(2), 3, 'DBL2');
        $this->sync();
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(3), 3, 'DBL2');
        $this->sync();   // uzatma eşitlemeyle (changeDates)
        $this->assertSame($this->d(3), $this->res('8901')->departure_date->toDateString());
        $this->assertFalse(app(LiveSyncService::class)->manual($this->res('8901'))['dates']);
        $this->assertSame('fidelio_sync', DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $this->res('8901')->id)
            ->where('action', 'updated')->orderByDesc('id')->value('source'));
    }

    public function test_now_option_respects_mode_and_switch(): void
    {
        $this->source->live = $this->rows('9001', $this->d(1), $this->d(3), 0);
        MigrationSettings::for($this->property)->update(['mode' => 'off'], null);
        $this->artisan('pms:migration-live --now')->expectsOutputToContain('kip/modül kapalı')->assertSuccessful();
        $this->assertNull($this->res('9001'));
        MigrationSettings::for($this->property)->update(['mode' => 'parallel', 'modules' => ['live_sync' => ['enabled' => false]]], null);
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNull($this->res('9001'));
        MigrationSettings::for($this->property)->update(['modules' => ['live_sync' => ['enabled' => true]]], null);
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNotNull($this->res('9001'));
    }

    public function test_reconciliation_of_an_older_day_is_not_compared(): void
    {
        $this->source->live = $this->rows('9101', $this->d(0), $this->d(2), 3, 'DBL4');
        $old = now()->subDays(2)->toDateString();
        $r = app(ReconciliationService::class)->run($this->property, $old);
        $this->assertSame(__('pms.recon.past_day'), $r['notice']);
        $this->assertNull($r['error']);
        $this->assertSame([], array_values(array_filter($r['lines'], fn ($l) => in_array($l['section'], ['in_house', 'movements', 'balances', 'manual'], true))));
        $this->assertNull(app(ReconciliationService::class)->run($this->property, now()->subDay()->toDateString())['notice']);
    }

    /** Mutabakat "eşitleme" bölümü tesisin yerel gününe göre süzülür (HATA-142: kayıtlar uygulama saatinde; tesis başka dilimdeyse çevrilir). */
    public function test_sync_section_uses_the_property_local_day(): void
    {
        DB::table('pms_properties')->where('id', $this->property)->update(['timezone' => 'Asia/Tokyo']);   // uygulamadan farklı dilim
        $day = now()->toDateString();
        $local = CarbonImmutable::parse($day.' 00:30:00', 'Asia/Tokyo')->setTimezone(config('app.timezone'));   // tesiste bu gün, uygulama saatinde önceki gün
        DB::table('pms_migration_changes')->insert(['property_id' => $this->property, 'legacy_id' => '9901', 'field' => 'import', 'result' => 'failed',
            'note' => MigrationNote::make('pms.migration.profile_missing', ['id' => '77']), 'created_at' => $local->format('Y-m-d H:i:s')]);
        DB::table('pms_migration_changes')->insert(['property_id' => $this->property, 'legacy_id' => '9902', 'field' => 'import', 'result' => 'failed',
            'note' => 'dün', 'created_at' => $local->subHour()->format('Y-m-d H:i:s')]);   // yerelde önceki gün 23:30
        $recon = app(ReconciliationService::class)->run($this->property, $day);
        $sync = array_values(array_filter($recon['lines'], fn ($l) => $l['section'] === 'sync'));
        $this->assertCount(1, $sync, json_encode($sync));
        $this->assertStringContainsString('Profile not transferred (PROFILE_ID 77)', $sync[0]['detail']);
    }

    /** HATA-46: Fidelio oda takası aynı turda işlenir (çok geceli iki misafir); biri elle korunursa diğeri "oda dolu" hatası alır. */
    public function test_sync_swap_in_one_run_and_half_swap_fails_as_occupied(): void
    {
        $this->source->live = array_merge($this->rows('9101', $this->d(0), $this->d(3), 3, 'DBL3'), $this->rows('9102', $this->d(0), $this->d(3), 3, 'DBL4'));
        $this->sync();
        $this->assertSame(['in_house', 'in_house'], [$this->res('9101')->status, $this->res('9102')->status]);

        $this->source->live = array_merge($this->rows('9101', $this->d(0), $this->d(3), 3, 'DBL4'), $this->rows('9102', $this->d(0), $this->d(3), 3, 'DBL3'));
        $this->sync();
        $this->assertSame([$this->room('DBL4'), $this->room('DBL3')], [(int) $this->res('9101')->room_id, (int) $this->res('9102')->room_id]);
        $this->assertSame([], DB::table('pms_migration_changes')->whereIn('legacy_id', ['9101', '9102'])->where('result', 'failed')->pluck('note')->all());
        foreach (['DBL4' => '9101', 'DBL3' => '9102'] as $no => $legacy) {
            $this->assertSame(['occupied', $this->res($legacy)->id], array_values((array) DB::table('pms_rooms')->where('id', $this->room($no))->first(['fo_status', 'current_reservation_id'])));
        }

        // Personel 9101'i RS PMS'te elle DBL4'te tuttu (kept_manual); Fidelio geri takas: 9102 DBL4'e giremez
        DB::table('pms_reservations')->where('id', $this->res('9101')->id)->update(['room_assigned_by' => $this->user->id]);
        $this->source->live = array_merge($this->rows('9101', $this->d(0), $this->d(3), 3, 'DBL3'), $this->rows('9102', $this->d(0), $this->d(3), 3, 'DBL4'));
        $this->sync();
        $this->assertSame([$this->room('DBL4'), $this->room('DBL3')], [(int) $this->res('9101')->room_id, (int) $this->res('9102')->room_id]);
        $this->assertSame(['kept_manual'], array_slice($this->results('9101', 'room'), -1));
        $failed = DB::table('pms_migration_changes')->where('legacy_id', '9102')->where('field', 'room')->where('result', 'waiting')->value('note');
        $this->assertSame('Room occupied: '.$this->res('9101')->confirmation_number, MigrationNote::render($failed));
    }

    /** FD-3 eşitlemede de geçerli: kapanış yarıdayken giriş uygulanmaz ama raporlanır; kapanış tamamlanınca sonraki turda uygulanır. */
    public function test_check_in_during_an_unfinished_audit_is_reported_and_applied_later(): void
    {
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(3), 0, 'DBL3');
        $this->sync();
        $run = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => $this->bd, 'status' => 'failed', 'trigger' => 'manual',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_night_audit_steps')->insert(['run_id' => $run, 'code' => 'no_shows', 'sequence' => 1, 'status' => 'done', 'started_at' => now()]);
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(3), 3, 'DBL3', ['RESERVATIONSTATUS' => 2]);
        $this->assertSame(1, $this->sync()['failed']);
        $this->assertSame('confirmed', $this->res('8901')->status);
        $this->assertSame(['failed'], $this->results('8901', 'status'));

        DB::table('pms_night_audit_runs')->where('id', $run)->update(['status' => 'completed']);
        $this->sync();
        $this->assertSame('in_house', $this->res('8901')->status, json_encode(DB::table('pms_migration_changes')->get(['field', 'result', 'note'])));
        $this->assertSame(['failed', 'applied'], $this->results('8901', 'status'));
    }

    /** @return array{0: list<int>, 1: list<list<int|float>>} başlık ve geceler: CA1, CA2, CA3, Other CA, toplam (gecede ayrıca tutar) */
    private function childCounts(string $legacy): array
    {
        $cols = ['child_band_1', 'child_band_2', 'child_band_3', 'child_other', 'children'];
        $r = $this->res($legacy);
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')->get([...$cols, 'amount']);

        return [array_map(fn ($c) => (int) $r->{$c}, $cols), $nights->map(fn ($n) => array_map(fn ($v) => (float) $v, array_values((array) $n)))->all()];
    }

    /**
     * Kaynakta kategorisi yazılmamış çocuk Other CA'ya gelir, toplam = kategorilerin toplamı (başlık ve gece). Tutar hep kaynağınkidir: yeniden
     * aktarım, uzatma ve karttan fiyat dışı kayıt yeniden fiyatlamaz.
     */
    public function test_children_without_a_category_arrive_as_other_and_amounts_stay(): void
    {
        DB::table('pms_rate_amounts')->update(['child_band_1' => 700, 'child_band_2' => 300]);
        $kids = [
            '8911' => [['CHILDREN' => 2], [0, 0, 0, 2, 2]],
            '8912' => [['CHILDREN' => 3, 'CA2' => 1, 'OTHERCA' => 1], [0, 1, 0, 2, 3]],
            '8913' => [['CHILDREN' => 1, 'CA1' => 1, 'CA2' => 1], [1, 1, 0, 0, 2]],
            '8914' => [['CHILDREN' => 2, 'CA1' => 1, 'OTHERCA' => 1], [1, 0, 0, 1, 2]],
        ];
        $live = function (int $nights, int $calc = 0, array $extra = []) use ($kids) {
            $this->source->live = [];
            $room = 1;
            foreach ($kids as $id => [$x]) {
                $this->source->live = array_merge($this->source->live, $this->rows((string) $id, $this->d(0), $this->d($nights), $calc, 'DBL'.($room++), $x + $extra));
            }
            $this->sync();
        };
        $check = function (int $nights, string $step) use ($kids) {
            foreach ($kids as $id => [, $want]) {
                $this->assertSame([$want, array_fill(0, $nights, array_map('floatval', [...$want, 4500]))], $this->childCounts((string) $id), "$id $step");
                $this->assertEquals($nights * 4500, $this->res((string) $id)->total_room_amount, "$id $step");
            }
        };
        $live(2);
        $check(2, 'ilk aktarım');
        $live(2, 0, ['REMARKS' => 'Geç gelecek']);   // yeniden aktarım
        $this->assertSame('Geç gelecek', $this->res('8911')->guest_comments);
        $check(2, 'yeniden aktarım');
        foreach (array_keys($kids) as $id) {
            app(ReservationService::class)->update($this->res((string) $id), ['vip_level_id' => null, 'adults' => 2], $this->user->id);
        }
        $check(2, 'karttan kayıt');
        $live(3);   // geliş öncesi uzatma
        $check(3, 'tarih değişikliği');
        $live(3, 3, ['RESERVATIONSTATUS' => 2]);
        $this->assertSame('in_house', $this->res('8911')->status);
        $live(4, 3, ['RESERVATIONSTATUS' => 2]);   // içeride uzatma
        $check(4, 'içeride uzatma');
    }

    /** Kesin blok kapasiteyi doldurmuş ya da aşmış olsa da aktarım rezervasyonu yazar; onay istenmez, bloğun kaydı aşım artmadıkça sorulmaz. */
    public function test_definite_block_over_capacity_does_not_stop_the_transfer(): void
    {
        $id = fn (string $t) => (int) DB::table($t)->where('property_id', $this->property)->value('id');
        $blocks = app(BlockService::class);
        $data = ['code' => 'KONGRE', 'name' => 'Kongre', 'type' => 'group', 'status' => 'definite', 'start_date' => $this->d(0), 'end_date' => $this->d(3),
            'rate_code_id' => $id('pms_rate_codes'), 'market_segment_id' => $id('pms_market_segments'), 'source_code_id' => $id('pms_source_codes'), 'profile_id' => $id('pms_profiles')];
        $block = SyncContext::run('live_sync', fn () => $blocks->save($this->property, $data, [$this->type => 20], null, null));   // 8 oda var
        $this->assertSame('definite', $block->status);

        $this->source->live = $this->rows('8921', $this->d(0), $this->d(2), 0, 'DBL3');
        $this->sync();
        $this->source->live = $this->rows('8921', $this->d(0), $this->d(2), 3, 'DBL3', ['RESERVATIONSTATUS' => 2]);
        $this->sync();
        $this->source->live = $this->rows('8921', $this->d(0), $this->d(4), 3, 'DBL3', ['RESERVATIONSTATUS' => 2]);
        $this->assertSame(0, $this->sync()['failed'] ?? 0);
        $this->assertSame(['in_house', $this->d(4)], [$this->res('8921')->status, $this->res('8921')->departure_date->toDateString()]);

        $this->assertSame('Kongre 2', $blocks->save($this->property, ['name' => 'Kongre 2'] + $data, [$this->type => 20], $block, null)->name);
        $this->assertSame(0, DB::table('pms_audit_logs')->where('action', 'overbooking_approved')->count());
    }

    /** Bloğa bağlanmış Fidelio rezervasyonu: kaynakta uzaması dolu kotada da uygulanır, blok bağı ve fiyat kodu kalır, "alınan" yenilenir. */
    public function test_reservation_attached_to_a_block_follows_fidelio_and_the_pickup_is_recounted(): void
    {
        $this->source->live = array_merge($this->rows('9801', $this->d(2), $this->d(3), 0), $this->rows('9802', $this->d(3), $this->d(4), 0));
        $this->sync();
        $r = $this->res('9801');
        $block = app(BlockService::class)->save($this->property, ['code' => 'FID', 'name' => 'Fid', 'type' => 'group', 'status' => 'tentative', 'profile_id' => $r->profile_id,
            'start_date' => $this->d(2), 'end_date' => $this->d(4), 'rate_code_id' => $r->rate_code_id, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id],
            [$this->type => 1], null, null);
        foreach (['9801', '9802'] as $legacy) {
            $this->assertSame([], app(BlockService::class)->attach($this->res($legacy), $block->id, false, $this->user->id)['warnings']);
        }
        $picked = fn () => DB::table('pms_block_inventory')->where('block_id', $block->id)->orderBy('date')->pluck('picked_up')->map(fn ($n) => (int) $n)->all();
        $this->assertSame([1, 1], $picked());

        $this->source->live = array_merge($this->rows('9801', $this->d(2), $this->d(4), 0), $this->rows('9802', $this->d(3), $this->d(4), 0));
        $this->sync();
        $r = $this->res('9801');
        $this->assertSame([$this->d(4), $block->id, [1, 2]], [$r->departure_date->toDateString(), (int) $r->block_id, $picked()],
            json_encode(DB::table('pms_migration_changes')->where('legacy_id', '9801')->get(['field', 'result', 'note'])));
        $this->source->live = array_merge($this->rows('9801', $this->d(2), $this->d(3), 0), $this->rows('9802', $this->d(3), $this->d(4), 12, null, ['RESERVATIONSTATUS' => 3]));
        $this->sync();
        $this->assertSame([1, 0], $picked());
    }

    /** Elle no-show personel değişikliğidir: kaynak hâlâ "rezerve" ya da "içeride" derken eşitleme ezmez, ücret kararı durur. */
    public function test_manual_no_show_is_not_overwritten(): void
    {
        $this->source->live = $this->rows('8901', $this->bd, $this->d(3), 0);
        $this->sync();
        $r = $this->res('8901');
        $this->assertSame('confirmed', $r->status);
        app(ManualNoShow::class)->mark($r, ['method' => 'amount', 'amount' => 700.0], true, $this->user->id);
        foreach ([0, 3] as $calculated) {   // rezerve, içeride
            $this->source->live = $this->rows('8901', $this->bd, $this->d(4), $calculated, 'DBL3');
            $this->sync();
            $this->assertSame(['no_show', null, 'amount'], [$this->res('8901')->status, $this->res('8901')->room_id, $this->res('8901')->no_show_fee_method]);
        }
        $this->assertSame([700.0], DB::table('pms_postings')->where('reservation_id', $r->id)->pluck('amount')->map(fn ($a) => (float) $a)->all());
    }

    /**
     * Son kontrol A1: korunacak alanlar ve durum kararı yazma işleminin içinde, satır kilidiyle yeniden hesaplanır. Oracle okuması sürerken
     * personelin değiştirdiği kişi sayısı ve yaptığı iptal ezilmez.
     */
    public function test_staff_changes_during_the_source_read_are_not_overwritten(): void
    {
        $this->source->live = array_merge($this->rows('8811', $this->d(2), $this->d(4), 0), $this->rows('8812', $this->d(3), $this->d(5), 0));
        $this->sync();
        $this->actingAs($this->user);
        $this->res('8811')->update(['guest_comments' => 'Sessiz oda']);   // önceden elle not: korunan grup listesi boş değil
        $this->res('8812')->update(['guest_comments' => 'Geç gelecek']);
        // Fidelio: ikisinin de tarihi değişti (yeniden aktarılacak); okuma sürerken personel 8811'de kişi sayısını değiştirir, 8812'yi iptal eder
        $this->source->live = array_merge($this->rows('8811', $this->d(2), $this->d(5), 0), $this->rows('8812', $this->d(3), $this->d(6), 0));
        $this->source->onClosed = fn () => SyncContext::run('manual', function () {   // ekrandan (başka istek): eşitleme bağlamı dışında
            $this->res('8811')->update(['adults' => 3]);
            app(ReservationService::class)->cancel($this->res('8812'), $this->cancelReason(), $this->user->id);
        });
        $this->sync();
        $this->assertNull($this->source->onClosed, 'okuma sırasında değişiklik yapıldı');
        $a = $this->res('8811');
        $this->assertSame([3, $this->d(5)], [(int) $a->adults, $a->departure_date->toDateString()], 'kişi sayısı korunur, tarih Fidelio\'yu izler');
        $b = $this->res('8812');
        $this->assertSame(['cancelled', $this->d(5)], [$b->status, $b->departure_date->toDateString()], 'iptal ezilmez');
    }

    /** Son kontrol A1: giriş / çıkış / iptal / no-show uygulaması da elle değişikliği yazma işleminin içinde, kilitle yeniden denetler. */
    public function test_status_application_rechecks_manual_changes_under_lock(): void
    {
        $this->source->live = $this->rows('8821', $this->d(0), $this->d(3), 0, 'DBL3');
        $this->sync();
        $r = $this->res('8821');
        $live = app(LiveSyncService::class);
        $models = Reservation::query()->whereKey($r->id)->get()->keyBy('id');
        (fn () => $this->preloadManual($models))->call($live);   // bayraklar okundu (elle değişiklik yok)
        $this->actingAs($this->user);
        app(ReservationService::class)->cancel($r->fresh(), $this->cancelReason(), $this->user->id);   // sonra personel iptal etti
        $rec = ['id' => '8821', 'status' => 'in_house', 'room' => 'DBL3', 'arrival' => $this->d(0), 'departure' => $this->d(3), 'rooms' => 1];
        $pid = $this->property;
        $old = $models[$r->id];
        (fn () => $this->apply($pid, $old, $rec, null, true))->call($live);   // eski model, eski bayrak
        $this->assertSame('cancelled', $r->fresh()->status, 'Fidelio girişi elle iptali ezmez');
        $this->assertContains('kept_manual', $this->results('8821', 'status'));
    }

    private function cancelReason(): int
    {
        return (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
    }

    /** "Oda bekliyor" sayacı: ilk turda da sayılır, eşitleme aralığına uyar, rezervasyon başına bir; uzun süren bekleme özette kalır. */
    public function test_waiting_counter_counts_from_the_first_run_once_per_reservation_and_ignores_its_age(): void
    {
        $this->travelTo(now()->startOfMinute());
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        MigrationSettings::for($this->property)->update(['live_sync' => ['enabled' => true, 'every_minutes' => 60, 'days_ahead' => 3]], null);
        $room = $this->room('DBL1');
        $number = (string) DB::table('pms_rooms')->where('id', $room)->value('number');
        $first = $this->rows('8801', $this->d(-1), $this->d(2), 2, $number);
        $second = $this->rows('8802', $this->bd, $this->d(2), 2, $number);
        $this->source->live = $this->source->reservations = $first;
        $this->sync();
        $this->travel(60)->minutes();
        $this->source->live = $this->source->reservations = array_merge($first, $second);
        $this->sync();
        $center = app(MigrationCenter::class);
        $row = fn () => DB::table('pms_migration_changes')->where('legacy_id', '8802')->where('result', 'waiting');
        $this->assertSame([1, 1], [$row()->count(), (int) $row()->value('repeat_count')]);
        $this->assertNotNull($row()->value('last_seen_at'), 'ilk tur');
        $this->assertSame(1, $center->waiting($this->property), 'ilk turda da sayılır');

        $this->travel(59)->minutes();
        $this->assertSame(1, $center->waiting($this->property), 'aralık 60 dk: turlar arasında 0 olmaz');
        MigrationSettings::remember($this->property, 'live_sync', ['last_run_at' => now()->toDateTimeString()]);
        $this->assertSame(1, $center->waiting($this->property), 'tur sürerken önceki turun sayısı');

        // Aynı rezervasyonun ikinci satırı (başka alan) ayrı kayıt değildir
        DB::table('pms_migration_changes')->insert(['property_id' => $this->property, 'legacy_id' => '8802', 'field' => 'room', 'result' => 'waiting',
            'created_at' => now(), 'last_seen_at' => now()]);
        $this->assertSame([2, 1], [$row()->count(), $center->waiting($this->property)]);
        $row()->where('field', 'room')->delete();

        // Bir günden uzun süren bekleme: satır eski, bekleme sürüyor; özet ve sayaç aynı
        $this->travel(2)->days();
        $this->sync();
        $this->assertTrue(CarbonImmutable::parse($row()->value('created_at'))->lt(now()->subDay()));
        $this->assertSame(1, $center->waiting($this->property));
        $this->assertSame(1, (int) $this->actingAs($this->user)->get(route('setup.migration.changes'))->assertOk()->viewData('counts')['waiting']);

        // Oda boşaldı: sonraki turda sayımdan çıkar, satır geçmişte kalır
        $this->travel(60)->minutes();
        $this->source->live = $this->source->reservations = array_merge($this->rows('8801', $this->d(-1), $this->bd, 6, $number), $second);
        $this->sync();
        $this->assertSame('in_house', $this->res('8802')?->status);
        $this->assertSame([1, 0], [$row()->count(), $center->waiting($this->property)]);
        $this->assertSame(0, (int) $this->get(route('setup.migration.changes'))->viewData('counts')['waiting']);
    }

    /** Büyük CSV: id listesi parçalara bölünür; üyeleri ayrı parçada kalan çift bir kez ve doğru gece sayısıyla gelir. */
    public function test_double_occupancy_splits_a_large_id_list(): void
    {
        $rate = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->value('id');
        $room = $this->room('DBL2');
        $a = $this->reservation($this->type, $rate, $this->bd, 2);
        $b = $this->reservation($this->type, $rate, $this->bd, 2);
        foreach ([$a, $b] as $r) {
            DB::table('pms_reservation_nights')->where('reservation_id', $r)->update(['room_id' => $room]);
        }
        $expected = DoubleOccupancy::find($this->property, $this->bd, [$a, $b]);
        $conf = fn (int $id) => (string) DB::table('pms_reservations')->where('id', $id)->value('confirmation_number');
        $this->assertSame([[2, $conf($a), $conf($b)]], array_map(fn ($d) => [$d['nights'], $d['a'], $d['b']], $expected));

        $ids = array_merge([$a], range(1_000_000, 1_034_999), [$b]);
        $bindings = [];
        DB::listen(function ($q) use (&$bindings) {
            $bindings[] = count($q->bindings);
        });
        $this->assertSame($expected, DoubleOccupancy::find($this->property, $this->bd, $ids));
        $this->assertCount(36, $bindings);
        $this->assertLessThan(2100, max($bindings));
        $this->assertSame($expected, DoubleOccupancy::find($this->property, $this->bd), 'null: hepsi');
        $this->assertSame([], DoubleOccupancy::find($this->property, $this->bd, []));
    }

    /**
     * Geçiş provası bulgusu (docs/28 adım 7.2): rezervasyonlar aktarılmadan önce Fidelio'da çıkış yapmış konaklama (bugün çıkış) bilerek
     * aktarılmaz (yalnız ham kayıt, konaklama folyo arşivinde). Mutabakat bunu "RS PMS'te yok" farkı sayıyordu; fark hiçbir işlemle
     * kapanmadığı için 7.2 hiç temiz olmuyordu. Artık bilgi satırıdır; içerideyken RS PMS'te olmayan çıkış yine farktır.
     */
    public function test_reconciliation_does_not_count_a_stay_checked_out_before_the_import_as_a_difference(): void
    {
        $this->source->live = array_merge($this->rows('8960', $this->d(-2), $this->d(0), 6), $this->rows('8961', $this->d(-2), $this->d(0), 3, 'DBL4'));
        $this->travelTo($this->bd.' 12:00');
        $lines = collect(app(ReconciliationService::class)->run($this->property, $this->bd)['lines'])->where('section', 'movements');
        $line = fn ($id) => $lines->first(fn ($l) => str_ends_with($l['ref'], '#'.$id));
        $this->assertSame(['info', __('pms.recon.checked_out_not_imported')], [$line('8960')['kind'] ?? null, $line('8960')['detail'] ?? null]);
        $this->assertSame('diff', $line('8961')['kind'] ?? null, 'içerideki misafirin RS PMS\'te olmaması fark');
    }
}
