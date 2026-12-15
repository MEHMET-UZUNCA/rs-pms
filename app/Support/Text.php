<?php

namespace App\Support;

/** Dile göre büyük harf: Türkçede i → İ, ı → I (mb_strtoupper "Döviz"i "DÖVIZ" yapar — HATA-24). */
final class Text
{
    public static function upper(string $value, ?string $locale = null): string
    {
        if (str_starts_with($locale ?? app()->getLocale(), 'tr')) {
            $value = strtr($value, ['i' => 'İ', 'ı' => 'I']);
        }

        return mb_strtoupper($value, 'UTF-8');
    }
}
