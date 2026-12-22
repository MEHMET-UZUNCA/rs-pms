<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * scripts/sifirla.sh: sahte php / pkill / pgrep / id ile proje kopyasında çalıştırılır (gerçek veritabanına dokunmaz); çağrılan her
 * artisan komutu günlüğe yazılır. pms:real-records: RealRecordsTest.
 */
class ResetScriptTest extends TestCase
{
    private string $base;

    private const ADMIN = ['--yonetici', 'MU', '--ad', 'M.U', '--eposta', 'mu@example.com'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/rspms-reset-'.uniqid();
        mkdir("{$this->base}/proj/scripts", 0777, true);
        mkdir("{$this->base}/bin");
        copy(base_path('scripts/sifirla.sh'), "{$this->base}/proj/scripts/sifirla.sh");
        file_put_contents("{$this->base}/proj/.env", "APP_KEY=base64:korunur\nDB_CONNECTION=mariadb\n");
        $log = "{$this->base}/log";
        $this->bin('id', "[ \"\$1\" = -u ] && echo \"\${FAKE_UID:-1000}\" || /usr/bin/id \"\$@\"\n");
        $this->bin('php', "echo \"php \$*\" >> {$log}\n"
            ."case \"\$*\" in\n"
            ."  *pms:real-records*) if [ -n \"\${REAL:-}\" ]; then echo 'Rezervasyon      12'; echo 'Gerçek kayıt VAR (12).'; exit 2; fi; echo 'Gerçek kayıt yok.'; exit 0 ;;\n"
            ."  *pms:backup*) flock -n {$this->base}/.simphony.lock true && echo 'kilit serbest' >> {$log} || echo 'kilit tutuluyor' >> {$log}\n"
            ."     [ -n \"\${FAIL_BACKUP:-}\" ] && { echo 'mysqldump: hata'; exit 1; }\n"
            ."     echo 'Yedek: /yedek/rs-pms_mysql_1.sql.gz (1 KB)'; echo 'Dosya yedeği: /yedek/rs-pms_files_1.tar.gz (1 KB)' ;;\n"
            ."  *' migrate '*|*' migrate') [ -n \"\${FAIL_MIGRATE:-}\" ] && exit 1 ;;\n"
            ."  *pms:create-user*) [ -n \"\${FAIL_USER:-}\" ] && exit 1 ;;\n"
            ."esac\nexit 0\n");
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

    /** @return array{0: int, 1: string, 2: list<string>} çıkış kodu, çıktı, günlük */
    private function script(array $args, string $input = '', array $env = []): array
    {
        @unlink("{$this->base}/log");
        $vars = '';
        foreach ($env as $k => $v) {
            $vars .= $k.'='.escapeshellarg($v).' ';
        }
        exec('cd '.escapeshellarg("{$this->base}/proj").' && printf %s '.escapeshellarg($input).' | '.$vars.'HOME='.escapeshellarg($this->base)
            .' PATH='.escapeshellarg("{$this->base}/bin:".getenv('PATH')).' bash scripts/sifirla.sh '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $out, $code);

        return [$code, implode("\n", $out), @file("{$this->base}/log", FILE_IGNORE_NEW_LINES) ?: []];
    }

    private function changed(array $log): bool
    {
        return (bool) array_filter($log, fn ($l) => preg_match('/db:wipe|migrate|db:seed|pms:create-user|artisan down/', $l));
    }

    /** Gerçek kayıt varken sayılar gösterilir; "KAYITLARI SIL" yazılmadan (ya da --evet ile) hiçbir şey değişmez. */
    public function test_real_records_stop_until_explicitly_confirmed(): void
    {
        foreach ([['', []], ["SIFIRLA\n", []], ["evet\n", ['--evet']]] as [$input, $extra]) {
            [$code, $out, $log] = $this->script([...self::ADMIN, ...$extra], $input, ['REAL' => '1']);
            $this->assertNotSame(0, $code);
            $this->assertStringContainsString('Rezervasyon      12', $out);
            $this->assertStringContainsString('GERÇEK KAYITLARI', $out);
            $this->assertFalse($this->changed($log), implode("\n", $log));
        }

        [$code, $out, $log] = $this->script(self::ADMIN, "KAYITLARI SIL\n", ['REAL' => '1']);
        $this->assertSame(0, $code, $out);
        $this->assertContains('php artisan db:wipe --force --drop-views', $log);
    }

    /** Kayıt yoksa: onay, bakım, servisler durur ve kilit tutulurken yedek, boşaltma, göç, tanımlar, yönetici, önbellek, açılış (sırayla). */
    public function test_empty_database_is_reset_in_order_and_keeps_env(): void
    {
        [$code, , $log] = $this->script(self::ADMIN, "hayir\n");
        $this->assertNotSame(0, $code);
        $this->assertFalse($this->changed($log));

        [$code, $out, $log] = $this->script(self::ADMIN, "SIFIRLA\n");
        $this->assertSame(0, $code, $out);
        $steps = array_values(array_filter($log, fn ($l) => ! str_starts_with($l, 'pkill ')));
        $this->assertSame([
            'php artisan pms:real-records',
            'php artisan down --retry=60',
            'php artisan pms:backup --files',
            'kilit tutuluyor',
            'php artisan db:wipe --force --drop-views',
            'php artisan migrate --force',
            'php artisan db:seed --class=RocksHotelReferenceSeeder --force',
            'php artisan pms:create-user MU M.U mu@example.com --role=admin',
            'php artisan optimize:clear',
            'php artisan optimize',
            'php artisan up',
        ], $steps);
        $this->assertNotEmpty(array_filter($log, fn ($l) => str_contains($l, 'pms:simphony-listen')));   // servisler durduruldu
        $this->assertStringContainsString('/yedek/rs-pms_mysql_1.sql.gz', $out);
        $this->assertSame("APP_KEY=base64:korunur\nDB_CONNECTION=mariadb\n", file_get_contents("{$this->base}/proj/.env"));

        [$code, , $log] = $this->script([...self::ADMIN, '--evet']);   // kayıt yoksa --evet onay sormaz
        $this->assertSame(0, $code);
        $this->assertContains('php artisan db:wipe --force --drop-views', $log);
    }

    /** Yedek alınamazsa veritabanına dokunulmaz, site açılır. */
    public function test_failed_backup_leaves_the_database_untouched(): void
    {
        [$code, $out, $log] = $this->script([...self::ADMIN, '--evet'], '', ['FAIL_BACKUP' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('yedek alınamadı', $out);
        $this->assertEmpty(array_filter($log, fn ($l) => preg_match('/db:wipe|migrate|db:seed/', $l)));
        $this->assertSame('php artisan up', end($log));
    }

    /** Boşaltmadan sonra hata: site bakımda kalır, geri yükleme komutu az önceki yedekle gösterilir. */
    public function test_failure_after_wipe_keeps_maintenance_and_names_the_backup(): void
    {
        [$code, $out, $log] = $this->script([...self::ADMIN, '--evet'], '', ['FAIL_MIGRATE' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertSame('php artisan migrate --force', end($log));   // ardından "up" yok
        $this->assertStringContainsString('BAKIM MODUNDA', $out);
        $this->assertStringContainsString('geri-yukle.sh --canli --db /yedek/rs-pms_mysql_1.sql.gz --dosyalar /yedek/rs-pms_files_1.tar.gz', $out);
    }

    public function test_requires_admin_and_refuses_root(): void
    {
        [$code, $out, $log] = $this->script(['--evet']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--yonetici', $out);
        $this->assertSame([], $log);

        [$code, $out, $log] = $this->script([...self::ADMIN, '--evet'], '', ['FAKE_UID' => '0']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Root', $out);
        $this->assertSame([], $log);
    }
}
