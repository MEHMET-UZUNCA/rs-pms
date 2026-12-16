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

        return $missingTotal ? self::FAILURE : self::SUCCESS;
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
