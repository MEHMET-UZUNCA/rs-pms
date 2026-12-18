<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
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
}
