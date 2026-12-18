<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;

/**
 * Çeviri denetimi: her dil klasöründeki dosyaları İngilizce (lang/en, kaynak dil) ile karşılaştırır. Eksik anahtar: İngilizcede olup o dilde
 * olmayan (arayüzde İngilizce görünür — yedek dil); fazla anahtar: İngilizcede olmayan (kullanılmıyor ya da yanlış yazılmış).
 * Yalnız o dilde olan dosyalar (ör. tr/validation.php — Laravel'in İngilizcesi pakettedir) atlanır.
 */
class LangCheck extends Command
{
    protected $signature = 'pms:lang-check {locale? : Yalnız bu dil (boşsa İngilizce dışındaki hepsi)} {--keys : Eksik / fazla anahtarları tek tek yaz}';

    protected $description = 'Dil klasörlerindeki eksik / fazla çeviri anahtarlarını İngilizceye göre listeler';

    public function handle(): int
    {
        $locales = array_keys(config('app.locales'));
        if ($only = $this->argument('locale')) {
            if (! in_array($only, $locales, true)) {
                $this->error("Dil bulunamadı: {$only} (lang/{$only}/pms.php gerekir).");

                return self::FAILURE;
            }
            $locales = [$only];
        }
        $base = $this->keys('en');
        $rows = [];
        $missingTotal = 0;
        foreach (array_diff($locales, ['en']) as $locale) {
            $theirs = $this->keys($locale);
            foreach ($base as $file => $keys) {
                $missing = array_values(array_diff($keys, $theirs[$file] ?? []));
                $extra = array_values(array_diff($theirs[$file] ?? [], $keys));
                $missingTotal += count($missing);
                $rows[] = [$locale, $file.'.php', count($keys), count($missing), count($extra)];
                if ($this->option('keys')) {
                    foreach ($missing as $k) {
                        $this->line("  <fg=red>-</> {$locale}/{$file}: {$k}");
                    }
                    foreach ($extra as $k) {
                        $this->line("  <fg=yellow>+</> {$locale}/{$file}: {$k}");
                    }
                }
            }
        }
        $this->table(['Dil', 'Dosya', 'Anahtar (en)', 'Eksik', 'Fazla'], $rows);
        $missingTotal ? $this->warn("Toplam {$missingTotal} eksik anahtar (arayüzde İngilizce görünür).") : $this->info('Eksik anahtar yok.');

        // Aynı dosyada aynı düzeyde iki kez tanımlanan anahtar: PHP sonuncuyu tutar, ilki sessizce ezilir (HATA-117 incelemesi).
        $duplicates = [];
        foreach (array_unique(array_merge(['en'], $locales)) as $locale) {
            foreach (glob(lang_path($locale.'/*.php')) ?: [] as $path) {
                foreach (self::duplicateKeys((string) file_get_contents($path)) as [$key, $line]) {
                    $duplicates[] = "{$locale}/".basename($path).":{$line} {$key}";
                }
            }
        }
        foreach ($duplicates as $d) {
            $this->line("  <fg=red>2x</> {$d}");
        }
        $duplicates ? $this->error('Tekrarlanan anahtar: '.count($duplicates).' (ilk tanım ezilir).') : $this->info('Tekrarlanan anahtar yok.');

        return ($missingTotal || $duplicates) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Dizi literalini token token tarar; aynı iç içe düzeyde tekrarlanan dize anahtarlarını döndürür.
     *
     * @return list<array{0: string, 1: int}> [anahtar yolu, satır]
     */
    public static function duplicateKeys(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $stack = [[]];   // her düzeyde görülen anahtarlar
        $path = [];      // açık dizinin üst anahtarları
        $pending = null; // son anahtar (alt dizi açılırsa yol olur)
        $out = [];
        foreach ($tokens as $i => $t) {
            if ($t === '[' || $t === '(') {
                $stack[] = [];
                $path[] = $pending;
                $pending = null;

                continue;
            }
            if ($t === ']' || $t === ')') {
                if (count($stack) > 1) {
                    array_pop($stack);
                    array_pop($path);
                }
                $pending = null;

                continue;
            }
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$i + 1][0] ?? null) === T_DOUBLE_ARROW) {
                $key = stripcslashes(substr($t[1], 1, -1));
                $level = count($stack) - 1;
                $full = implode('.', array_filter([...$path, $key], fn ($p) => $p !== null));
                if (isset($stack[$level][$key])) {
                    $out[] = [$full, $t[2]];
                }
                $stack[$level][$key] = true;
                $pending = $key;
            } elseif ($t !== '=>' && ! (is_array($t) && $t[0] === T_DOUBLE_ARROW)) {
                if ($t === ',') {
                    $pending = null;
                }
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> dosya => düz anahtarlar (meta.php hariç) */
    private function keys(string $locale): array
    {
        $out = [];
        foreach (glob(lang_path($locale.'/*.php')) ?: [] as $path) {
            $file = basename($path, '.php');
            if ($file === 'meta') {
                continue;
            }
            $data = require $path;
            $out[$file] = is_array($data) ? array_keys(Arr::dot($data)) : [];
        }

        return $out;
    }
}
