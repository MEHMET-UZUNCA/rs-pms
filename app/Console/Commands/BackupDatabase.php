<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Veritabanı yedeği: MySQL / MariaDB'de mysqldump (--single-transaction, tutarlı ve kilitsiz), SQLite'ta dosya kopyası; gzip'lenir,
 * BACKUP_PATH'e (varsayılan storage/app/backups) yazılır, BACKUP_COPY_PATH verilmişse (ör. ağ paylaşımı / ikinci disk) oraya da kopyalanır,
 * BACKUP_KEEP_DAYS'ten eski yedekler silinir (config/backup.php; canlıda yapılandırma önbellekli olduğundan env() kullanılmaz). Parola komut satırına değil geçici seçenek dosyasına yazılır.
 * --files: storage/app/private (ekler, kimlik taramaları, aktarım dosyaları; geçici "tmp" hariç) da aynı zaman damgasıyla
 * rs-pms_files_{zaman}.tar.gz olarak yedeklenir (gece 04:15 yedeği; geri yükleme scripts/geri-yukle.sh, docs/15 §15.6).
 */
class BackupDatabase extends Command
{
    protected $signature = 'pms:backup {--connection= : Veritabanı bağlantısı (boşsa varsayılan)} {--keep= : Kaç günlük yedek kalsın}
        {--files : storage/app/private klasörünü de yedekle}';

    protected $description = 'Veritabanı yedeği al (gzip), ikinci yere kopyala, eskileri sil';

    public function handle(): int
    {
        $name = $this->option('connection') ?: config('database.default');
        $db = config("database.connections.{$name}");
        $dir = rtrim((string) (config('backup.path') ?: storage_path('app/backups')), '/');
        File::ensureDirectoryExists($dir, 0750);
        $stamp = now()->format('Y-m-d_His');
        $file = "{$dir}/rs-pms_{$name}_{$stamp}.".($db['driver'] === 'sqlite' ? 'sqlite.gz' : 'sql.gz');

        if ($db['driver'] === 'sqlite') {
            if (! is_file($db['database'])) {
                $this->error('SQLite dosyası yok: '.$db['database']);

                return self::FAILURE;
            }
            file_put_contents($file, gzencode((string) file_get_contents($db['database']), 6));
        } elseif (in_array($db['driver'], ['mysql', 'mariadb'], true)) {
            $cnf = tempnam(sys_get_temp_dir(), 'rspms');
            file_put_contents($cnf, "[client]\nuser=\"{$db['username']}\"\npassword=\"{$db['password']}\"\nhost=\"{$db['host']}\"\nport=\"{$db['port']}\"\n");
            chmod($cnf, 0600);
            $dump = (new ExecutableFinder)->find('mysqldump') ?? (new ExecutableFinder)->find('mariadb-dump');
            $process = Process::fromShellCommandline('"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 "$DB" | gzip -6 > "$OUT"');
            $process->setTimeout(3600)->run(null, ['DUMP' => $dump, 'CNF' => $cnf, 'DB' => $db['database'], 'OUT' => $file]);
            @unlink($cnf);
            if (! $process->isSuccessful() || filesize($file) < 100) {
                @unlink($file);
                $this->error('Yedek alınamadı: '.trim($process->getErrorOutput()));

                return self::FAILURE;
            }
        } else {
            $this->error("Desteklenmeyen sürücü: {$db['driver']}");

            return self::FAILURE;
        }
        chmod($file, 0640);
        $this->info('Yedek: '.$file.' ('.number_format(filesize($file) / 1024, 0, ',', '.').' KB)');

        $files = [$file];
        if ($this->option('files')) {
            $archive = $this->archiveFiles($dir, $stamp);
            if ($archive === null) {
                return self::FAILURE;
            }
            $files[] = $archive;
        }

        if ($copy = config('backup.copy_path')) {
            // Düşük (b) güvenlik: kopya da 0640 (tam döküm ve kimlik taramaları); umask kopyalama anında da başkasına açmaz
            File::ensureDirectoryExists($copy, 0750);
            $umask = umask(0027);
            try {
                foreach ($files as $f) {
                    $target = rtrim($copy, '/').'/'.basename($f);
                    File::copy($f, $target) && chmod($target, 0640) ? $this->info('Kopya: '.$target) : $this->warn('Kopyalanamadı: '.$copy);
                }
            } finally {
                umask($umask);
            }
        }

        $keep = (int) ($this->option('keep') ?: config('backup.keep_days', 30));
        $deleted = 0;
        foreach (glob("{$dir}/rs-pms_*") ?: [] as $old) {
            if (filemtime($old) < now()->subDays($keep)->getTimestamp() && @unlink($old)) {
                $deleted++;
            }
        }
        $deleted && $this->line("{$deleted} eski yedek silindi ({$keep} günden eski).");

        return self::SUCCESS;
    }

    /** storage/app/private → rs-pms_files_{zaman}.tar.gz (göreli yollar "private/…"; geçici klasör hariç). */
    private function archiveFiles(string $dir, string $stamp): ?string
    {
        $out = "{$dir}/rs-pms_files_{$stamp}.tar.gz";
        $process = new Process(['tar', '-czf', $out, '--exclude=private/tmp', '-C', storage_path('app'), 'private']);
        $process->setTimeout(3600)->run();
        if (! $process->isSuccessful() || ! is_file($out)) {
            @unlink($out);
            $this->error('Dosya yedeği alınamadı: '.trim($process->getErrorOutput()));

            return null;
        }
        chmod($out, 0640);
        $this->info('Dosya yedeği: '.$out.' ('.number_format(filesize($out) / 1024, 0, ',', '.').' KB)');

        return $out;
    }
}
