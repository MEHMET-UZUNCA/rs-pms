<?php

namespace App\Domain\Pos\Simphony\Relay;

/**
 * Simphony aktarıcısının dosyaları (docs/04 §4.8). Aktarıcı süreci veritabanına hiç bağlanmaz: ayarını config.json'dan okur, kopyayı
 * journal-YYYYMMDD.jsonl'e yazar, durumunu status.json'a bırakır. Laravel'e bağımlı değildir (scripts/simphony-aktarici.php tek başına
 * yükler). Klasör storage/app/private dışında: geri yükleme onu taşırken aktarım sürer. Misafir adı içerir: 0700 / 0600.
 */
final class RelayFiles
{
    public const CONFIG = 'config.json';

    public const STATUS = 'status.json';

    public function __construct(public readonly string $dir)
    {
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }

    public function path(string $name): string
    {
        return $this->dir.'/'.$name;
    }

    /** @return array<string, mixed>|null okunamıyor ya da bozuksa null */
    public function read(string $name): ?array
    {
        $raw = @file_get_contents($this->path($name));
        $data = $raw === false ? null : json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data Yarım dosya görünmesin: geçici dosya + yeniden adlandırma. */
    public function write(string $name, array $data): bool
    {
        $tmp = $this->path('.'.$name.'.'.getmypid());
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (@file_put_contents($tmp, $json) !== strlen((string) $json)) {
            @unlink($tmp);

            return false;
        }
        @chmod($tmp, 0600);

        return @rename($tmp, $this->path($name));
    }

    /** Aktarıcının kodu: çalışan süreç güncellemeden sonra eski kodla sürer (kasa kesilmesin diye kendiliğinden yeniden başlatılmaz). */
    public static function version(): string
    {
        $files = [dirname(__DIR__).'/Frame.php', dirname(__DIR__).'/FrameBuffer.php', ...(glob(__DIR__.'/*.php') ?: [])];

        return md5(implode('', array_map(fn ($f) => (string) @md5_file($f), $files)));
    }

    /** @return list<string> eskiden yeniye */
    public function journals(): array
    {
        $files = glob($this->path('journal-*.jsonl')) ?: [];
        sort($files);

        return $files;
    }
}
