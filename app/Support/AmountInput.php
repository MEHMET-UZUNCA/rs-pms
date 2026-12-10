<?php

namespace App\Support;

/**
 * Ekrandan girilen tutar. Ekranlar tutarı Türkçe biçimde gösterir (1.250,50); kullanıcı bazen nokta ile ondalık yazar (12.50).
 * Kural: virgül ondalıktır; noktadan sonra tam 3 rakam gelen her nokta binliktir (1.000 = bin); ikisi birlikteyse sondaki ondalıktır.
 * Sayıya benzemeyen değer olduğu gibi kalır (doğrulama hatası verir).
 */
final class AmountInput
{
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $v = str_replace([' ', "\u{00A0}", "\u{202F}", '₺', '$', '€', '£'], '', trim($value));
        if (! preg_match('/^[+-]?[\d.,]*\d[\d.,]*$/', $v)) {
            return $value;
        }
        $sign = $v[0] === '-' ? '-' : '';
        $v = ltrim($v, '+-');
        $comma = strrpos($v, ',');
        $dot = strrpos($v, '.');
        if ($comma !== false && $dot !== false) {
            $decimal = $comma > $dot ? ',' : '.';
            $v = str_replace($decimal === ',' ? '.' : ',', '', $v);
            $v = str_replace(',', '.', $v);
        } elseif ($comma !== false) {
            $v = substr_count($v, ',') > 1 ? str_replace(',', '', $v) : str_replace(',', '.', $v);
        } elseif ($dot !== false) {
            // 1.000 / 12.500 / 1.250.000 binlik; 12.5 / 12.50 / 0.125? → ondalık (tek nokta ve ardından 3 rakam değilse)
            if (substr_count($v, '.') > 1 || preg_match('/^[1-9]\d{0,2}\.\d{3}$/', $v)) {
                $v = str_replace('.', '', $v);
            }
        }

        return $sign.$v;
    }
}
