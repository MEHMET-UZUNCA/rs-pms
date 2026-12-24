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
        // git pull, NEW_SCRIPT verilmişse betiği git gibi değiştirir (yeni dosya, yeni inode): çalışan betik altından değişir
        $this->bin('git', "echo \"git \$*\" >> {$log}\ncase \"\$*\" in *reflog*) [ -n \"\${FAKE_PULLED:-}\" ] && echo \"HEAD@{\$FAKE_PULLED}\" ;;"
            ." pull*) [ -n \"\${NEW_SCRIPT:-}\" ] && cp \"\$NEW_SCRIPT\" scripts/.g.tmp && mv scripts/.g.tmp scripts/guncelle.sh ;; esac\nexit 0\n");
        foreach (['composer', 'pkill'] as $tool) {
            // HUP_AT_COMPOSER: SSH koptu (betiğe SIGHUP); betik sürmeli
            $this->bin($tool, "echo \"{$tool} \$*\" >> {$log}\n".($tool === 'composer' ? "[ -n \"\${HUP_AT_COMPOSER:-}\" ] && kill -HUP \$PPID\n" : '')."exit 0\n");
        }
        $this->bin('npm', "echo \"npm \$*\" >> {$log}\ncase \"\$*\" in *build*) echo \"threads \${TOKIO_WORKER_THREADS:-} \${RAYON_NUM_THREADS:-}\" >> {$log}; [ -n \"\${FAIL_ONCE:-}\" ] && [ ! -e \"\$FAIL_ONCE\" ] && { touch \"\$FAIL_ONCE\"; exit 134; }; [ -n \"\${FAIL_BUILD:-}\" ] && { echo 'vite: Resource temporarily unavailable' >&2; exit 1; } ;; esac\nexit 0\n");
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
        foreach ($env + ['GUNCELLE_BEKLE' => '0'] as $k => $v) {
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

    /** @return list<string> proje kopyasındaki güncelleme günlükleri */
    private function logs(): array
    {
        return glob("{$this->base}/proj/storage/logs/guncelleme-*.log") ?: [];
    }

    /**
     * Canlı: güncelleme göçten sonraki bir adımda yarıda kaldı, çıktı yoktu, site bakımda kaldı. Çıktı günlüğe de yazılır (gizli değer
     * yazılmaz); yarıda kalınca en sonda kutu içinde duran adım, sitenin durumu ve yapılacak komut.
     */
    public function test_output_goes_to_a_log_and_a_failure_names_the_step_the_site_state_and_the_command(): void
    {
        file_put_contents("{$this->base}/proj/.env", "DB_PASSWORD=cok-gizli-parola\nAPP_KEY=base64:gizli\n");
        [$code, $out, $log] = $this->script([], ['FAIL_BUILD' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertNotContains('php artisan up', $log, 'göçten sonra: bakımda kalır');
        $box = substr($out, (int) strrpos($out, 'GÜNCELLEME YARIDA KALDI'));
        $this->assertStringContainsString('Duran adım : Ekranlar', $box);
        $this->assertStringContainsString('npm run build', $box);
        $this->assertStringContainsString('BAKIM MODUNDA (503)', $box);
        $this->assertStringContainsString('bash scripts/guncelle.sh', $box);
        $this->assertStringEndsWith('########################################################################', trim($out), 'kutu en sonda');
        $this->assertCount(1, $this->logs());
        $file = file_get_contents($this->logs()[0]);
        $this->assertStringContainsString('== Veritabanı', $file);
        $this->assertStringContainsString('vite: Resource temporarily unavailable', $file);
        $this->assertStringContainsString('Duran adım : Ekranlar', $file);
        $this->assertStringNotContainsString('cok-gizli-parola', $file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->logs()[0])), -4));

        // Göçten önce (paketler): veritabanı değişmedi, site yeniden açılır ve kutu bunu söyler
        $this->bin('composer', "exit 1\n");
        [$code, $out, $log] = $this->script();
        $this->assertNotSame(0, $code);
        $this->assertSame('php artisan up', end($log));
        $this->assertStringContainsString('Duran adım : PHP paketleri', $out);
        $this->assertStringContainsString('AÇILDI — veritabanı değişmedi', $out);

        // Başarılı güncelleme günlüğün yolunu yazar
        $this->bin('composer', "exit 0\n");
        [$code, $out] = $this->script();
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/== Tamam: .* günlük: storage\/logs\/guncelleme-\d{8}-\d{6}\.log/', $out);
    }

    /** git pull betiği değiştirir: pull sonrası adımlar çekilen (yeni) betikten çalışır; aynı günlük, aynı başlangıç anı. */
    public function test_steps_after_git_pull_run_from_the_pulled_script(): void
    {
        $new = "{$this->base}/yeni.sh";
        file_put_contents($new, str_replace('step "PHP paketleri"', 'echo YENI-BETIK-ADIMI; step "PHP paketleri"', file_get_contents(base_path('scripts/guncelle.sh'))));
        [$code, $out, $log] = $this->script([], ['NEW_SCRIPT' => $new]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('YENI-BETIK-ADIMI', $out);
        $this->assertSame(1, substr_count(implode("\n", $log), 'php artisan pms:backup'), 'yedek ve bakım modu bir kez');
        $this->assertSame(1, substr_count(implode("\n", $log), 'php artisan down'));
        $this->assertCount(1, $this->logs());
        $this->assertStringContainsString('YENI-BETIK-ADIMI', file_get_contents($this->logs()[0]));
    }

    /**
     * Bu sürüme eski betikle güncellenirken (canlıdaki ilk güncelleme): git pull dosyayı yeni inode'la değiştirir, çalışan eski betik
     * kendi içeriğini sürdürür; yarıda kalmaz, site açılır.
     */
    public function test_update_started_by_the_previous_script_completes_when_the_pull_replaces_it(): void
    {
        $old = (string) shell_exec('cd '.escapeshellarg(base_path()).' && git show b3231269:scripts/guncelle.sh 2>/dev/null');
        if ($old === '') {
            $this->markTestSkipped('eski betik git geçmişinde yok');
        }
        file_put_contents("{$this->base}/proj/scripts/guncelle.sh", $old);
        [$code, $out, $log] = $this->script([], ['NEW_SCRIPT' => base_path('scripts/guncelle.sh')]);
        $this->assertSame(0, $code, $out);
        $this->assertSame('php artisan up', $log[array_key_last(array_filter($log, fn ($l) => str_starts_with($l, 'php artisan up')))]);
        $this->assertContains('php artisan migrate --force', $log);
        $this->assertSame(file_get_contents(base_path('scripts/guncelle.sh')), file_get_contents("{$this->base}/proj/scripts/guncelle.sh"));
    }

    /** SSH bağlantısı koparsa (SIGHUP) güncelleme yarıda kalmaz; günlük sürer. */
    public function test_hangup_does_not_stop_the_update(): void
    {
        [$code, $out, $log] = $this->script([], ['HUP_AT_COMPOSER' => '1']);
        $this->assertSame(0, $code, $out);
        $this->assertGreaterThan(array_search('composer install --no-dev --optimize-autoloader --no-interaction', $log), array_search('php artisan up', $log));
        $this->assertStringContainsString('== Tamam', file_get_contents($this->logs()[0]));
    }

    /** Canlı 24.12.2026: iş parçacığı sınırında derleme 134 ile düştü, ikinci çalıştırmada geçti. Az iş parçacığı, önce işçiler durur, yeniden denenir. */
    public function test_build_runs_with_few_threads_after_stopping_workers_and_is_retried(): void
    {
        [$code, $out, $log] = $this->script([], ['FAIL_ONCE' => "{$this->base}/once"]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1. deneme', $out);
        $this->assertCount(2, array_keys($log, 'npm run build', true));
        $this->assertContains('threads 1 1', $log);
        $worker = array_values(array_filter(array_keys($log), fn ($i) => str_starts_with($log[$i], 'pkill') && str_contains($log[$i], 'queue:work')))[0];
        $this->assertLessThan(array_search('npm run build', $log, true), $worker);
        $this->assertContains('php artisan up', $log);

        [$code, $out, $log] = $this->script([], ['FAIL_BUILD' => '1']);
        $this->assertNotSame(0, $code);
        $this->assertCount(3, array_keys($log, 'npm run build', true));
        $this->assertStringContainsString('İşlem sınırı', $out);
    }
}
