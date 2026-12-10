<?php

namespace App\Http\Middleware;

use App\Support\AmountInput;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ekran formlarındaki tutar alanlarını tek kuralla sayıya çevirir (AmountInput): 1.250,50 → 1250.50, 1.000 → 1000, 12,5 → 12.5.
 * Yalnız adı tutar olan alanlar (amount, price, credit_limit, sayım …); kurlar ve kimlikler dokunulmaz.
 * Fiyat kodu fiyatları (price_1, weekend_price_1 …) RateCodeController'da aynı kuralla bir kez çevrilir (iki kez çevrilmesin). Fiyat kodu fiyatları (price_1 …) RateCodeController'da aynı kuralla çevrilir. API (JSON) bu katmandan geçmez.
 */
class NormalizeAmountInput
{
    private const KEYS = '/^(amount|amount_\w+|\w+_amount|price|default_price|credit_limit|quantity|qty|hk_credits|cc_commission_pct)$/';

    /** Bu dizilerin bütün değerleri tutardır (kasa sayımı). */
    private const ARRAYS = ['counted'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH'], true) && ! $request->isJson()) {
            $request->merge($this->walk($request->request->all()));
        }

        return $next($request);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data, bool $all = false): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->walk($value, $all || in_array((string) $key, self::ARRAYS, true));
            } elseif ($all || preg_match(self::KEYS, (string) $key)) {
                $data[$key] = AmountInput::normalize($value);
            }
        }

        return $data;
    }
}
