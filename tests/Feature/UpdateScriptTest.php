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
        $this->bin('git', "echo \"git \$*\" >> {$log}\ncase \"\$*\" in *reflog*) [ -n \"\${FAKE_PULLED:-}\" ] && echo \"HEAD@{\$FAKE_PULLED}\" ;; esac\nexit 0\n");
        foreach (['composer', 'npm', 'pkill'] as $tool) {
            $this->bin($tool, "echo \"{$tool} \$*\" >> {$log}\nexit 0\n");
        }
        // Sahte sürücü betiği (gerçeği FidelioBridgeTest'te): çağrıyı günlüğe yazar, FAIL_BRIDGE ile düşer
        file_put_contents("{$this->base}/proj/scripts/fidelio-surucu.sh", "echo \"fidelio-surucu \$*\" >> {$log}\n[ -n \"\${FAIL_BRIDGE:-}\" ] && exit 1\nexit 0\n");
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

    /**
     * Denetim 9: saat dilimi kesimi eski dinleyiciler durduktan sonra, site açılmadan kaydedilir. Canlıda (yapılandırma önbellekli) elle
     * "git pull" yapılmış olsa da kesim betiğin o anıdır; önbellek yoksa ve kod betikten önce çekildiyse kodun çekildiği an.
     */
    public function test_cutover_is_recorded_after_old_writers_stop_and_before_the_site_opens(): void
    {
        mkdir("{$this->base}/proj/bootstrap/cache", 0777, true);
        file_put_contents("{$this->base}/proj/bootstrap/cache/config.php", '<?php return [];');
        $pulled = (string) (time() - 3600);   // bir saat önce elle git pull
        [$code, $out, $log] = $this->script([], ['FAKE_PULLED' => $pulled]);
        $this->assertSame(0, $code, $out);
        $record = array_values(array_filter($log, fn ($l) => str_contains($l, '--record-cutover')));
        $this->assertCount(1, $record);
        $at = array_search($record[0], $log);
        $this->assertGreaterThan(max(array_keys(array_filter($log, fn ($l) => str_starts_with($l, 'pkill ')))), $at);
        $this->assertLessThan(array_search('php artisan up', $log), $at);
        $this->assertMatchesRegularExpression('/--record-cutover='.gmdate('Y-m-d').' \d\d:\d\d:\d\d --since=/', $record[0]);
        $this->assertStringNotContainsString(gmdate('Y-m-d H:i', (int) $pulled), $record[0]);   // önbellekli: çekildiği an değil

        unlink("{$this->base}/proj/bootstrap/cache/config.php");   // önbelleksiz: yeni kod çekildiğinden beri yerel yazıyor
        [$code, $out, $log] = $this->script([], ['FAKE_PULLED' => $pulled]);
        $this->assertSame(0, $code, $out);
        $this->assertNotEmpty(array_filter($log, fn ($l) => str_contains($l, '--record-cutover='.gmdate('Y-m-d H:i:s', (int) $pulled))));
    }

    /** Fidelio köprüsü her güncellemede (kuruluysa, kaynak değiştiyse) yeniden derlenir; derlenemezse güncelleme sürer, uyarı verilir. */
    public function test_bridge_is_recompiled_after_the_build_and_a_failure_only_warns(): void
    {
        [$code, $out, $log] = $this->script();
        $this->assertSame(0, $code, $out);
        $at = array_search('fidelio-surucu --derle', $log);
        $this->assertNotFalse($at);
        $this->assertGreaterThan(array_search('php artisan migrate --force', $log), $at);
        $this->assertLessThan(array_search('php artisan optimize', $log), $at);
        $this->assertStringNotContainsString('UYARI: Fidelio', $out);

        [$code, $out, $log] = $this->script([], ['FAIL_BRIDGE' => '1']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('UYARI: Fidelio köprüsü derlenemedi', $out);
        $this->assertGreaterThan(array_search('fidelio-surucu --derle', $log), array_search('php artisan up', $log));
        $this->assertStringNotContainsString('BAKIM', $out);
    }
}
