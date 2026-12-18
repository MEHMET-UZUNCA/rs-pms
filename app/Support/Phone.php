<?php

namespace App\Support;

use App\Domain\Core\Models\Property;

/**
 * Telefon numarası karşılaştırma biçimi (E.164 benzeri, `pms_profile_communications.value_normalized`): "0555 111 22 33",
 * "+90 555 111 22 33", "0090 555…" ve "555 111 22 33" aynı "+905551112233" olur. Ülke kodu yazılmamış yerel numaraya Genel ayarlar →
 * Profil "Telefon ülke kodu" eklenir (Varsayılan 90). 7 haneden kısa (dahili, eksik) numara yalnız rakamlarına indirilir.
 */
class Phone
{
    public static function normalize(?string $value, ?int $propertyId = null): string
    {
        $digits = preg_replace('/[^\d+]/', '', trim((string) $value));
        $plus = str_starts_with($digits, '+');
        $digits = str_replace('+', '', $digits);
        if ($digits === '') {
            return '';
        }
        if ($plus) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }
        if (strlen($digits) < 7) {
            return $digits;
        }
        $cc = self::countryCode($propertyId);
        if (str_starts_with($digits, '0')) {   // yurt içi ön ek (0) ülke koduyla değişir
            return '+'.$cc.substr($digits, 1);
        }

        // Ülke koduyla başlayan uzun numara (ör. 905551112233) zaten uluslararası; yoksa yerel numara
        return strlen($digits) > 10 && str_starts_with($digits, $cc) ? '+'.$digits : '+'.$cc.$digits;
    }

    public static function countryCode(?int $propertyId = null): string
    {
        $propertyId ??= app()->bound(Property::class) ? (int) app(Property::class)->id : null;
        $cc = $propertyId ? (string) GlobalSettings::value($propertyId, 'profile', 'phone_country_code') : '';

        return preg_replace('/\D/', '', $cc) ?: '90';
    }
}
