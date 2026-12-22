<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * scripts/guncelle.sh: sahte php / git / composer / npm / id ile (hiçbir şey kurulmaz, sunucuya dokunulmaz) proje kopyasında çalıştırılır;
 * çağrılan her komut günlüğe yazılır.
 */
class UpdateScriptTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/rspms-update-'.uniqid();
        mkdir("{$this->base}/proj/scripts", 0777, true);
        mkdir("{$this->base}/bin");
        copy(base_path('scripts/guncelle.sh'), "{$this->base}/proj/scripts/guncelle.sh");
        $log = "{$this->base}/log";
        $this->bin('id', "[ \"\$1\" = -u ] && echo 1000 || /usr/bin/id \"\$@\"\n");
        $this->bin('php', "[ \"\$1\" = -r ] && { echo 'production|0'; exit 0; }\necho \"php \$*\" >> {$log}\n"
            ."case \"\$*\" in *pms:backup*) [ -n \"\${FAIL_BACKUP:-}\" ] && exit 1 ;; *' migrate '*|*' migrate') [ -n \"\${FAIL_MIGRATE:-}\" ] && exit 1 ;; esac\nexit 0\n");
        foreach (['git', 'composer', 'npm', 'pkill'] as $tool) {
            $this->bin($tool, "echo \"{$tool} \$*\" >> {$log}\nexit 0\n");
        }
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

    /** @return array{0: int, 1: string, 2: list<string>} çıkış kodu, çıktı, günlük satırları */
    private function script(array $args = [], array $env = []): array
    {
        @unlink("{$this->base}/log");
        $vars = '';
        foreach ($env as $k => $v) {
            $vars .= $k.'='.escapeshellarg($v).' ';
        }
        exec('cd '.escapeshellarg("{$this->base}/proj").' && '.$vars.'PATH='.escapeshellarg("{$this->base}/bin:".getenv('PATH'))
            .' bash scripts/guncelle.sh '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $out, $code);

        return [$code, implode("\n", $out), file("{$this->base}/log", FILE_IGNORE_NEW_LINES) ?: []];
    }

    /** Denetim 10: yedek alınamazsa güncelleme başlamaz (site açık, kod / veritabanı aynı); --yedeksiz ile bilerek devam edilir. */
    public function test_failed_backup_stops_the_update_unless_overridden(): void
    {
        [$code, $out, $log] = $this->script([], ['FAIL_BACKUP' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('--yedeksiz', $out);
        $this->assertSame(['php artisan pms:backup'], $log);   // bakım modu, pull, göç yok

        [$code, $out, $log] = $this->script(['--yedeksiz'], ['FAIL_BACKUP' => '1']);
        $this->assertSame(0, $code, $out);
        $this->assertContains('php artisan migrate --force', $log);
        $this->assertGreaterThan(array_search('php artisan migrate --force', $log), array_search('php artisan up', $log));
    }

    /** Denetim 10: göç başladıktan sonra hata olursa site yarım şemayla açılmaz, bakımda kalır. */
    public function test_failed_migration_keeps_maintenance_mode(): void
    {
        [$code, $out, $log] = $this->script([], ['FAIL_MIGRATE' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertContains('php artisan down --retry=30', $log);
        $this->assertSame('php artisan migrate --force', end($log));   // ardından "up" yok
        $this->assertStringContainsString('BAKIM MODUNDA', $out);
    }
}
