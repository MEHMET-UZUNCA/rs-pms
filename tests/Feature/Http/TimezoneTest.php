<?php

namespace Tests\Feature\Http;

use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\DbTimezone;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-142: uygulama otel yerel saatinde (APP_TIMEZONE, varsayılan Europe/Nicosia); eski UTC kayıtları pms:timezone-shift ile bir kez çevrilir. */
class TimezoneTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['is_active' => true]);
    }

    /** 15.07.2026 03:54 UTC = otelde 06:54 (yaz saati +03:00) */
    private function summerMorning(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-15 03:54:00', 'UTC'));
    }

    public function test_app_runs_on_hotel_time(): void
    {
        $this->assertSame('Europe/Nicosia', config('app.timezone'));
        $this->summerMorning();
        $this->assertSame('2026-07-15 06:54', now()->format('Y-m-d H:i'));
    }

    public function test_wake_up_past_or_future_is_judged_in_local_time_and_sent_to_the_exchange_as_local(): void
    {
        $this->summerMorning();
        $this->actingAs($this->user)->post('/wake-up', ['room' => '1102', 'date' => '15.07.2026', 'time' => '05:30'])->assertSessionHasErrors('time');
        $this->assertSame(0, DB::table('pms_wakeup_calls')->count());

        $this->actingAs($this->user)->post('/wake-up', ['room' => '1102', 'date' => '15.07.2026', 'time' => '07:30'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('2026-07-15 07:30:00', substr((string) DB::table('pms_wakeup_calls')->value('call_at'), 0, 19));
        $out = DB::table('pms_pbx_messages')->where('direction', 'out')->orderBy('id')->pluck('payload')->last();
        $this->assertStringStartsWith('WR|RN1102|DA260715|TI073000', $out);
    }

    public function test_pbx_date_and_time_stamps_are_local(): void
    {
        $this->summerMorning();
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
        $reply = app(PbxService::class)->handle($interface, new FiasRecord('LS', ['DA' => '260715', 'TI' => '065400']));
        $this->assertSame('260715', $reply[0]->get('DA'));
        $this->assertSame('065400', $reply[0]->get('TI'));

        // Kış: 15.01.2027 04:54 UTC = 06:54 (+02:00)
        $this->travelTo(CarbonImmutable::parse('2027-01-15 04:54:00', 'UTC'));
        $this->assertSame('065400', app(PbxService::class)->handle($interface, new FiasRecord('LS', []))[0]->get('TI'));
    }

    public function test_change_log_on_the_card_shows_local_time(): void
    {
        $this->summerMorning();
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $this->actingAs($this->user)->put("/reservations/{$r->id}", [
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults, 'children' => $r->children,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none', 'guest_comments' => 'Saat denemesi',
        ])->assertSessionHasNoErrors();
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->latest('id')->first();
        $this->assertSame('2026-07-15 06:54', substr((string) $log->created_at, 0, 16));
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()->assertSee('data-card-changes', false)->assertSee('15.07.2026 06:54');
    }

    /** Eski kodun satırı: UTC metin, veritabanının varsayılan oturumuyla yazılır (MySQL); yeni kodun satırı yerel oturumla. */
    private function oldCode(callable $write): mixed
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $mysql && DB::statement('SET time_zone = @@global.time_zone');
        try {
            return $write();
        } finally {
            $mysql && DbTimezone::apply(DB::connection());
        }
    }

    /** Yeni oturumla okununca beklenen yerel metin (yedek kipte o anki sabit fark: test MariaDB'sinde saat dilimi tabloları yok) */
    private function localOf(string $utc): string
    {
        $state = DbTimezone::state();

        return CarbonImmutable::parse($utc, 'UTC')->setTimezone($state && ! $state['named'] ? $state['zone'] : config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function shift(array $options): PendingCommand
    {
        return $this->artisan('pms:timezone-shift', $options + ['--from' => 'UTC', '--allow-offset-session' => true]);
    }

    private function inMaintenance(callable $run): void
    {
        app()->maintenanceMode()->activate([]);
        try {
            $run();
        } finally {
            app()->maintenanceMode()->deactivate();
        }
    }

    /**
     * Denetim 9: kesimden (--before, otel saati) önce yazılan satır çevrilir; sonra yazılan (yeni kodun) satıra dokunulmaz, yalnız
     * kesimden önceki oluşturma saati çevrilir. Yerel saat sütunu (uyandırma) değerini korur. Bakım modu şart; ikinci kez çalışmaz.
     */
    public function test_timezone_shift_converts_rows_before_the_cutover_only(): void
    {
        $r = Reservation::query()->where('status', 'in_house')->whereNotNull('room_id')->orderBy('id')->firstOrFail();
        $winter = Reservation::query()->where('id', '!=', $r->id)->orderBy('id')->firstOrFail();
        $touched = Reservation::query()->whereNotIn('id', [$r->id, $winter->id])->orderBy('id')->firstOrFail();
        $wakeOld = $this->oldCode(function () use ($r, $winter, $touched) {
            DB::table('pms_reservations')->where('id', $r->id)->update(['created_at' => '2026-07-01 09:00:00', 'updated_at' => '2026-07-01 09:00:00']);
            DB::table('pms_reservations')->where('id', $winter->id)->update(['created_at' => '2026-11-01 09:00:00', 'updated_at' => '2026-11-01 09:00:00']);
            DB::table('pms_reservations')->where('id', $touched->id)->update(['created_at' => '2026-11-02 09:00:00']);

            return DB::table('pms_wakeup_calls')->insertGetId(['property_id' => $this->property, 'reservation_id' => $r->id, 'room_id' => $r->room_id,
                'call_at' => '2026-07-02 06:30:00', 'status' => 'pending', 'source' => 'manual', 'created_at' => '2026-07-01 20:00:00', 'updated_at' => '2026-07-01 20:00:00']);
        });
        // Yeni kod (kesimden sonra, yerel saat): uyandırma 07:00 ve az önce değişen rezervasyon
        $wakeNew = DB::table('pms_wakeup_calls')->insertGetId(['property_id' => $this->property, 'reservation_id' => $r->id, 'room_id' => $r->room_id,
            'call_at' => '2026-12-05 07:00:00', 'status' => 'pending', 'source' => 'manual', 'created_at' => '2026-12-04 21:00:00', 'updated_at' => '2026-12-04 21:00:00']);
        DB::table('pms_reservations')->where('id', $touched->id)->update(['updated_at' => '2026-12-04 21:30:00']);
        $newCreated = substr((string) DB::table('pms_reservations')->where('id', $touched->id)->value('updated_at'), 0, 19);
        $opts = ['--before' => '2026-12-04 20:00'];   // otel saati

        $this->shift($opts + ['--dry-run' => true])->expectsOutputToContain('Deneme:')->expectsOutputToContain("pms_wakeup_calls #{$wakeOld} ")->assertSuccessful();
        $this->assertNull(DB::table('pms_settings')->whereNull('property_id')->where('key', 'timezone_shift.progress')->value('value'));   // deneme yazmaz

        $this->shift($opts)->expectsOutputToContain('bakım modu')->assertFailed();   // bakım modu olmadan çalışmaz
        $this->inMaintenance(fn () => $this->shift($opts)->assertSuccessful());

        $value = fn (string $table, int $id, string $col) => substr((string) DB::table($table)->where('id', $id)->value($col), 0, 19);
        $this->assertSame($this->localOf('2026-07-01 09:00:00'), $value('pms_reservations', $r->id, 'created_at'));        // yaz +3
        $this->assertSame($this->localOf('2026-11-01 09:00:00'), $value('pms_reservations', $winter->id, 'created_at'));   // kış +2
        $this->assertSame($this->localOf('2026-11-02 09:00:00'), $value('pms_reservations', $touched->id, 'created_at')); // oluşturma eski: çevrilir
        $this->assertSame($newCreated, $value('pms_reservations', $touched->id, 'updated_at'));                           // yeni kodun yazdığı: aynı
        $this->assertSame('2026-07-02 06:30:00', $value('pms_wakeup_calls', $wakeOld, 'call_at'));                         // eski yerel saat: aynı
        $this->assertSame($this->localOf('2026-07-01 20:00:00'), $value('pms_wakeup_calls', $wakeOld, 'created_at'));
        $this->assertSame('2026-12-05 07:00:00', $value('pms_wakeup_calls', $wakeNew, 'call_at'));                         // kesimden sonra girilen 07:00 kaymaz
        $this->assertSame('2026-12-04 21:00:00', $value('pms_wakeup_calls', $wakeNew, 'created_at'));
        $mark = json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'timezone_shift')->value('value'), true);
        $this->assertSame(['Europe/Nicosia', '2026-12-04 18:00:00'], [$mark['to'], $mark['cutover_utc']]);

        // İkinci çalıştırma reddedilir (saatler iki kez kaymaz)
        $this->inMaintenance(fn () => $this->shift($opts)->expectsOutputToContain('daha önce çevrildi')->assertFailed());
        $this->assertSame($this->localOf('2026-07-01 09:00:00'), $value('pms_reservations', $r->id, 'created_at'));
    }

    /**
     * Denetim 9: güncellemenin yedek kaydı (göç). Yapılandırma önbelleksizse yeni kod çekildiği an (git reflog) yerel yazmaya başlar; kesim o
     * andır, reflog okunamazsa göç anı. Yeni kod daha önce yazmışsa (yerel farklı kalp atışı) kaydetmez ve komut --before ister.
     */
    public function test_timezone_shift_refuses_mixed_data_without_a_cutover_and_uses_the_recorded_one(): void
    {
        $settings = fn () => DB::table('pms_settings')->whereNull('property_id');
        $cut = fn () => json_decode((string) $settings()->where('key', 'timezone_shift.cutover')->value('value'), true);
        $migration = require database_path('migrations/2026_12_27_120000_record_timezone_cutover.php');
        $settings()->where('key', 'timezone_shift.cutover')->delete();   // test veritabanı göçle kurulduğu için kayıtlı

        // Güncelleme anı: tohum verisi (yeni kodun yerel saatli kaydı) bu andan önce kalsın, yoksa göç onu "yeni kod yazmış" sayar
        $this->travelTo(CarbonImmutable::createFromTimestamp(time() + 86400));   // testin sabit saati değil, gerçek saat + 1 gün
        $pulled = now()->subMinutes(7)->startOfSecond();
        Process::fake(['*git*reflog*' => Process::result('HEAD@{'.$pulled->getTimestamp().'}')]);
        $migration->up();   // önbelleksiz: kod çekildiği an
        $this->assertSame([$pulled->utc()->format('Y-m-d H:i:s'), 'migration'], [$cut()['utc'], $cut()['source']]);
        $this->shift(['--dry-run' => true])->expectsOutputToContain('güncellemede kaydedilen')->expectsOutputToContain($cut()['utc'])->assertSuccessful();

        $settings()->where('key', 'timezone_shift.cutover')->delete();
        Process::fake(['*git*reflog*' => Process::result('', 'fatal: not a git repository', 128)]);
        $migration->up();   // reflog yok: göç anı
        $this->assertSame(now()->utc()->format('Y-m-d H:i:s'), $cut()['utc']);

        // Yeni kod kesim kaydı olmadan yazmış (canlıya güncelleme betiği dışında geçilmiş): göç kaydetmez, komut reddeder
        $settings()->where('key', 'timezone_shift.cutover')->delete();
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => 'heartbeat.scheduler', 'value' => json_encode('2026-12-04T21:00:00+02:00'),
            'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $this->assertFalse($settings()->where('key', 'timezone_shift.cutover')->exists());
        $this->shift(['--dry-run' => true])->expectsOutputToContain('Karışık veri')->expectsOutputToContain('heartbeat.scheduler')->assertFailed();
        $this->shift(['--dry-run' => true, '--before' => '2026-12-04 20:00'])->expectsOutputToContain('Deneme:')->assertSuccessful();
    }

    /**
     * Denetim 9: scripts/guncelle.sh eski dinleyiciler durduktan sonra kesimi kaydeder; göçün bu güncellemede koyduğu yedek kaydın yerine
     * geçer, önceki bir güncellemenin kaydına dokunmaz; yeni kod kesimden önce yazmışsa kaydetmez.
     */
    public function test_update_script_records_the_cutover_after_old_writers_stopped(): void
    {
        $settings = fn () => DB::table('pms_settings')->whereNull('property_id');
        $cut = fn () => json_decode((string) $settings()->where('key', 'timezone_shift.cutover')->value('value'), true);
        $settings()->where('key', 'timezone_shift.cutover')->delete();
        $settings()->insert(['property_id' => null, 'key' => 'timezone_shift.cutover', 'created_at' => now(), 'updated_at' => now(),
            'value' => json_encode(['utc' => '2026-12-04 17:40:00', 'source' => 'migration', 'recorded_at' => '2026-12-04 18:00:10'])]);   // bu güncellemenin göç adımı (kesim elle çekilme anı)

        $record = fn (string $at, string $since) => $this->artisan('pms:timezone-shift', ['--record-cutover' => $at, '--since' => $since]);
        $record('2026-12-04 18:06:30', '2026-12-04 18:00:00')->expectsOutputToContain('kaydedildi')->assertSuccessful();
        $this->assertSame(['2026-12-04 18:06:30', 'guncelle'], [$cut()['utc'], $cut()['source']]);
        $record('2027-01-10 18:00:00', '2027-01-10 17:55:00')->expectsOutputToContain('zaten kayıtlı')->assertSuccessful();   // sonraki güncelleme
        $this->assertSame('2026-12-04 18:06:30', $cut()['utc']);

        $settings()->where('key', 'timezone_shift.cutover')->update(['value' => json_encode(['utc' => '2026-12-01 10:00:00', 'source' => 'migration', 'recorded_at' => '2026-12-01 10:00:05'])]);
        $record('2026-12-04 18:06:30', '2026-12-04 18:00:00')->expectsOutputToContain('zaten kayıtlı')->assertSuccessful();   // önceki güncellemenin göçü

        // Yeni kod kesimden önce yerel saatle yazmış (önbelleksiz sitede elle git pull): kesim bilinmiyor, kayıt silinir
        $settings()->where('key', 'timezone_shift.cutover')->delete();
        $settings()->insert(['property_id' => null, 'key' => 'heartbeat.queue', 'value' => json_encode('2026-12-04T19:30:00+02:00'), 'created_at' => now(), 'updated_at' => now()]);
        $record('2026-12-04 18:06:30', '2026-12-04 18:00:00')->expectsOutputToContain('kaydedilmedi')->assertSuccessful();
        $this->assertFalse($settings()->where('key', 'timezone_shift.cutover')->exists());
        $settings()->where('key', 'heartbeat.queue')->update(['value' => json_encode('2026-12-04T20:06:40+02:00')]);   // kesimden sonra: tutarlı
        $record('2026-12-04 18:06:30', '2026-12-04 18:00:00')->expectsOutputToContain('kaydedildi')->assertSuccessful();
    }

    /** Denetim 9: yarıda kalan çevirme (ilerleme kaydı) kaldığı yerden sürer; işlenmiş satır ikinci kez kaymaz, başka kesimle devam edilmez. */
    public function test_timezone_shift_resumes_from_recorded_progress(): void
    {
        [$a, $b] = Reservation::query()->orderBy('id')->limit(2)->pluck('id')->all();
        $this->oldCode(fn () => DB::table('pms_reservations')->where('id', $b)->update(['created_at' => '2026-07-01 09:00:00', 'updated_at' => '2026-07-01 09:00:00']));
        // a: önceki çalıştırmada çevrilmiş (yerel saat), ilerleme a'da kaldı
        DB::table('pms_reservations')->where('id', $a)->update(['created_at' => '2026-07-01 12:00:00', 'updated_at' => '2026-07-01 12:00:00']);
        $before = fn (string $table) => strcmp($table, 'pms_reservations') < 0;
        $tables = array_values(array_filter(array_column(Schema::getTables(), 'name'), $before));
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => 'timezone_shift.progress', 'created_at' => now(), 'updated_at' => now(),
            'value' => json_encode(['cutover' => '2026-12-04 18:00:00', 'source' => 'option', 'tables' => ['pms_reservations' => $a], 'done' => $tables,
                'guarded' => [], 'undecided' => [], 'rows' => 1])]);

        $this->inMaintenance(fn () => $this->shift(['--before' => '2026-12-05 20:00'])->expectsOutputToContain('başka kesimle')->assertFailed());
        $this->inMaintenance(fn () => $this->shift([])->expectsOutputToContain('Yarım kalan')->assertSuccessful());

        $this->assertSame($this->localOf('2026-07-01 09:00:00'), substr((string) DB::table('pms_reservations')->where('id', $b)->value('created_at'), 0, 19));
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertSame('2026-07-01 12:00:00', substr((string) DB::table('pms_reservations')->where('id', $a)->value('created_at'), 0, 19));   // ikinci kez kaymadı
        }
    }

    public function test_timezone_shift_refuses_when_the_app_is_still_on_utc(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->artisan('pms:timezone-shift', ['--from' => 'UTC'])->expectsOutputToContain('APP_TIMEZONE')->assertFailed();
    }

    public function test_health_reports_timezone(): void
    {
        $check = fn () => collect(json_decode((string) $this->runHealth(), true)['checks'])->keyBy('check')->get('Saat dilimi');
        $row = $check();
        $state = DbTimezone::state();
        $this->assertSame($state && ! $state['named'] ? 'warn' : 'ok', $row['status'], $row['detail']);

        DB::table('pms_properties')->where('id', $this->property)->update(['timezone' => 'Europe/Istanbul']);   // yıl boyu +03:00
        $this->assertSame('warn', $check()['status']);
        $this->assertStringContainsString('tesis saat dilimi farklı', $check()['detail']);

        DB::table('pms_properties')->where('id', $this->property)->update(['timezone' => 'Asia/Nicosia']);   // Europe/Nicosia ile aynı farklar
        config(['app.timezone' => 'UTC']);
        $this->assertSame('fail', $check()['status']);
    }

    private function runHealth(): string
    {
        Artisan::call('pms:health', ['--json' => true]);

        return Artisan::output();
    }

    public function test_database_session_follows_hotel_time_on_mysql(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Oturum saat dilimi yalnız MySQL / MariaDB');
        }
        $state = DbTimezone::state();
        $this->assertNotNull($state);
        $this->assertSame($state['zone'], DB::selectOne('select @@session.time_zone as tz')->tz);
        $this->assertSame(now()->getOffset(), (int) DB::selectOne('select timestampdiff(second, utc_timestamp(), now()) as d')->d);   // oturum otel saati farkında
    }
}
