<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA bq: kur ve politika ayarları (GlobalSettings grupları exchange, policies) Genel ayarlar'dan Rezervasyon seçenekleri ekranına taşındı.
 * Kullanıcıya görünen metin ve doküman onları eski menüyle anmamalı; ceza penceresi ve fiyat kodu ipucu yeni yeri göstermeli.
 */
class MovedSettingsMenuTextTest extends TestCase
{
    private const OLD = '/(Global settings|Global Settings|Genel ayarlar|Genel Ayarlar) → (Polic|Politika|Exchange|Kur\b|Döviz)/u';

    public function test_moved_settings_are_not_named_with_the_old_menu(): void
    {
        $root = dirname(__DIR__, 2);
        $bad = [];
        $files = array_merge(glob($root.'/lang/*/*.php'), glob($root.'/docs/*.md'));
        foreach (['resources/views', 'app'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $files[] = $f->getPathname();
            }
        }
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                if (preg_match(self::OLD, $line)) {
                    $bad[] = substr($file, strlen($root) + 1).':'.($n + 1);
                }
            }
        }
        $this->assertSame([], $bad, 'Taşınan ayar eski menüyle anılıyor (Rezervasyon seçenekleri → Kur / Politikalar olmalı)');

        $en = include $root.'/lang/en/pms.php';
        $tr = include $root.'/lang/tr/pms.php';
        $this->assertStringContainsString('Reservation Options → Policies', $en['pol']['inactive']);
        $this->assertStringContainsString('Rezervasyon seçenekleri → Politikalar', $tr['pol']['inactive']);
        $this->assertStringContainsString('Reservation Options → Exchange rates', $en['rates']['fx_hint']);
        $this->assertStringContainsString('Rezervasyon seçenekleri → Kur', $tr['rates']['fx_hint']);
    }
}
