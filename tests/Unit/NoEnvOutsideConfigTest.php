<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Canlıda `php artisan optimize` yapılandırmayı önbelleğe alır; o zaman env() config/ dışında boş döner (yedek yolu hatası, docs/15 §15.6).
 * app/, routes/ ve database/ (göçler ve tohumlar da canlıda çalışır) env() çağırmaz; değer config/ dosyasından okunur. Yorumlar sayılmaz
 * (PHP belirteçleriyle aranır); ->env() / ::env() / app()->environment() serbest.
 */
class NoEnvOutsideConfigTest extends TestCase
{
    public function test_env_is_only_read_in_config(): void
    {
        $root = dirname(__DIR__, 2);
        $bad = [];
        foreach (['app', 'routes', 'database'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file->getPathname())),
                    fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
                foreach ($tokens as $i => $t) {
                    $name = is_array($t) && in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) ? ltrim($t[1], '\\') : null;
                    if ($name !== 'env' || ($tokens[$i + 1] ?? null) !== '(') {
                        continue;
                    }
                    $prev = $tokens[$i - 1] ?? null;
                    if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                        continue;
                    }
                    $bad[] = substr($file->getPathname(), strlen($root) + 1).':'.$t[2];
                }
            }
        }

        $this->assertSame([], $bad, "config/ dışında env(): değeri bir config dosyasına taşıyın ve config('…') ile okuyun");
    }
}
