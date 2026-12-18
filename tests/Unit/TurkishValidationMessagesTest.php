<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Düşük (a): lang/tr/validation.php Laravel'in bütün kurallarını içerir; eksik kural Türkçe ekranda İngilizce ileti verir. */
class TurkishValidationMessagesTest extends TestCase
{
    public function test_every_framework_rule_has_a_turkish_message(): void
    {
        $root = dirname(__DIR__, 2);
        $flat = function (array $a, string $prefix = '') use (&$flat): array {
            $out = [];
            foreach ($a as $k => $v) {
                if (in_array($k, ['custom', 'attributes'], true)) {
                    continue;
                }
                $out = is_array($v) ? [...$out, ...$flat($v, $prefix.$k.'.')] : [...$out, $prefix.$k];
            }

            return $out;
        };
        $en = $flat(require $root.'/vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        $tr = $flat(require $root.'/lang/tr/validation.php');

        $this->assertSame([], array_values(array_diff($en, $tr)), 'lang/tr/validation.php içinde eksik kural');
    }
}
