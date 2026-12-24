<?php

namespace Tests\Feature\Domain;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Support\Health\SystemHealth;
use App\Support\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Ops: pms:health — servis sinyalleri, gece kapanışı, yedek, disk ve tarama paylaşımı; HATA varsa çıkış kodu 1. */
class HealthCheckTest extends DomainTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/rspms-health-'.uniqid();
        mkdir("{$this->dir}/backups", 0777, true);
        mkdir("{$this->dir}/scan", 0777, true);
        config(['backup.path' => "{$this->dir}/backups", 'backup.copy_path' => null]);
    }

    protected function tearDown(): void
    {
        SystemHealth::$mountsFile = '/proc/mounts';
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, array{status: string, detail: string}>} */
    private function health(): array
    {
        $code = Artisan::call('pms:health', ['--json' => true, '--min-free-gb' => 0.1]);
        $out = json_decode(Artisan::output(), true);

        return [$code, collect($out['checks'])->keyBy('check')->all()];
    }

    private function healthyServicesAndBackups(): void
    {
        Heartbeat::beat('scheduler', 0);
        Heartbeat::beat('queue', 0);
        touch("{$this->dir}/backups/rs-pms_mysql_x.sql.gz");
        touch("{$this->dir}/backups/rs-pms_files_x.tar.gz");
        $this->fetched(now()->subDay());
    }

    private function fetched($at): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => ExchangeRateService::LAST_FETCH],
            ['value' => json_encode(['at' => $at->toIso8601String(), 'source' => 'kktcmb', 'count' => 12])]);
    }

    /** Bugünün kuru: sabah çekiminden önce dünkü yeter, sonra bugünkü beklenir; kuru kesilen döviz uyarıdır. */
    public function test_todays_exchange_rates_are_checked(): void
    {
        $this->healthyServicesAndBackups();
        $state = fn () => $this->health()[1]['Döviz kurları (RCK)'];
        $this->assertSame('ok', $state()['status']);   // 03:00, çekim dün
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'Europe/Nicosia'));
        $this->assertSame('fail', $state()['status']);
        $this->assertStringContainsString('bugünün kuru alınamadı', $state()['detail']);
        $this->fetched(now());
        $this->assertSame('ok', $state()['status']);
        $rate = ['property_id' => $this->property, 'rate_type' => 'day', 'posting_rate' => 50, 'source' => 'kktcmb'];
        DB::table('pms_exchange_rates')->insert([$rate + ['currency_code' => 'EUR', 'business_date' => '2026-11-30'], $rate + ['currency_code' => 'USD', 'business_date' => '2026-12-01']]);
        $this->assertSame('warn', $state()['status']);
        $this->assertStringContainsString('2026-12-01 için eksik: EUR', $state()['detail']);
        DB::table('pms_settings')->where('key', ExchangeRateService::LAST_FETCH)->delete();
        ExchangeRateService::setSource($this->property, 'manual', null);
        $this->assertStringContainsString('kaynak elle', $state()['detail']);
    }

    /** Son çekim saati otelin saatiyle (kışın Lefkoşa İstanbul'dan bir saat geri), ekranla aynı; gecikme kuralı İstanbul gününe göre kalır. */
    public function test_last_fetch_time_is_shown_in_hotel_time(): void
    {
        $this->healthyServicesAndBackups();
        DB::table('pms_properties')->where('id', $this->property)->update(['timezone' => 'Europe/Nicosia']);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'Europe/Nicosia'));
        $this->fetched(CarbonImmutable::parse('2026-12-02 09:15:00', 'Europe/Nicosia'));
        $this->assertStringContainsString('son çekim 02.12.2026 09:15', $this->health()[1]['Döviz kurları (RCK)']['detail']);
        $this->assertSame('02.12.2026 09:15', ExchangeRateService::lastFetch($this->property)['at']->format('d.m.Y H:i'));
        // 23:30 Lefkoşa = ertesi gün 00:30 İstanbul: o günün çekimi sayılır
        $this->fetched(CarbonImmutable::parse('2026-12-01 23:30:00', 'Europe/Nicosia'));
        $this->assertFalse(ExchangeRateService::lastFetch($this->property)['overdue']);
    }

    /** Köprü sürümü ve ayrıntısı kodlu nottur: ham anahtar değil Türkçe metin yazılır. */
    public function test_driver_row_translates_coded_notes(): void
    {
        $this->healthyServicesAndBackups();
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->mock(ConnectionCheck::class)->shouldReceive('parts')->andReturn([
            'java' => ['state' => 'ok', 'version' => '17.0.9', 'detail' => null],
            'driver' => ['state' => 'missing', 'version' => null, 'detail' => MigrationNote::make('pms.migration.comp.no_driver')],
            'bridge' => ['state' => 'ok', 'version' => MigrationNote::make('pms.migration.comp.bridge_version', ['bridge' => '1.4', 'java' => '17']), 'detail' => null]]);
        $detail = $this->health()[1]['Fidelio bağlantı sürücüsü (RCK)']['detail'];
        $this->assertStringContainsString('köprü 1.4 · Java 17', $detail);
        $this->assertStringContainsString(__('pms.migration.comp.no_driver', [], 'tr'), $detail);
        $this->assertStringNotContainsString('@{', $detail);
    }

    public function test_healthy_system_exits_zero(): void
    {
        $this->healthyServicesAndBackups();
        [$code, $checks] = $this->health();

        $this->assertSame(0, $code);
        $this->assertSame('ok', $checks['Servis: scheduler']['status']);
        $this->assertSame('ok', $checks['Servis: queue']['status']);
        $this->assertSame('ok', $checks['Gece kapanışı (RCK)']['status']);
        $this->assertSame('ok', $checks['Yedek: veritabanı']['status']);
        $this->assertSame('ok', $checks['Disk: storage']['status']);
        $this->assertArrayNotHasKey('Servis: interface-pbx', $checks);   // arayüz kapalı: denetlenmez
        $this->assertArrayNotHasKey('Tarama klasörü (RCK)', $checks);
    }

    /**
     * Denetim 21: santral dinleyicisi çalışıyor (istemci kipinde bağlanmadan da sinyal verir) ama hat kapalıysa sağlık raporu bunu
     * gösterir; hat açıkken TAMAM.
     */
    public function test_interface_link_status_is_reported(): void
    {
        $this->healthyServicesAndBackups();
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')
            ->update(['is_active' => true, 'link_status' => 'down', 'last_seen_at' => now()->subHours(3)]);
        Heartbeat::beat('interface-pbx', 0);

        $check = collect($this->health()[1])->first(fn ($c, $k) => str_starts_with($k, 'Servis: interface-pbx'));
        $this->assertSame('warn', $check['status']);
        $this->assertStringContainsString('bağlantı yok', $check['detail']);

        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['link_status' => 'up', 'last_seen_at' => now()]);
        $check = collect($this->health()[1])->first(fn ($c, $k) => str_starts_with($k, 'Servis: interface-pbx'));
        $this->assertSame('ok', $check['status']);
        $this->assertStringContainsString('bağlantı açık', $check['detail']);
    }

    public function test_stopped_services_missing_backup_and_overdue_audit_fail(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 07:30:00', 'Asia/Nicosia'));
        [$code, $checks] = $this->health();

        $this->assertSame(1, $code);
        $this->assertSame('fail', $checks['Servis: scheduler']['status']);
        $this->assertSame('fail', $checks['Servis: queue']['status']);
        $this->assertSame('fail', $checks['Yedek: veritabanı']['status']);
        $this->assertSame('fail', $checks['Gece kapanışı (RCK)']['status']);
        $this->assertStringContainsString('2026-12-01 hâlâ açık', $checks['Gece kapanışı (RCK)']['detail']);

        // Varsayılan 06:00; otel 08:00 derse 07:30'da henüz gecikmiş sayılmaz
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => 'global.night_audit'],
            ['value' => json_encode(['health_due_hour' => 8]), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('ok', $this->health()[1]['Gece kapanışı (RCK)']['status']);
    }

    public function test_stuck_and_interrupted_night_audit_fail(): void
    {
        $this->healthyServicesAndBackups();
        $run = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running',
            'current_step' => 'room_charges', 'started_at' => now()->subHour(), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
        [$code, $checks] = $this->health();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('takılı', $checks['Gece kapanışı (RCK)']['detail']);

        // iş günü ilerledi, new_day yarıda kaldı (HATA-128)
        DB::table('pms_night_audit_steps')->insert(['run_id' => $run, 'code' => 'advance_date', 'sequence' => 6, 'status' => 'done', 'started_at' => now(), 'finished_at' => now()]);
        DB::table('pms_night_audit_runs')->where('id', $run)->update(['status' => 'failed', 'current_step' => 'new_day']);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);
        [$code, $checks] = $this->health();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('yarıda kaldı', $checks['Gece kapanışı (RCK)']['detail']);
    }

    public function test_scan_share_must_be_a_mounted_network_share(): void
    {
        $this->healthyServicesAndBackups();
        ScanInboxSettings::save($this->property, ['inbox_path' => "{$this->dir}/scan", 'enabled' => true], null);
        file_put_contents("{$this->dir}/mounts", "/dev/sda1 / ext4 rw 0 0\n");
        SystemHealth::$mountsFile = "{$this->dir}/mounts";

        [$code, $checks] = $this->health();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('bağlı değil', $checks['Tarama klasörü (RCK)']['detail']);

        file_put_contents("{$this->dir}/mounts", "/dev/sda1 / ext4 rw 0 0\n//tarayici-pc/scan ".realpath("{$this->dir}/scan")." cifs rw 0 0\n");
        [$code, $checks] = $this->health();
        $this->assertSame(0, $code, json_encode($checks, JSON_UNESCAPED_UNICODE));
        $this->assertSame('ok', $checks['Tarama klasörü (RCK)']['status']);

        exec('rm -rf '.escapeshellarg("{$this->dir}/scan"));
        $this->assertStringContainsString('okunamıyor', $this->health()[1]['Tarama klasörü (RCK)']['detail']);
    }

    /**
     * Canlı: güncelleme yarıda kaldı, site bakımda kaldı, kullanıcı 503 ile fark etti. pms:health bakım modunu HATA satırı olarak yazar:
     * son güncelleme günlüğü ve yapılacak komutla.
     */
    public function test_maintenance_mode_is_an_explicit_failure(): void
    {
        $this->healthyServicesAndBackups();
        $this->assertSame('ok', $this->health()[1]['Bakım modu']['status']);

        $log = storage_path('logs/guncelleme-20261223-031500.log');
        @mkdir(dirname($log), 0777, true);
        touch($log);
        $this->app->maintenanceMode()->activate([]);
        try {
            [$code, $checks] = $this->health();
        } finally {
            $this->app->maintenanceMode()->deactivate();
            @unlink($log);
        }
        $this->assertSame(1, $code);
        $this->assertSame('fail', $checks['Bakım modu']['status']);
        $this->assertStringContainsString('503', $checks['Bakım modu']['detail']);
        $this->assertStringContainsString('storage/logs/guncelleme-20261223-031500.log', $checks['Bakım modu']['detail']);
        $this->assertStringContainsString('bash scripts/guncelle.sh', $checks['Bakım modu']['detail']);
        $this->assertStringContainsString('php artisan up', $checks['Bakım modu']['detail']);
    }

    /**
     * Canlı: .env QUEUE_CONNECTION=redis, crontab işçisi `queue:work database` dinliyordu; health yalnız "hiç sinyal yok" dedi. İşçi her
     * döngüde dinlediği bağlantıyı kaydeder (gerçek işçi, --stop-when-empty); uyuşmazlık HATA, nedeni ve çözümüyle.
     */
    public function test_queue_worker_on_another_connection_is_reported_with_the_fix(): void
    {
        $this->healthyServicesAndBackups();
        DB::table('pms_settings')->where('key', 'heartbeat.queue')->delete();
        config(['queue.default' => 'redis']);
        (new \ReflectionProperty(Heartbeat::class, 'last'))->setValue(null, []);   // süreç içi 30 sn sınırı önceki testten kalmasın
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);
        $this->assertNotNull(Heartbeat::last('queue-worker.database'));

        [$code, $checks] = $this->health();
        $this->assertSame(1, $code);
        $queue = $checks['Servis: queue'];
        $this->assertSame('fail', $queue['status']);
        $this->assertStringContainsString("işçi 'database' dinliyor", $queue['detail']);
        $this->assertStringContainsString("'redis' kuyruğuna", $queue['detail']);
        $this->assertStringContainsString("'queue:work redis'", $queue['detail']);
        $this->assertStringContainsString('pkill -u pms -f queue:work', $queue['detail']);

        // Doğru bağlantıyı dinleyen işçi varsa uyuşmazlık yok
        config(['queue.default' => 'database']);
        Heartbeat::beat('queue', 0);
        $this->assertSame('ok', $this->health()[1]['Servis: queue']['status']);

        // İşçi hiç yoksa: durmuş ve crontab satırı sorulur
        $this->travel(20)->minutes();
        config(['queue.default' => 'redis']);
        $detail = $this->health()[1]['Servis: queue']['detail'];
        $this->assertStringContainsString('durmuş', $detail);
        $this->assertStringContainsString("'queue:work redis' satırı var mı", $detail);
    }
}
