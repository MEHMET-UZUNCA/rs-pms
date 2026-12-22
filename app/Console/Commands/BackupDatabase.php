<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Veritabanı yedeği: MySQL / MariaDB'de mysqldump (--single-transaction, tutarlı ve kilitsiz), SQLite'ta dosya kopyası; gzip'lenir,
 * BACKUP_PATH'e (varsayılan storage/app/backups) yazılır, BACKUP_COPY_PATH verilmişse (ör. ağ paylaşımı / ikinci disk) oraya da kopyalanır,
 * BACKUP_KEEP_DAYS'ten eski yedekler iki yerde de silinir (config/backup.php; canlıda yapılandırma önbellekli olduğundan env() kullanılmaz).
 * Kopya alınamazsa komut başarısız döner (yerel yedek kalır; denetim 19). Parola komut satırına değil geçici seçenek dosyasına yazılır.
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
            // Denetim 1: borunun çıkış kodu gzip'inkidir (sh'ta pipefail yok); döküm yarıda kesilse de "başarılı" görünürdü.
            // mysqldump'ın kendi çıkış kodu ayrı dosyaya yazılır ve dökümün sonundaki "-- Dump completed" satırı aranır. Sunucunun my.cnf'i
            // [mysqldump] skip-comments / compact verse bu satır yazılmaz: --skip-compact --comments komut satırında açıkça verilir (my.cnf'i
            // ezer; compact seçenekler okunduktan sonra uygulandığı için yalnız --comments yetmez — MariaDB 10.11 ile denendi).
            // --no-tablespaces: MySQL 8'de PROCESS yetkisi olmayan kullanıcıda döküm tam olsa da çıkış kodu hata olurdu (tablo alanı bilgisi gerekmez).
            $rc = tempnam(sys_get_temp_dir(), 'rspmsrc');
            $process = Process::fromShellCommandline('{ "$DUMP" --defaults-extra-file="$CNF" --single-transaction --no-tablespaces --routines --triggers --hex-blob --default-character-set=utf8mb4 --skip-compact --comments "$DB"; echo $? > "$RC"; } | gzip -6 > "$OUT"');
            $process->setTimeout(3600)->run(null, ['DUMP' => (string) $dump, 'CNF' => $cnf, 'DB' => $db['database'], 'OUT' => $file, 'RC' => $rc]);
            $dumpExit = trim((string) @file_get_contents($rc));
            @unlink($cnf);
            @unlink($rc);
            $reason = match (true) {
                ! $dump => 'mysqldump / mariadb-dump bulunamadı',
                $dumpExit !== '0' => 'mysqldump çıkış kodu '.($dumpExit === '' ? '?' : $dumpExit),
                ! $process->isSuccessful() => 'gzip çıkış kodu '.$process->getExitCode(),
                ! is_file($file) || filesize($file) < 100 => 'dosya boş',
                ! self::dumpCompleted($file) => 'döküm tamamlanmamış ("-- Dump completed" satırı yok)',
                default => null,
            };
            if ($reason !== null) {
                @unlink($file);
                $this->error('Yedek alınamadı: '.$reason.'. '.trim($process->getErrorOutput()));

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

        $copyFailed = false;
        $copy = rtrim((string) config('backup.copy_path'), '/');
        if ($copy !== '') {
            // Düşük (b) güvenlik: kopya da 0640 (tam döküm ve kimlik taramaları); umask kopyalama anında da başkasına açmaz
            $umask = umask(0027);
            try {
                if (! is_dir($copy) && ! @mkdir($copy, 0750, true) && ! is_dir($copy)) {
                    $copyFailed = true;
                    $this->error('Kopya klasörü açılamadı: '.$copy.' (ağ paylaşımı / ikinci disk bağlı mı?)');
                }
                foreach ($copyFailed ? [] : $files as $f) {
                    $target = $copy.'/'.basename($f);
                    if (@copy($f, $target) && @filesize($target) === filesize($f) && @chmod($target, 0640)) {
                        $this->info('Kopya: '.$target);
                    } else {
                        $copyFailed = true;
                        @unlink($target);
                        $this->error('Kopyalanamadı: '.$target);
                    }
                }
            } finally {
                umask($umask);
            }
        }

        $keep = (int) ($this->option('keep') ?: config('backup.keep_days', 30));
        $this->prune($dir, $keep);
        if ($copy !== '' && is_dir($copy)) {
            $this->prune($copy, $keep);   // ikinci kopya da dolmasın (denetim 19)
        }

        return $copyFailed ? self::FAILURE : self::SUCCESS;
    }

    /** Klasördeki keep günden eski yedekleri (rs-pms_*) siler. */
    private function prune(string $dir, int $keep): void
    {
        $deleted = 0;
        foreach (glob("{$dir}/rs-pms_*") ?: [] as $old) {
            if (is_file($old) && filemtime($old) < now()->subDays($keep)->getTimestamp() && @unlink($old)) {
                $deleted++;
            }
        }
        $deleted && $this->line("{$dir}: {$deleted} eski yedek silindi ({$keep} günden eski).");
    }

    /** mysqldump / mariadb-dump başarıyla biterse dökümün son satırı "-- Dump completed on …" olur (yarıda kesilen dökümde yoktur). */
    public static function dumpCompleted(string $gzFile): bool
    {
        $gz = @gzopen($gzFile, 'rb');
        if (! $gz) {
            return false;
        }
        $tail = '';
        while (! gzeof($gz)) {
            $chunk = gzread($gz, 1 << 20);
            if ($chunk === false) {
                gzclose($gz);

                return false;
            }
            $tail = substr($tail.$chunk, -4096);
        }
        gzclose($gz);

        return (bool) preg_match('/^-- Dump completed\b/m', $tail);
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
