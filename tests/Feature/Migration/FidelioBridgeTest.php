<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Sync\Connection\BridgeException;
use App\Domain\Migration\Sync\Connection\BridgeRuntime;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Domain\Migration\Sync\Connection\JdbcTransport;
use App\Domain\Migration\Sync\Connection\OdbcTransport;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * JDBC köprüsü gerçek süreçle (docs/06 §6.6). Oracle yok: protokol H2 JDBC sürücüsüyle (Oracle kipi) denenir; köprü yalnız test kipinde
 * (-Dfidelio.bridge.test=1) JDBC URL'si kabul eder. Köprü her koşuda depodaki kaynaktan derlenir. Gerekenler: java + javac ve H2 jar'ı
 * (bash scripts/fidelio-surucu.sh --test-driver; yoksa test atlanır). Gerçek ojdbc varsa servis adı → SID geçişi sahte bir Oracle
 * dinleyicisine karşı da denenir.
 */
class FidelioBridgeTest extends TestCase
{
    private const SECRET = 'Gizli-Parola-Ş123!';

    private static ?string $build = null;

    private string $sqlFile;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('proc_open') || PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('proc_open / Linux gerekli');
        }
        if (! $this->h2()) {
            $this->markTestSkipped('H2 JDBC sürücüsü yok: bash scripts/fidelio-surucu.sh --test-driver');
        }
        self::$build ??= $this->compile();
        $this->sqlFile = tempnam(sys_get_temp_dir(), 'fbt').'.sql';
        file_put_contents($this->sqlFile, "CREATE SCHEMA PROISV;\n"
            .'CREATE TABLE PROISV.PRO_ISV_PROFILEINFO (PROFILE_ID NUMBER(10), NAME1 VARCHAR2(80), NAME2 VARCHAR2(80), CREATIONDATE DATE, BAL NUMBER(10,2), NOTE CLOB);'."\n"
            ."INSERT INTO PROISV.PRO_ISV_PROFILEINFO SELECT X, 'ŞÜKRÜ ÇAĞLAR İĞDIR ı ' || X, NULL, TIMESTAMP '2024-03-31 02:30:00', 1234.50, 'not ğüşiöç' FROM SYSTEM_RANGE(1, 30000);\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->sqlFile ?? '');
        @unlink(substr($this->sqlFile ?? '', 0, -4));   // tempnam'ın açtığı uzantısız dosya
        parent::tearDown();
    }

    private function h2(): ?string
    {
        $dir = BridgeRuntime::fromConfig()->dir;

        return (glob($dir.'/test/h2-*.jar') ?: [null])[0];
    }

    /** Depodaki kaynağı geçici klasöre derler (her koşu güncel kaynak). */
    private function compile(): string
    {
        $javac = (new BridgeRuntime('/nonexistent'))->javac();
        if ($javac === null) {
            $this->markTestSkipped('javac yok');
        }
        $dir = sys_get_temp_dir().'/fidelio-bridge-test-'.getmypid();
        @mkdir($dir.'/bridge', 0777, true);
        register_shutdown_function(fn () => exec('rm -rf '.escapeshellarg($dir)));
        $p = new Process([$javac, '--release', '11', '-encoding', 'UTF-8', '-nowarn', '-d', $dir.'/bridge', base_path(BridgeRuntime::SOURCE)]);
        $p->run();
        $this->assertFileExists($dir.'/bridge/FidelioBridge.class', $p->getErrorOutput());

        return $dir;
    }

    private function runtime(): BridgeRuntime
    {
        return new BridgeRuntime(self::$build, null, [$this->h2()], true);
    }

    private function transport(int $timeout = 30, string $db = 'fbt'): JdbcTransport
    {
        return new JdbcTransport(['url' => "jdbc:h2:mem:{$db}".getmypid().";MODE=Oracle;INIT=RUNSCRIPT FROM '{$this->sqlFile}'", 'username' => 'sa',
            'password' => self::SECRET], $this->runtime(), $timeout, 15, 500);
    }

    public function test_large_result_turkish_null_dates_decimals_and_clob_through_the_source(): void
    {
        $t = $this->transport();
        $source = new OdbcFidelioSource(['schema' => 'PROISV', 'driver' => 'jdbc'], $t);
        $this->assertSame('jdbc', $source->transportInfo()['driver']);
        $this->assertSame('30000', $source->maxId('profiles'));

        // Sınırlı pencere (assertBounded aynen): 5000 satır, kolon adları büyük harf, değerler metin
        $rows = iterator_to_array($source->page('profiles', ['strategy' => 'id', 'upper' => '30001', 'span' => 6000], 5000), false);
        $this->assertCount(5000, $rows);
        $this->assertSame(['PROFILE_ID' => '30000', 'NAME1' => 'ŞÜKRÜ ÇAĞLAR İĞDIR ı 30000', 'NAME2' => null, 'CREATIONDATE' => '2024-03-31 02:30:00',
            'BAL' => '1234.50', 'NOTE' => 'not ğüşiöç'], $rows[0]);
        $this->assertSame('25001', $rows[4999]['PROFILE_ID']);

        // Büyük sonuç: 30.000 satır tek sorguda, satır satır
        $n = 0;
        foreach ($t->select('SELECT PROFILE_ID, NAME1 FROM PROISV.PRO_ISV_PROFILEINFO WHERE ROWNUM <= 30000') as $row) {
            $n++;
        }
        $this->assertSame(30000, $n);

        // Yarıda bırakılan sonuç: sonraki sorgudan önce okunup atılır
        foreach ($t->select('SELECT PROFILE_ID FROM PROISV.PRO_ISV_PROFILEINFO WHERE ROWNUM <= 1000') as $row) {
            break;
        }
        $this->assertSame('30000', $source->maxId('profiles'));

        // Sınırsız sorgu köprüye hiç gitmez
        $this->expectExceptionMessage('Sınırsız Fidelio sorgusu reddedildi');
        iterator_to_array((function () use ($source) {
            $m = new \ReflectionMethod($source, 'rows');

            return $m->invoke($source, 'SELECT * FROM PROISV.PRO_ISV_PROFILEINFO');
        })());
    }

    public function test_query_timeout_is_enforced_and_the_connection_stays_usable(): void
    {
        $t = $this->transport(2);
        $t->info();
        $started = microtime(true);
        try {
            foreach ($t->select('SELECT COUNT(*) FROM SYSTEM_RANGE(1, 100000000000) A, SYSTEM_RANGE(1, 1000) B WHERE ROWNUM <= 5') as $row) {
            }
            $this->fail('zaman aşımı yok');
        } catch (BridgeException $e) {
            $this->assertSame('timeout', $e->key());
            $this->assertSame(__('pms.fidelio_sync.bridge.timeout'), $e->getMessage());
        }
        $this->assertLessThan(14, microtime(true) - $started, 'zaman aşımı gerçekten uygulanmalı');
        $this->assertSame([['N' => '1']], iterator_to_array($t->select('SELECT 1 AS N FROM DUAL WHERE ROWNUM <= 1'), false));
    }

    public function test_only_select_runs_and_error_messages_carry_no_values_or_password(): void
    {
        $t = $this->transport();
        foreach (['DELETE FROM PROISV.PRO_ISV_PROFILEINFO', 'SELECT 1 FROM DUAL; DROP TABLE X', 'SELECT * FROM PROISV.PRO_ISV_PROFILEINFO WHERE ROWNUM <= 1 FOR UPDATE'] as $sql) {
            try {
                iterator_to_array($t->select($sql));
                $this->fail('reddedilmedi: '.$sql);
            } catch (BridgeException $e) {
                $this->assertSame('denied', $e->kind);
            }
        }
        try {
            iterator_to_array($t->select("SELECT * FROM NOPE WHERE A = '".self::SECRET."' AND B = 12345678901"));
            $this->fail('hata yok');
        } catch (BridgeException $e) {
            $this->assertSame('query', $e->kind);
            $this->assertNotNull($e->driverCode);
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringNotContainsString('12345678901', $e->getMessage());
            $this->assertStringNotContainsString('NOPE', $e->getMessage(), 'tırnak içindeki ad gizlenir');
        }
    }

    public function test_password_is_not_in_the_command_line_or_environment_of_the_bridge(): void
    {
        putenv('RS_PMS_SECRET_PROBE=sizmamali');
        try {
            $t = $this->transport();
            $t->info();
            $pid = $t->pid();
            $this->assertNotNull($pid);
            $this->assertFileExists("/proc/{$pid}/cmdline");
            $cmdline = str_replace("\0", ' ', (string) file_get_contents("/proc/{$pid}/cmdline"));
            $environ = str_replace("\0", "\n", (string) @file_get_contents("/proc/{$pid}/environ"));
            $this->assertStringContainsString('FidelioBridge', $cmdline);
            $this->assertStringNotContainsString(self::SECRET, $cmdline);
            $this->assertStringNotContainsString(self::SECRET, $environ);
            $this->assertStringNotContainsString('RS_PMS_SECRET_PROBE', $environ, 'uygulamanın ortamı köprüye geçmez');
            $this->assertStringNotContainsString('APP_KEY', $environ);
            $this->assertStringNotContainsString('DB_PASSWORD', $environ);
            $t->close();
        } finally {
            putenv('RS_PMS_SECRET_PROBE');
        }
    }

    public function test_bridge_exits_when_stdin_closes_and_when_the_parent_is_killed(): void
    {
        // stdin kapanınca (close): sorgu sürerken bile köprü çıkar
        $t = $this->transport(60);
        $t->info();
        $pid = $t->pid();
        $t->close();
        $this->assertTrue($this->gone($pid, 5), 'stdin kapanınca köprü çıkmalı');

        // Üst PHP süreci kill -9: köprü (torun) kendisi çıkar
        $script = sys_get_temp_dir().'/fbt-parent-'.getmypid().'.php';
        file_put_contents($script, '<?php require '.var_export(base_path('vendor/autoload.php'), true).";\n"
            .'$rt = new App\Domain\Migration\Sync\Connection\BridgeRuntime('.var_export(self::$build, true).', null, ['.var_export($this->h2(), true)."], true);\n"
            .'$t = new App\Domain\Migration\Sync\Connection\JdbcTransport(["url" => '.var_export('jdbc:h2:mem:kill;MODE=Oracle', true).', "username" => "sa", "password" => "x"], $rt, 120);'."\n"
            .'$t->info(); echo $t->pid(), "\n"; flush();'."\n"
            .'foreach ($t->select("SELECT COUNT(*) FROM SYSTEM_RANGE(1, 100000000000) A, SYSTEM_RANGE(1, 1000) B WHERE ROWNUM <= 5") as $r) {}'."\n");
        $parent = new Process([PHP_BINARY, $script]);
        $parent->start();
        $bridge = null;
        $until = microtime(true) + 30;
        while ($bridge === null && microtime(true) < $until && $parent->isRunning()) {
            usleep(100_000);
            $bridge = preg_match('/^(\d+)\n/', $parent->getOutput(), $m) ? (int) $m[1] : null;
        }
        @unlink($script);
        $this->assertNotNull($bridge, 'köprü başlamadı: '.$parent->getErrorOutput());
        usleep(500_000);   // sorgu başladı
        $this->assertDirectoryExists("/proc/{$bridge}");
        posix_kill($parent->getPid(), SIGKILL);
        $this->assertTrue($this->gone($bridge, 5), 'üst süreç kill -9 ile ölünce köprü kalmamalı');
    }

    private function gone(?int $pid, int $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            if ($stat === false || preg_match('/^\d+ \(.*\) Z /', $stat)) {   // yok ya da zombi (çıkmış, üstü henüz toplamadı)
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    public function test_connection_fields_are_validated_before_any_process_and_again_in_the_bridge(): void
    {
        foreach ([['host' => '10.0.0.1:1521/X?', 'service' => 'FIDELIO'], ['host' => '10.0.0.1', 'service' => 'FID/ELIO'], ['host' => 'a b', 'service' => 'X'],
            ['host' => '10.0.0.1', 'service' => 'X)(ADDRESS=(HOST=evil)']] as $bad) {
            $t = new JdbcTransport($bad + ['port' => 1521, 'username' => 'proisv', 'password' => 'x'], new BridgeRuntime(self::$build));
            try {
                $t->info();
                $this->fail('kabul edildi: '.json_encode($bad));
            } catch (BridgeException $e) {
                $this->assertSame('denied', $e->kind);
                $this->assertNull($t->pid(), 'süreç başlatılmaz');
            }
        }
        $this->assertSame('no_host', $this->kindOf(new JdbcTransport(['host' => '', 'service' => ''], new BridgeRuntime(self::$build))));

        // Köprü aynı denetimi kendisi yapar (PHP atlanırsa)
        $p = proc_open((new BridgeRuntime(self::$build))->command(), [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        fwrite($pipes[0], json_encode(['op' => 'connect', 'host' => 'evil/x', 'port' => 1521, 'service' => 'S', 'user' => 'u', 'password' => self::SECRET])."\n");
        fflush($pipes[0]);
        $line = fgets($pipes[1]);
        fclose($pipes[0]);
        proc_close($p);
        $r = json_decode((string) $line, true);
        $this->assertSame('denied', $r['kind']);
        $this->assertStringNotContainsString(self::SECRET, (string) $line);
    }

    private function kindOf(JdbcTransport $t): string
    {
        try {
            $t->info();
        } catch (BridgeException $e) {
            return $e->kind;
        }

        return 'ok';
    }

    public function test_service_name_falls_back_to_sid_against_a_fake_oracle_listener(): void
    {
        $rt = BridgeRuntime::fromConfig();
        $ojdbc = array_values(array_filter($rt->jars(), fn ($j) => str_contains(basename($j), 'ojdbc')));
        if (! $ojdbc) {
            $this->markTestSkipped('ojdbc yok: bash scripts/fidelio-surucu.sh');
        }
        // Sahte dinleyici: servis adına ORA-12514, SID'e ORA-12505 (TNS REFUSE paketi); gelen bağlantı türlerini yazar
        $log = tempnam(sys_get_temp_dir(), 'tns');
        $port = 20000 + getmypid() % 20000;
        $listener = new Process([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:'.$port.'"); fwrite(STDOUT, "ready\n");'
            .'while ($c = @stream_socket_accept($s, 30)) { stream_set_timeout($c, 1); $buf = ""; '
            .'while (! str_contains($buf, "CONNECT_DATA") || substr(rtrim($buf), -1) !== ")") { $d = fread($c, 4096); if ($d === "" || $d === false) break; $buf .= $d; } '
            .'$err = str_contains($buf, "SERVICE_NAME") ? 12514 : 12505; file_put_contents('.var_export($log, true).', ($err === 12514 ? "S" : "I"), FILE_APPEND); '
            .'$data = "(DESCRIPTION=(TMP=)(VSNNUM=318767104)(ERR=$err)(ERROR_STACK=(ERROR=(CODE=$err)(EMFI=4))))"; '
            .'$body = "\x22\x00".pack("n", strlen($data)).$data; fwrite($c, pack("n", 8 + strlen($body))."\x00\x00\x04\x00\x00\x00".$body); usleep(200000); fclose($c); }']);
        $listener->start();
        $until = microtime(true) + 10;
        while (! str_contains($listener->getOutput(), 'ready') && microtime(true) < $until) {
            usleep(50_000);
        }
        try {
            $t = new JdbcTransport(['host' => '127.0.0.1', 'port' => $port, 'service' => 'FIDELIO', 'service_form' => 'auto', 'username' => 'proisv',
                'password' => self::SECRET], new BridgeRuntime($rt->dir), 30, 10);
            try {
                $t->info();
                $this->fail('bağlanmamalıydı');
            } catch (BridgeException $e) {
                $this->assertSame([12505, 'ora_12505'], [$e->ora, $e->key()]);
                $this->assertStringStartsWith('ORA-12505: ', $e->getMessage());
                $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            }
            $this->assertStringStartsWith('SI', (string) file_get_contents($log), 'önce service name, sonra SID denenir');

            // Yalnız service name: SID denenmez
            file_put_contents($log, '');
            $t = new JdbcTransport(['host' => '127.0.0.1', 'port' => $port, 'service' => 'FIDELIO', 'service_form' => 'service', 'username' => 'proisv',
                'password' => 'x'], new BridgeRuntime($rt->dir), 30, 10);
            $this->assertSame('connect', $this->kindOf($t));
            $this->assertSame('S', file_get_contents($log));

            // Kapalı port: ağ hatası açıklaması
            $closed = new JdbcTransport(['host' => '127.0.0.1', 'port' => 1, 'service' => 'FIDELIO', 'username' => 'proisv', 'password' => 'x'],
                new BridgeRuntime($rt->dir), 30, 5);
            try {
                $closed->info();
            } catch (BridgeException $e) {
                $this->assertSame('network', $e->key());
            }
        } finally {
            $listener->stop(0);
            @unlink($log);
        }
    }

    /** Canlı 28.12: JVM uyarısı cevap kanalına düşünce parti "beklenmeyen yanıt (json)" ile duruyordu. */
    public function test_jvm_warnings_do_not_reach_the_answer_channel_and_a_full_process_limit_is_named(): void
    {
        $dir = sys_get_temp_dir().'/rs-java-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $warning = '[0.017s][warning][os,thread] Failed to start thread "Unknown thread" - pthread_create failed (EAGAIN)';
        $fake = function (string $name, string $body) use ($dir): JdbcTransport {
            file_put_contents("$dir/$name", "#!/bin/sh\n".$body);
            chmod("$dir/$name", 0755);

            return new JdbcTransport(['url' => 'jdbc:h2:mem:warn', 'username' => 'sa', 'password' => self::SECRET],
                new BridgeRuntime(self::$build, "$dir/$name", [$this->h2()], true));
        };
        try {
            foreach (['stderr' => ["read x; echo '$warning' >&2; exit 1", 'no_threads'], 'stdout' => ["read x; echo '$warning'; sleep 1", 'no_threads'],
                'other' => ["read x; echo 'not json ".self::SECRET."'; sleep 1", 'protocol']] as $name => [$body, $key]) {
                try {
                    $fake($name, $body."\n")->info();
                    $this->fail('hata bekleniyordu: '.$name);
                } catch (BridgeException $e) {
                    $this->assertSame($key, $e->key(), $name.': '.$e->getMessage());
                    $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
                }
            }
            $this->assertStringContainsString('not json', $e->detail);
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
        // Gerçek JVM: kendi çıktısı olsa da (varsayılanı stdout) cevap kanalının ilk satırı JSON'dur
        $cmd = (new BridgeRuntime(self::$build))->command();
        array_splice($cmd, 1, 0, ['-XX:+PrintCommandLineFlags']);
        $p = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], "{\"op\":\"probe\"}\n");
        $line = fgets($pipes[1]);
        fclose($pipes[0]);
        $err = stream_get_contents($pipes[2]);
        proc_close($p);
        $this->assertSame('probe', json_decode((string) $line, true)['ok'] ?? null, (string) $line);
        $this->assertStringContainsString('-XX:', $err);
    }

    public function test_odbc_stays_an_option_and_the_jdbc_transport_is_the_default(): void
    {
        $this->assertInstanceOf(JdbcTransport::class, (new OdbcFidelioSource(['host' => 'x']))->transport());
        $this->assertInstanceOf(OdbcTransport::class, (new OdbcFidelioSource(['driver' => 'odbc', 'dsn' => 'FIDELIO']))->transport());
    }

    public function test_pinned_driver_checksums_match_the_install_script(): void
    {
        $script = (string) file_get_contents(base_path('scripts/fidelio-surucu.sh'));
        preg_match_all('/^[A-Z0-9]+="(ojdbc\d|orai18n)\|([\d.]+)\|[^|]+\|([0-9a-f]{64})"$/m', $script, $m, PREG_SET_ORDER);
        $pins = [];
        foreach ($m as [, $name, $version, $sha]) {
            $pins[$sha] = [$name, $version];
        }
        $this->assertSame(BridgeRuntime::JARS, $pins);
    }

    /**
     * Köprü JVM'i UTC'de başlar (-Duser.timezone=UTC): sürücü bağlanırken saat dilimi adını Oracle'a yollar, 19c'nin tanımadığı bir ad
     * ORA-01882 verir. Tarihler zaten UTC takvimle okunduğu için JVM'in saat dilimi değerleri değiştirmez: Berlin'de yaz saatine geçişin
     * olmayan saati (2024-03-31 02:30) bayraklı da bayraksız da aynen gelir.
     */
    public function test_bridge_runs_in_utc_and_dates_do_not_depend_on_the_jvm_time_zone(): void
    {
        $rt = $this->runtime();
        $this->assertContains('-Duser.timezone=UTC', $rt->command());
        $sql = 'SELECT CREATIONDATE, CAST(CREATIONDATE AS TIMESTAMP) T, DATE \'2024-10-27\' D FROM PROISV.PRO_ISV_PROFILEINFO WHERE ROWNUM <= 1';
        $want = ['CREATIONDATE' => '2024-03-31 02:30:00', 'T' => '2024-03-31 02:30:00', 'D' => '2024-10-27 00:00:00'];

        // Sunucu Java'yı başka saat dilimine ayarlamış olsa da (JAVA_TOOL_OPTIONS köprüye geçer) komut satırındaki UTC kazanır
        putenv('JAVA_TOOL_OPTIONS=-Duser.timezone=Europe/Berlin');
        try {
            $this->assertSame('UTC', ConnectionCheck::probe($rt)['tz'] ?? null);
            $t = $this->transport();
            $this->assertSame([$want], iterator_to_array($t->select($sql), false));
            $t->close();

            // Bayraksız (JVM Berlin'de, köprü elle başlatılır): okunan değerler yine aynı
            $cmd = array_values(array_filter($rt->command(), fn ($a) => $a !== '-Duser.timezone=UTC'));
            $in = implode("\n", array_map('json_encode', [['op' => 'probe'], ['op' => 'connect', 'user' => 'sa', 'password' => self::SECRET,
                'url' => 'jdbc:h2:mem:fbtz'.getmypid().";MODE=Oracle;INIT=RUNSCRIPT FROM '{$this->sqlFile}'", 'login_timeout' => 15],
                ['op' => 'query', 'sql' => $sql, 'timeout' => 30, 'fetch' => 10]]))."\n";
            $stdin = new InputStream;   // stdin açık kalmalı: kapanınca köprü hemen çıkar
            $p = new Process($cmd, null, $rt->env(), $stdin, 60);
            $p->start();
            $stdin->write($in);
            $until = microtime(true) + 30;
            while ($p->isRunning() && ! str_contains($p->getOutput(), '"end"') && ! str_contains($p->getOutput(), '"error"') && microtime(true) < $until) {
                usleep(50_000);
            }
            $stdin->close();
            $p->wait();
            $lines = array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", $p->getOutput()))));
            $this->assertSame('Europe/Berlin', $lines[0]['tz'] ?? null, $p->getOutput().$p->getErrorOutput());
            $this->assertSame('connected', $lines[1]['ok'] ?? null, $p->getOutput());
            $this->assertSame([array_keys($want), array_values($want)], [$lines[2]['cols'], $lines[3]]);
        } finally {
            putenv('JAVA_TOOL_OPTIONS');
        }
    }

    /** scripts/fidelio-surucu.sh --derle (scripts/guncelle.sh çağırır): indirmez; sürücü yoksa atlar, kaynak değişince yeniden derler. */
    public function test_update_mode_of_the_install_script_recompiles_only_when_the_source_changed(): void
    {
        $jars = BridgeRuntime::fromConfig()->jars();
        if ($jars === [] || (new BridgeRuntime('/nonexistent'))->java() === null) {
            $this->markTestSkipped('Oracle sürücüsü kurulu değil: bash scripts/fidelio-surucu.sh');
        }
        $proj = sys_get_temp_dir().'/fbt-derle-'.getmypid();
        @mkdir($proj.'/scripts', 0777, true);
        @mkdir($proj.'/resources/fidelio', 0777, true);
        copy(base_path('scripts/fidelio-surucu.sh'), $proj.'/scripts/fidelio-surucu.sh');
        copy(base_path(BridgeRuntime::SOURCE), $proj.'/'.BridgeRuntime::SOURCE);
        $run = function () use ($proj): array {
            $p = new Process(['bash', 'scripts/fidelio-surucu.sh', '--derle'], $proj, ['FIDELIO_ALLOW_ROOT' => '1', 'PMS_FIDELIO_DRIVER_DIR' => '', 'PATH' => getenv('PATH')]);
            $p->setTimeout(120)->run();

            return [$p->getExitCode(), $p->getOutput().$p->getErrorOutput()];
        };
        try {
            // Sürücü kurulu değil: hiçbir şey yapmaz, klasör açmaz, hata vermez
            [$code, $out] = $run();
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('kurulu değil', $out);
            $this->assertDirectoryDoesNotExist($proj.'/storage/app/fidelio');

            @mkdir($proj.'/storage/app/fidelio/lib', 0777, true);
            foreach ($jars as $jar) {
                copy($jar, $proj.'/storage/app/fidelio/lib/'.basename($jar));
            }
            [$code, $out] = $run();
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('köprü: derlendi', $out);
            $this->assertStringContainsString('"tz":"UTC"', $out);
            $this->assertStringNotContainsString('indirildi', $out);
            $class = $proj.'/storage/app/fidelio/bridge/FidelioBridge.class';
            $this->assertSame(hash_file('sha256', $proj.'/'.BridgeRuntime::SOURCE), trim((string) file_get_contents(dirname($class).'/source.sha256')));
            $inode = fileinode($class);

            [$code, $out] = $run();   // kaynak aynı: derlenmez
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('yeniden derlenmedi', $out);
            clearstatcache();
            $this->assertSame($inode, fileinode($class));

            file_put_contents($proj.'/'.BridgeRuntime::SOURCE, "\n// değişti\n", FILE_APPEND);   // kaynak değişti: yeniden derlenir
            [$code, $out] = $run();
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('köprü: derlendi', $out);
            $this->assertSame(hash_file('sha256', $proj.'/'.BridgeRuntime::SOURCE), trim((string) file_get_contents(dirname($class).'/source.sha256')));
        } finally {
            exec('rm -rf '.escapeshellarg($proj));
        }
    }
}
