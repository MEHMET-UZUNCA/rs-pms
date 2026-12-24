<?php

namespace App\Domain\Cashiering\Support;

use App\Support\GlobalSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Suite8 "Default to display telephone details on invoice": basılı folyo ve faturada aranan numara ile süre. Ayar varsayılanı verir, basım
 * sayfasında o basım için değiştirilir (?phone=0|1). Yalnız baskı metni değişir; kayıt ve tutar değişmez.
 */
final class PhoneDetails
{
    /** Santral kaydının metni (PbxService::chargeText): "Tel 05321234567 03:12". Aktarılan kopyada da aynı metin durur. */
    private const TEXT = '/^Tel\s+[\d+*#][\d+*# ]*(?:\s\d{2}:\d{2}(?::\d{2})?)?$/';

    /**
     * @param  Collection<int, object>  $lines  description alanı olan satırlar (yerinde değişir)
     * @return bool|null ayrıntı gösteriliyor mu; telefon satırı yoksa null (seçenek çıkmaz)
     */
    public static function apply(Collection $lines, int $propertyId, Request $request): ?bool
    {
        $calls = $lines->filter(fn ($l) => preg_match(self::TEXT, trim((string) $l->description)) === 1);
        if ($calls->isEmpty()) {
            return null;
        }
        $show = $request->has('phone') ? $request->boolean('phone') : (bool) GlobalSettings::value($propertyId, 'billing', 'telephone_details_on_invoice');
        if (! $show) {
            $calls->each(fn ($l) => $l->description = 'Tel');
        }

        return $show;
    }
}
