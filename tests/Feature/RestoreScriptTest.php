<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * scripts/geri-yukle.sh: sahte mariadb / php / id ile (gerçek veritabanına dokunmaz) proje kopyasında çalıştırılır;
 * istemciye giden her komut günlüğe yazılır.
 */
class RestoreScriptTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/rspms-restore-'.uniqid();
        mkdir("{$this->base}/proj/scripts", 0777, true);
        mkdir("{$this->base}/bin");
        copy(base_path('scripts/geri-yukle.sh'), "{$this->base}/proj/scripts/geri-yukle.sh");
        file_put_contents("{$this->base}/proj/.env", "DB_CONNECTION=mariadb\nDB_DATABASE=rs_canli\nDB_USERNAME=u\nDB_PASSWORD=p\n");
        $log = "{$this->base}/log";
        $this->bin('id', "[ \"\$1\" = -u ] && echo 1000 || /usr/bin/id \"\$@\"\n");
        $this->bin('mariadb', "echo \"mariadb \$*\" >> {$log}\ncase \"\$*\" in *information_schema*BASE*) echo '`pms_reservations`' ;; *information_schema*) echo NULL ;; esac\n"
            ."[ -t 0 ] || { [ \"\$#\" -eq 2 ] && cat > /dev/null && echo 'mariadb <döküm yüklendi>' >> {$log}; }\nexit 0\n");
        // pms:backup çalışırken cron'un Simphony kilidi boş mu (cron dinleyiciyi başlatabilir mi)?
        $this->bin('php', "echo \"php \$*\" >> {$log}\ncase \"\$*\" in *pms:backup*) flock -n {$this->base}/.simphony.lock true && echo 'kilit serbest' >> {$log} || echo 'kilit tutuluyor' >> {$log} ;; esac\nexit 0\n");
        $this->bin('pkill', "echo \"pkill \$*\" >> {$log}\nexit 1\n");
        $this->bin('pgrep', "exit 1\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->base));
        parent::tearDown();
    }

    private function bin(string $name, string $body): void
    {
        file_put_contents("{$this->base}/bin/{$name}", "#!/bin/bash\n".$body);
        chmod("{$this->base}/bin/{$name}", 0755);
    }

    private function dump(string $tail, string $head = "-- MariaDB dump\n"): string
    {
        $file = "{$this->base}/dump.sql.gz";
        file_put_contents($file, gzencode($head."CREATE TABLE pms_reservations (id int);\nINSERT INTO pms_reservations VALUES (1);\n".$tail));

        return $file;
    }

    /** @return array{0: int, 1: string, 2: string} çıkış kodu, çıktı, istemci günlüğü */
    private function script(array $args): array
    {
        $cmd = 'cd '.escapeshellarg("{$this->base}/proj").' && PATH='.escapeshellarg("{$this->base}/bin:".getenv('PATH')).' HOME='.escapeshellarg($this->base)
            .' bash scripts/geri-yukle.sh '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1';
        exec($cmd, $out, $code);

        return [$code, implode("\n", $out), (string) @file_get_contents("{$this->base}/log")];
    }

    /** Denetim 1: yarıda kesilmiş döküm (geçerli gzip ama "-- Dump completed" yok) hiçbir tablo silinmeden reddedilir. */
    public function test_truncated_dump_is_refused_before_anything_is_dropped(): void
    {
        [$code, $out, $log] = $this->script(['--db', $this->dump("INSERT INTO pms_reservations VALUES (2);\n"), '--hedef-db', 'rs_deneme']);
        $this->assertNotSame(0, $code, $out);
        $this->assertStringContainsString('tamamlanmamış', $out);
        $this->assertStringNotContainsString('DROP', $log);
        $this->assertStringNotContainsString('döküm yüklendi', $log);

        [$code, $out, $log] = $this->script(['--db', $this->dump("-- Dump completed on 2026-12-22  4:15:01\n"), '--hedef-db', 'rs_deneme']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `pms_reservations`', $log);
        $this->assertStringContainsString('döküm yüklendi', $log);
    }

    /**
     * Sunucunun my.cnf'i yorumları kapatmışsa (skip-comments) dökümde "-- Dump completed" olmaz: geçerli yedek reddedilmez. Son satırı oturum
     * ayarını geri alan SET ise kabul edilir; --compact dökümde yalnız --sonu-denetlenmeden ile.
     */
    public function test_dump_without_comments_is_not_refused(): void
    {
        $end = "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;\n\n";
        [$code, $out, $log] = $this->script(['--db', $this->dump($end, "/*!40101 SET NAMES utf8mb4 */;\n"), '--hedef-db', 'rs_deneme']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('yorumsuz döküm', $out);
        $this->assertStringContainsString('döküm yüklendi', $log);

        @unlink("{$this->base}/log");
        $compact = $this->dump("INSERT INTO pms_reservations VALUES (2);\n", '');
        [$code, $out, $log] = $this->script(['--db', $compact, '--hedef-db', 'rs_deneme']);
        $this->assertNotSame(0, $code, $out);
        $this->assertStringContainsString('--sonu-denetlenmeden', $out);
        $this->assertStringNotContainsString('DROP', $log);
        [$code, $out, $log] = $this->script(['--db', $compact, '--hedef-db', 'rs_deneme', '--sonu-denetlenmeden']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('döküm yüklendi', $log);
    }

    /** Denetim 11: canlı geri yüklemede servisler güvenlik yedeğinden ÖNCE durur, cron kilitleri yükleme boyunca tutulur, sonunda bırakılır. */
    public function test_live_restore_stops_services_and_holds_cron_locks(): void
    {
        [$code, $out, $log] = $this->script(['--db', $this->dump("-- Dump completed on 2026-12-22  4:15:01\n"), '--canli', '--evet']);
        $this->assertSame(0, $code, $out."\n".$log);
        $at = fn (string $needle) => strpos($log, $needle);
        $this->assertNotFalse($at('pkill -u 1000 -f pms:simphony-listen'));
        $this->assertNotFalse($at('pkill -u 1000 -f queue:work'));
        $this->assertLessThan($at('php artisan pms:backup --files'), $at('pkill -u 1000 -f pms:simphony-listen'));
        $this->assertLessThan($at('DROP TABLE'), $at('php artisan pms:backup --files'));
        $this->assertStringContainsString('kilit tutuluyor', $log);
        $this->assertStringNotContainsString('kilit serbest', $log);
        exec('flock -n '.escapeshellarg("{$this->base}/.simphony.lock").' true', $o, $free);
        $this->assertSame(0, $free);   // betik bitince cron yeniden başlatabilir
    }
}
