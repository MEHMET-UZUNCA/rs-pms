<?php

namespace App\Support;

/**
 * Arayüz dilleri lang/ klasöründen okunur: lang/<kod>/pms.php olan her klasör bir dildir; görünen adı lang/<kod>/meta.php ['name' => …]
 * (yoksa kod). Yeni dil eklemek = klasörü koymak (docs/07 §7.6). İngilizce varsayılan ve yedek dildir, listede hep ilk sıradadır.
 */
class Locales
{
    /** @return array<string, string> kod => görünen ad */
    public static function discover(?string $path = null): array
    {
        $path ??= dirname(__DIR__, 2).'/lang';
        $found = [];
        foreach (glob($path.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $code = basename($dir);
            if (! preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $code) || ! is_file($dir.'/pms.php')) {
                continue;   // lang/vendor gibi klasörler dil değildir
            }
            $meta = is_file($dir.'/meta.php') ? (array) require $dir.'/meta.php' : [];
            $found[$code] = (string) ($meta['name'] ?? $code);
        }
        uksort($found, fn ($a, $b) => [$a !== 'en', $a] <=> [$b !== 'en', $b]);

        return $found ?: ['en' => 'English'];
    }
}
