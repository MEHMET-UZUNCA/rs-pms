<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio para birimi kodu → RS PMS para birimi (pms_currencies.code). Tek eşleme: rezervasyon (RESERVATIONINFO.CURRENCY), folyo kaydı
 * (POSTING_CURRENCY, BASECURRENCY), ham değer taşıma (pms:legacy-promote), canlı eşitleme ve mutabakat bunu kullanır.
 *
 * Varsayılan (Suite8): Fidelio eski ISO kodlarını kullanır: TRL (Türk Lirası, yerel), SFR (İsviçre Frangı), CDN (Kanada Doları). EUP ("Pay
 * Euro") ve USP ("Pay Dollar") otelin ayrı kurlu para birimleridir, kendi kodlarıyla ayrı satırdır (EUR / USD'ye çevrilmez); ISO isteyen dış
 * çıkışlar (Logo) kur kuralındaki bankadaki karşılığı kullanır (iso()). Bilinmeyen kod tahmin edilmez: null döner, çağıran satırı rapora yazar.
 */
final class FidelioCurrency
{
    /** Fidelio kodu → RS PMS kodu (yalnız adı farklı olanlar; gerisi aynı kodla aranır) */
    public const ALIASES = ['TRL' => 'TRY', 'SFR' => 'CHF', 'CDN' => 'CAD'];

    /** @var array<string, true>|null */
    private ?array $known = null;

    public function code(?string $raw): ?string
    {
        $raw = Str::upper(trim((string) $raw));
        if ($raw === '') {
            return null;
        }
        $code = self::ALIASES[$raw] ?? $raw;
        $this->known ??= array_fill_keys(DB::table('pms_currencies')->pluck('code')->map(fn ($c) => Str::upper((string) $c))->all(), true);

        return isset($this->known[$code]) ? $code : null;
    }

    /** ISO 4217 karşılığı (Logo vb.): kur kuralındaki bankadaki döviz (EUP → EUR), yoksa kendisi. */
    public static function iso(string $code, int $propertyId): string
    {
        return (string) (DB::table('pms_exchange_rate_rules')->where('property_id', $propertyId)
            ->where('currency_code', $code)->value('source_currency_code') ?: $code);
    }
}
