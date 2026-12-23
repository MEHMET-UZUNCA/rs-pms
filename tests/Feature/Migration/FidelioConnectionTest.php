<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\Connection\BridgeException;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use App\Support\Heartbeat;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Ayarlar → Fidelio aktarımı → Bağlantı ve Geçiş Merkezi → Kurulacak bileşenler (docs/06 §6.6). Web isteği Java çalıştırmaz, Fidelio'ya
 * bağlanmaz: istek sıraya girer, zamanlayıcı (pms:fidelio-sync) sonucu yazar. Veriler uydurmadır.
 */
class FidelioConnectionTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($this->user);
    }

    private function form(array $over = []): array
    {
        return $over + ['driver' => 'jdbc', 'host' => '192.168.200.5', 'port' => 1521, 'service' => 'FIDELIO', 'service_form' => 'auto', 'username' => 'proisv',
            'password' => 'Çok-Gizli-1', 'schema' => 'PROISV'];
    }

    public function test_connection_form_saves_encrypted_password_keeps_blank_and_never_shows_it(): void
    {
        $this->get(route('setup.fidelio-sync.connection'))->assertOk()->assertSee('data-fidelio-connection', false)->assertSee('name="host"', false);
        $this->post(route('setup.fidelio-sync.connection.save'), $this->form())->assertRedirect(route('setup.fidelio-sync.connection'))->assertSessionHasNoErrors();
        $stored = json_decode(DB::table('pms_settings')->where('key', FidelioSyncService::KEY)->value('value'), true);
        $this->assertSame(['jdbc', '192.168.200.5', 1521, 'FIDELIO', 'proisv', 'PROISV'], [$stored['driver'], $stored['host'], $stored['port'], $stored['service'], $stored['username'], $stored['schema']]);
        $this->assertSame('Çok-Gizli-1', Crypt::decryptString($stored['password']));
        $this->assertStringNotContainsString('Çok-Gizli-1', DB::table('pms_settings')->where('key', FidelioSyncService::KEY)->value('value'));

        $this->post(route('setup.fidelio-sync.connection.save'), $this->form(['password' => '']));
        $this->assertSame('Çok-Gizli-1', app(FidelioSyncService::class)->settings($this->property)['password'], 'boş bırakılınca korunur');
        $page = $this->get(route('setup.fidelio-sync.connection'))->assertOk()->assertSee(__('pms.fidelio_sync.password_kept'));
        $this->assertStringNotContainsString('Çok-Gizli-1', $page->getContent());
        $this->assertStringNotContainsString('Çok-Gizli-1', (string) DB::table('pms_audit_logs')->get()->toJson(), 'denetim kaydında şifre yok');
    }

    public function test_host_port_and_names_are_strictly_validated_against_url_injection(): void
    {
        foreach ([['host' => '10.0.0.1:1521/X'], ['host' => 'a b'], ['host' => 'evil)(HOST=x'], ['host' => '-x'], ['port' => 70000], ['port' => 'abc'],
            ['service' => 'FID/ELIO'], ['service' => 'X)(ADDRESS=(HOST=evil))'], ['service' => "X'--"], ['username' => 'a"b'], ['username' => 'x;y'],
            ['schema' => 'PRO.ISV'], ['service_form' => 'url'], ['driver' => 'thin']] as $bad) {
            $this->post(route('setup.fidelio-sync.connection.save'), $this->form($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertNull(app(FidelioSyncService::class)->settings($this->property)['host']);
        $this->post(route('setup.fidelio-sync.connection.save'), $this->form(['host' => 'fidelio-db.otel.local', 'service' => 'V8_LIVE.world']))->assertSessionHasNoErrors();
    }

    public function test_odbc_fields_only_with_odbc_and_dsn_required_there(): void
    {
        $this->post(route('setup.fidelio-sync.connection.save'), $this->form(['driver' => 'odbc', 'host' => '', 'service' => '', 'username' => 'proisv']))->assertSessionHasErrors('dsn');
        $this->post(route('setup.fidelio-sync.connection.save'), $this->form(['driver' => 'odbc', 'host' => '', 'service' => '', 'dsn' => 'FIDELIO', 'encoding' => 'Windows-1254']))
            ->assertSessionHasNoErrors();
        $s = app(FidelioSyncService::class)->settings($this->property);
        $this->assertSame(['odbc', 'FIDELIO', 'Windows-1254'], [$s['driver'], $s['dsn'], $s['encoding']]);
        $this->assertMatchesRegularExpression('/data-driver-fields="jdbc"\s+hidden/', $this->get(route('setup.fidelio-sync.connection'))->getContent());
        // JDBC'ye dönünce ODBC alanları değişmez
        $this->post(route('setup.fidelio-sync.connection.save'), $this->form(['dsn' => 'BASKA', 'encoding' => 'UTF-8']))->assertSessionHasNoErrors();
        $s = app(FidelioSyncService::class)->settings($this->property);
        $this->assertSame(['jdbc', 'FIDELIO', 'Windows-1254'], [$s['driver'], $s['dsn'], $s['encoding']]);
        $this->assertMatchesRegularExpression('/data-driver-fields="odbc"\s+hidden/', $this->get(route('setup.fidelio-sync.connection'))->getContent());
    }

    public function test_connection_test_is_queued_and_shows_version_turkish_max_profile_and_sample_time(): void
    {
        $source = new FakeFidelioSource([['PROFILE_ID' => '217594', 'NAME1' => 'DEMIR', 'CREATIONDATE' => '2024-01-01 00:00:00'],
            ['PROFILE_ID' => '217593', 'NAME1' => 'ŞAHİN', 'CREATIONDATE' => '2024-01-01 00:00:00']]);
        $source->charset = ['TR' => 'şğİçöüı', 'CS' => 'WE8ISO8859P9'];
        $this->app->instance(FidelioSource::class, $source);

        $this->from(route('setup.fidelio-sync.connection'))->post(route('setup.fidelio-sync.test'))
            ->assertRedirect(route('setup.fidelio-sync.connection'))->assertSessionHas('status', __('pms.fidelio_sync.queued'));
        $this->get(route('setup.fidelio-sync.connection'))->assertSee('data-connection-result="pending"', false);
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $r = DB::table('pms_fidelio_sync_requests')->where('kind', 'test')->first();
        $this->assertSame('done', $r->status);
        $result = json_decode($r->result, true);
        $this->assertSame([true, '217594', 2], [$result['tr_ok'], $result['max_profile'], $result['read']]);
        $this->get(route('setup.fidelio-sync.connection'))->assertSee('data-connection-result="done"', false)
            ->assertSee('217594')->assertSee(__('pms.fidelio_sync.result.tr_ok'))->assertSee('WE8ISO8859P9');

        $source->charset = ['TR' => 's?I???i', 'CS' => 'WE8ISO8859P9'];
        $this->post(route('setup.fidelio-sync.test'));
        $this->artisan('pms:fidelio-sync');
        $this->get(route('setup.fidelio-sync.connection'))->assertSee('data-connection-result="failed"', false)->assertSee(__('pms.fidelio_sync.result.tr_bad'));
    }

    public function test_known_oracle_errors_have_clear_explanations_in_both_languages(): void
    {
        $cases = [[12514, 'connect', null, 'ora_12514'], [12505, 'connect', null, 'ora_12505'], [1017, 'connect', null, 'ora_1017'], [28000, 'connect', null, 'ora_28000'],
            [942, 'query', null, 'ora_942'], [12541, 'connect', null, 'network'], [null, 'connect', 17002, 'network'], [null, 'timeout', null, 'timeout'], [1013, 'query', null, 'timeout']];
        foreach (['tr', 'en'] as $locale) {
            app()->setLocale($locale);
            $seen = [];
            foreach ($cases as [$ora, $kind, $code, $key]) {
                $e = new BridgeException($kind, $ora, $code, 'ayrıntı');
                $this->assertSame($key, $e->key());
                $this->assertStringNotContainsString('pms.fidelio_sync', $e->getMessage());
                $seen[$key] = $e->getMessage();
            }
            $this->assertCount(7, array_unique($seen));
        }
        app()->setLocale('tr');
        $this->assertStringStartsWith('ORA-01017: ', (new BridgeException('connect', 1017))->getMessage());
    }

    public function test_components_list_is_filled_by_the_cli_and_shows_commands_without_paths(): void
    {
        config(['services.fidelio_sync.java_binary' => '/yok/java', 'services.fidelio_sync.driver_dir' => storage_path('framework/testing/fidelio-bos')]);
        MigrationSettings::for($this->property)->update(['mode' => 'sync'], $this->user->id);

        // Zamanlayıcı yok: ilk satırda açıkça
        $page = $this->get(route('setup.migration'))->assertOk()->assertSee('data-components', false)->assertSee('data-components-scheduler-down', false);
        $this->assertLessThan(strpos($page->getContent(), 'data-component="java"'), strpos($page->getContent(), 'data-components-scheduler-down'));

        $this->post(route('setup.migration.check'))->assertSessionHas('status', __('pms.migration.comp.queued'));
        $this->assertSame(1, DB::table('pms_fidelio_sync_requests')->where('kind', 'components')->where('status', 'queued')->count());
        $this->get(route('setup.migration'))->assertSee('data-components-pending="1"', false)->assertSee('data-component="java" data-state="unknown"', false);

        Heartbeat::beat('scheduler', 0);
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $this->assertSame('done', DB::table('pms_fidelio_sync_requests')->where('kind', 'components')->value('status'));
        $page = $this->get(route('setup.migration'))->assertOk()->assertDontSee('data-components-scheduler-down', false)
            ->assertSee('data-component="java" data-state="missing"', false)->assertSee('data-component="driver" data-state="missing"', false)
            ->assertSee('data-component="bridge" data-state="missing"', false)->assertSee('data-component="scheduler" data-state="ok"', false)
            ->assertSee('data-component="connection" data-state="unknown"', false)->assertDontSee('data-component="odbc"', false)
            ->assertSee('dnf install -y java-17-openjdk-devel')->assertSee('bash scripts/fidelio-surucu.sh')
            ->assertSee(__('pms.migration.comp.run_as', ['user' => 'root']))->assertSee(__('pms.migration.comp.run_as', ['user' => 'pms']))
            ->assertSee('data-copy-command', false)->assertSee('data-check="oracle_driver"', false);
        $this->assertStringNotContainsString(storage_path(), $page->getContent(), 'tam dosya yolu yok');
        $this->assertStringNotContainsString('/yok/java', $page->getContent());

        // ODBC seçilince yalnız ODBC satırı (JDBC bileşenleri gerekmez)
        app(FidelioSyncService::class)->save($this->property, ['driver' => 'odbc', 'dsn' => 'FIDELIO'], null);
        $this->get(route('setup.migration'))->assertSee('data-component="odbc"', false)->assertDontSee('data-component="java"', false);
    }

    /** 1366 genişlikte (EN) Fidelio bağlantısı satırının uzun metni sağdaki kontrol listesinin üstüne taşıyordu: kendi sütununda kırılır. */
    public function test_long_component_detail_wraps_inside_its_column(): void
    {
        app()->setLocale('en');
        $page = $this->get(route('setup.migration'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<div class="[^"]*\bmin-w-0\b[^"]*" data-migration-checks>/', $page, 'ızgara sütunu içeriğe göre genişlemez');
        preg_match('/<tr data-component="connection".*?<\/tr>/s', $page, $row);
        $this->assertNotEmpty($row);
        $this->assertMatchesRegularExpression('/<td class="[^"]*!whitespace-normal[^"]*\[overflow-wrap:anywhere\][^"]*" data-component-detail>/', $row[0]);
        $this->assertStringContainsString(e(__('pms.migration.comp.never_tested')), $row[0]);
    }

    public function test_components_report_installed_when_java_driver_and_bridge_are_present(): void
    {
        $check = app(ConnectionCheck::class);
        $rows = $check->parts(app(FidelioSyncService::class)->settings($this->property));
        if ($rows['java']['state'] !== 'ok' || $rows['driver']['state'] === 'missing' || $rows['bridge']['state'] === 'missing') {
            $this->markTestSkipped('Java / sürücü / köprü kurulu değil (bash scripts/fidelio-surucu.sh)');
        }
        $this->assertSame(['ok', 'ok', 'ok'], [$rows['java']['state'], $rows['driver']['state'], $rows['bridge']['state']], json_encode($rows));
        $this->assertMatchesRegularExpression('/^ojdbc\d \S+ \+ orai18n \S+$/', (string) $rows['driver']['version']);
        $this->assertStringNotContainsString('/', json_encode($rows), 'yol yok');
    }
}
