<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Elle girilen tutar sıfır olamaz: "not_in:0" metin karşılaştırır, "0.00", "-0", "0,004" gibi girdiler geçer ve 0 tutarlı kayıt yazılır.
 * Tutar kuruşa yuvarlanınca 0 ise reddedilir (numeric kuralı ayrıca uygulanır; sayısal olmayan değeri o kural yakalar).
 */
class NonZeroAmount implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_numeric($value) && self::isZero((float) $value)) {
            $fail('pms.billing.err_zero_amount')->translate();
        }
    }

    public static function isZero(float $amount): bool
    {
        return round($amount, 2) == 0.0;
    }
}
