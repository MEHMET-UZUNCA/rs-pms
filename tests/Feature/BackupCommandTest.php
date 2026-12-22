<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackupCommandTest extends TestCase
{
    public function test_backup_writes_gzip_copies_and_prunes(): void
    {
        $base = sys_get_temp_dir().'/rspms-backup-test-'.uniqid();
        mkdir($base);
        $db = "{$base}/db.sqlite";
        $pdo = new \PDO("sqlite:{$db}");
        $pdo->exec('CREATE TABLE t (x TEXT); INSERT INTO t VALUES ("rocks")');
        config(['database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '']]);
        // config/backup.php üzerinden (canlıda config:cache varken env() boş döner)
        config(['backup.path' => "{$base}/out", 'backup.copy_path' => "{$base}/copy"]);
        mkdir("{$base}/out");
        touch("{$base}/out/rs-pms_old.sql.gz", strtotime('-40 days'));

        $this->assertSame(0, Artisan::call('pms:backup', ['--connection' => 'backup_test', '--keep' => 30]));
        $files = glob("{$base}/out/rs-pms_backup_test_*.sqlite.gz");
        $this->assertCount(1, $files);
        $this->assertStringContainsString('rocks', gzdecode(file_get_contents($files[0])));
        $this->assertCount(1, $copies = glob("{$base}/copy/rs-pms_backup_test_*.sqlite.gz"));
        // Düşük (b) güvenlik: ana dosya ve ikinci kopya yalnız sahip ve grup okur (0640)
        $this->assertSame('0640', substr(sprintf('%o', fileperms($files[0])), -4));
        $this->assertSame('0640', substr(sprintf('%o', fileperms($copies[0])), -4));
        $this->assertFileDoesNotExist("{$base}/out/rs-pms_old.sql.gz");   // 30 günden eski silindi

        array_map('unlink', array_merge(glob("{$base}/*/*"), [$db]));
    }

    /**
     * Denetim 19: ikinci kopyadaki eski yedekler de BACKUP_KEEP_DAYS'e göre silinir (disk dolmaz); kopya alınamazsa komut başarısız döner
     * (yerel yedek kalır); zamanlanmış yedek --keep ile otelin ayarını ezmez.
     */
    public function test_copy_is_pruned_and_a_failed_copy_fails_the_backup(): void
    {
        $base = sys_get_temp_dir().'/rspms-backup-test-'.uniqid();
        mkdir($base);
        $db = "{$base}/db.sqlite";
        (new \PDO("sqlite:{$db}"))->exec('CREATE TABLE t (x TEXT)');
        config(['database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => ''],
            'backup.path' => "{$base}/out", 'backup.copy_path' => "{$base}/copy", 'backup.keep_days' => 7]);
        mkdir("{$base}/copy");
        touch("{$base}/copy/rs-pms_old.sql.gz", strtotime('-10 days'));
        touch("{$base}/copy/rs-pms_recent.sql.gz", strtotime('-3 days'));
        touch("{$base}/copy/baska-dosya.txt", strtotime('-10 days'));

        $this->assertSame(0, Artisan::call('pms:backup', ['--connection' => 'backup_test']));
        $this->assertFileDoesNotExist("{$base}/copy/rs-pms_old.sql.gz");
        $this->assertFileExists("{$base}/copy/rs-pms_recent.sql.gz");
        $this->assertFileExists("{$base}/copy/baska-dosya.txt");   // yalnız yedek dosyaları

        // Kopya yeri yazılamıyor (ağ paylaşımı bağlı değil ve yolun yerinde dosya var): başarısız, yerel yedek durur
        $this->travel(2)->seconds();   // yeni yedek adı (saniyeli zaman damgası)
        file_put_contents("{$base}/engel", 'x');
        config(['backup.copy_path' => "{$base}/engel/copy"]);
        $this->assertSame(1, Artisan::call('pms:backup', ['--connection' => 'backup_test']));
        $this->assertStringContainsString('Kopya', Artisan::output());
        $this->assertCount(2, glob("{$base}/out/rs-pms_backup_test_*.sqlite.gz"));

        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'pms:backup')) {
                $this->assertStringNotContainsString('--keep', (string) $event->command);
            }
        }
        File::deleteDirectory($base);
    }

    /** Ops: --files ekleri / taramaları (storage/app/private) tar.gz olarak yanına koyar, geçici klasör dışarıda kalır. */
    public function test_backup_with_files_archives_private_storage(): void
    {
        $base = sys_get_temp_dir().'/rspms-backup-files-'.uniqid();
        mkdir("{$base}/storage/app/private/attachments/1", 0777, true);
        mkdir("{$base}/storage/app/private/tmp", 0777, true);
        file_put_contents("{$base}/storage/app/private/attachments/1/pasaport.pdf", 'PDF');
        file_put_contents("{$base}/storage/app/private/tmp/gecici.txt", 'x');
        $db = "{$base}/db.sqlite";
        (new \PDO("sqlite:{$db}"))->exec('CREATE TABLE t (x TEXT)');
        config(['database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '']]);
        $storage = $this->app->storagePath();
        $this->app->useStoragePath("{$base}/storage");
        config(['backup.path' => "{$base}/out", 'backup.copy_path' => "{$base}/copy"]);
        try {
            $this->assertSame(0, Artisan::call('pms:backup', ['--connection' => 'backup_test', '--files' => true]));
            $archives = glob("{$base}/out/rs-pms_files_*.tar.gz");
            $this->assertCount(1, $archives);
            $this->assertCount(1, $copies = glob("{$base}/copy/rs-pms_files_*.tar.gz"));
            $this->assertSame('0640', substr(sprintf('%o', fileperms($copies[0])), -4));   // kimlik taramaları: kopya da 0640
            exec('tar -tzf '.escapeshellarg($archives[0]), $list);
            $this->assertContains('private/attachments/1/pasaport.pdf', $list);
            $this->assertEmpty(array_filter($list, fn ($f) => str_starts_with($f, 'private/tmp')));
        } finally {
            $this->app->useStoragePath($storage);
            exec('rm -rf '.escapeshellarg($base));
        }
    }

    /** Denetim 1: mysqldump hata verip yarıda kalırsa (gzip yine 0 döner) yedek başarılı sayılmaz; tamamlanma satırı da aranır. */
    public function test_failed_or_truncated_dump_is_not_a_backup(): void
    {
        $base = sys_get_temp_dir().'/rspms-backup-dump-'.uniqid();
        mkdir("{$base}/bin", 0777, true);
        $path = getenv('PATH');
        putenv("PATH={$base}/bin:{$path}");
        config(['database.connections.backup_my' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'rs', 'username' => 'u', 'password' => 'p'],
            'backup.path' => "{$base}/out", 'backup.copy_path' => null]);
        $fake = function (string $body) use ($base) {
            file_put_contents("{$base}/bin/mysqldump", "#!/bin/sh\necho 'INSERT INTO t VALUES'\nhead -c 3000 /dev/urandom | base64\n".$body);
            chmod("{$base}/bin/mysqldump", 0755);
        };
        try {
            $fake("echo 'mysqldump: Lost connection' >&2\nexit 3\n");   // bağlantı koptu
            $this->assertSame(1, Artisan::call('pms:backup', ['--connection' => 'backup_my']));
            $this->assertStringContainsString('mysqldump çıkış kodu 3', Artisan::output());
            $this->assertSame([], glob("{$base}/out/rs-pms_*"));

            $fake("exit 0\n");                                              // çıkış 0 ama döküm sonu yok
            $this->assertSame(1, Artisan::call('pms:backup', ['--connection' => 'backup_my']));
            $this->assertStringContainsString('Dump completed', Artisan::output());
            $this->assertSame([], glob("{$base}/out/rs-pms_*"));

            $fake("echo '-- Dump completed on 2026-12-22  4:15:01'\n");
            $this->assertSame(0, Artisan::call('pms:backup', ['--connection' => 'backup_my']));
            $this->assertCount(1, glob("{$base}/out/rs-pms_backup_my_*.sql.gz"));

            // my.cnf'te skip-comments / compact: son satırı yalnız komut satırındaki --skip-compact --comments yazdırır; geçerli yedek reddedilmez
            $this->travel(2)->seconds();
            $fake("case \" \$* \" in *' --skip-compact --comments '*) echo '-- Dump completed on 2026-12-22  4:15:01' ;; esac\n");
            $this->assertSame(0, Artisan::call('pms:backup', ['--connection' => 'backup_my']), Artisan::output());
            $this->assertCount(2, glob("{$base}/out/rs-pms_backup_my_*.sql.gz"));
        } finally {
            putenv("PATH={$path}");
            exec('rm -rf '.escapeshellarg($base));
        }
    }
}
