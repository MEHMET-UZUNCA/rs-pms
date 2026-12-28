<?php

namespace App\Domain\Migration\Sync\Connection;

use Symfony\Component\Process\ExecutableFinder;

/**
 * JDBC köprüsünün sunucudaki parçaları (docs/06 §6.6): Java, Oracle sürücüsü (ojdbc + orai18n, doğrulanmış SHA-256) ve derlenmiş köprü.
 * scripts/fidelio-surucu.sh hepsini sürücü klasörüne koyar (varsayılan storage/app/fidelio; depoya girmez):
 *   lib/     ojdbc8-19.x.jar + orai18n-19.x.jar (ya da yedek: ojdbc6-11.2.0.4 + orai18n-11.2.0.4)
 *   bridge/  FidelioBridge.class ve kaynağın SHA-256'sı (source.sha256: depodaki kaynakla aynı sürüm mü)
 */
final class BridgeRuntime
{
    /** Depodaki köprü kaynağı */
    public const SOURCE = 'resources/fidelio/FidelioBridge.java';

    /** Sürücü (scripts/fidelio-surucu.sh ile aynı; test ikisinin eşit olduğunu denetler): SHA-256 → [ad, sürüm] */
    public const JARS = [
        '1f15511f90948c560966c4b1d1e3f5628c20778a170ecd336e5937a3c295c205' => ['ojdbc8', '19.33.0.0'],
        'df1dd69b92bb52d228b059aeb3dc148a1996a7ca2161c0a712d42de94f87dbee' => ['orai18n', '19.33.0.0'],
        'e70213917b5f0d7448072836da07c709930b89dd4b0cc14a1eef814836747900' => ['ojdbc6', '11.2.0.4'],
        '0e3c0a0ceb08770e93466197c2da1a8ff9453616a0ed53f004050da541e4c785' => ['orai18n', '11.2.0.4'],
    ];

    /** Varsayılan sürücü (yedek ojdbc6: scripts/fidelio-surucu.sh --ojdbc6) */
    public const DEFAULT_DRIVER = 'ojdbc8';

    public const MIN_JAVA = 17;

    /** @param list<string> $extraClasspath yalnız test (başka bir JDBC sürücüsü) */
    public function __construct(public readonly string $dir, private readonly ?string $java = null, public readonly array $extraClasspath = [],
        public readonly bool $testMode = false) {}

    public static function fromConfig(): self
    {
        $dir = (string) config('services.fidelio_sync.driver_dir');

        return new self($dir !== '' ? rtrim($dir, '/') : storage_path('app/fidelio'), (string) config('services.fidelio_sync.java_binary') ?: null);
    }

    /** Java'nın tam yolu (yapılandırma ya da PATH); yoksa null */
    public function java(): ?string
    {
        if ($this->java !== null && $this->java !== '') {
            return str_contains($this->java, '/') ? (is_executable($this->java) ? $this->java : null) : (new ExecutableFinder)->find($this->java);
        }

        return (new ExecutableFinder)->find('java');
    }

    public function javac(): ?string
    {
        $java = $this->java();
        if ($java !== null && is_executable(dirname($java).'/javac')) {
            return dirname($java).'/javac';
        }

        return (new ExecutableFinder)->find('javac');
    }

    public function classDir(): string
    {
        return $this->dir.'/bridge';
    }

    public function libDir(): string
    {
        return $this->dir.'/lib';
    }

    /** @return list<string> sürücü klasöründeki jar'lar */
    public function jars(): array
    {
        $jars = glob($this->libDir().'/*.jar') ?: [];
        sort($jars);

        return $jars;
    }

    public function compiled(): bool
    {
        return is_file($this->classDir().'/FidelioBridge.class');
    }

    public static function sourceHash(): string
    {
        return (string) hash_file('sha256', base_path(self::SOURCE));
    }

    /** Derlenen kaynağın SHA-256'sı (betik yazar) */
    public function compiledHash(): ?string
    {
        $f = $this->classDir().'/source.sha256';
        $v = is_file($f) ? trim((string) file_get_contents($f)) : '';

        return preg_match('/^[0-9a-f]{64}$/', $v) ? $v : null;
    }

    /**
     * Sürücü dosyaları: ad, sürüm, doğrulandı mı (SHA-256 bilinen listede). Tam yol verilmez (ekranda yalnız dosya adı).
     *
     * @return list<array{file: string, name: ?string, version: ?string, verified: bool}>
     */
    public function driverFiles(): array
    {
        return array_map(function (string $path) {
            $known = self::JARS[(string) hash_file('sha256', $path)] ?? null;

            return ['file' => basename($path), 'name' => $known[0] ?? null, 'version' => $known[1] ?? null, 'verified' => $known !== null];
        }, $this->jars());
    }

    /** @return list<string> köprü komutu (parola yok: stdin'den) */
    public function command(): array
    {
        $cp = array_merge([$this->classDir()], $this->jars(), $this->extraClasspath);

        return array_values(array_filter([$this->java() ?? 'java', '-Xmx256m', '-Xss1m', '-XX:+UseSerialGC', '-Dfile.encoding=UTF-8',
            // JVM kendi uyarılarını (iş parçacığı / bellek sınırı) varsayılan olarak stdout'a, yani cevap kanalına yazar: stderr'e alınır
            '-XX:+DisplayVMOutputToStderr', '-Xlog:disable', '-Xlog:all=warning:stderr',
            // Oturum saat dilimi: sürücü bağlanırken JVM'in saat dilimi adını Oracle'a yollar; 19c sunucunun tanımadığı bir ad ORA-01882 verir.
            // UTC her sürümde tanınır. Tarihler zaten UTC takvimle, dönüşümsüz okunur (FidelioBridge::value), bu yüzden değerler değişmez.
            '-Duser.timezone=UTC',
            $this->testMode ? '-Dfidelio.bridge.test=1' : null, '-cp', implode(PATH_SEPARATOR, $cp), 'FidelioBridge']));
    }

    /** @return array<string, string> köprünün ortamı: yalnız PATH ve dil (uygulamanın ortam değişkenleri, gizli anahtarlar geçmez) */
    public function env(): array
    {
        $env = ['PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'), 'LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8'];
        foreach (['JAVA_HOME', 'JAVA_TOOL_OPTIONS'] as $k) {
            if (($v = getenv($k)) !== false && $v !== '') {
                $env[$k] = $v;
            }
        }

        return $env;
    }
}
