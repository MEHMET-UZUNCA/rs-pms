<?php

namespace Tests\Unit;

use App\Support\AmountInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Ekrandan girilen tutar: Türkçe biçim (1.250,50), binlik nokta (1.000), noktalı ondalık (12.50). */
class AmountInputTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function cases(): array
    {
        return [
            'tam sayı' => ['1500', '1500'],
            'virgüllü ondalık' => ['12,5', '12.5'],
            'Türkçe binlik + ondalık' => ['1.250,50', '1250.50'],
            'yalnız binlik nokta' => ['1.000', '1000'],
            'çok binlik' => ['1.250.000', '1250000'],
            'noktalı ondalık' => ['12.50', '12.50'],
            'tek haneli ondalık' => ['12.5', '12.5'],
            'sıfırlı ondalık' => ['0.125', '0.125'],
            'İngilizce binlik + ondalık' => ['1,250.50', '1250.50'],
            'eksi' => ['-1.000,00', '-1000.00'],
            'boşluk ve TL' => [' 2 500,00 ₺', '2500.00'],
            'boş' => ['', ''],
            'metin' => ['abc', 'abc'],
            'sayı türü' => [12.5, 12.5],
            'null' => [null, null],
        ];
    }

    #[DataProvider('cases')]
    public function test_normalize(mixed $typed, mixed $expected): void
    {
        $this->assertSame($expected, AmountInput::normalize($typed));
    }
}
