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

    public function test_timezone_shift_converts_instants_once_and_keeps_wall_clock_columns(): void
    {
        // Eski uygulamanın kayıtları: UTC metin, veritabanının varsayılan oturumuyla yazılmış
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            DB::statement('SET time_zone = @@global.time_zone');
        }
        $r = Reservation::query()->where('status', 'in_house')->whereNotNull('room_id')->orderBy('id')->firstOrFail();
        $other = Reservation::query()->where('id', '!=', $r->id)->orderBy('id')->firstOrFail();
        DB::table('pms_reservations')->where('id', $r->id)->update(['created_at' => '2026-07-01 09:00:00']);       // UTC (yaz) → 12:00
        DB::table('pms_reservations')->where('id', $other->id)->update(['created_at' => '2026-12-01 09:00:00']);   // UTC (kış) → 11:00
        $wake = DB::table('pms_wakeup_calls')->insertGetId(['property_id' => $this->property, 'reservation_id' => $r->id, 'room_id' => $r->room_id,
            'call_at' => '2026-07-02 06:30:00', 'status' => 'pending', 'source' => 'manual', 'created_at' => '2026-07-01 20:00:00', 'updated_at' => '2026-07-01 20:00:00']);
        if ($mysql) {
            DbTimezone::apply(DB::connection());
        }
        // Yedek kipte (saat dilimi tabloları yok: test MariaDB'si) oturum o anki sabit farkla okur
        $state = DbTimezone::state();
        $local = fn (string $utc) => CarbonImmutable::parse($utc, 'UTC')->setTimezone($state && ! $state['named'] ? $state['zone'] : config('app.timezone'))->format('Y-m-d H:i:s');
        $opts = ['--from' => 'UTC', '--allow-offset-session' => true];

        $this->artisan('pms:timezone-shift', $opts + ['--dry-run' => true])->expectsOutputToContain('Deneme:')->assertSuccessful();
        $callAt = fn () => substr((string) DB::table('pms_wakeup_calls')->where('id', $wake)->value('call_at'), 0, 19);
        $mysql ? $this->assertNotSame('2026-07-02 06:30:00', $callAt()) : $this->assertSame('2026-07-02 06:30:00', $callAt());   // MySQL: henüz eski oturumun metni
        $this->assertNull(DB::table('pms_settings')->whereNull('property_id')->where('key', 'timezone_shift')->value('value'));

        $this->artisan('pms:timezone-shift', $opts)->assertSuccessful();
        $this->assertSame($local('2026-07-01 09:00:00'), substr((string) DB::table('pms_reservations')->where('id', $r->id)->value('created_at'), 0, 19));
        $this->assertSame($local('2026-12-01 09:00:00'), substr((string) DB::table('pms_reservations')->where('id', $other->id)->value('created_at'), 0, 19));
        $w = DB::table('pms_wakeup_calls')->where('id', $wake)->first();
        $this->assertSame('2026-07-02 06:30:00', substr((string) $w->call_at, 0, 19));    // kullanıcının girdiği yerel saat aynı
        $this->assertSame($local('2026-07-01 20:00:00'), substr((string) $w->created_at, 0, 19));
        $this->assertSame('Europe/Nicosia', json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'timezone_shift')->value('value'), true)['to']);

        // İkinci çalıştırma reddedilir (saatler iki kez kaymaz)
        $this->artisan('pms:timezone-shift', $opts)->expectsOutputToContain('daha önce çevrildi')->assertFailed();
        $this->assertSame($local('2026-07-01 09:00:00'), substr((string) DB::table('pms_reservations')->where('id', $r->id)->value('created_at'), 0, 19));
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
