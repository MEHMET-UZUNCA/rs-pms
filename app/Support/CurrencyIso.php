<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Dış sistemlere giden döviz kodu (ISO 4217). Otelin ISO dışı ödeme dövizleri (EUP "Pay Euro", USP "Pay US Dollar") kendi satırıyla
 * tutulur, Logo / e-fatura / KBS gibi çıktılara bankadaki karşılığı (pms_exchange_rate_rules.source_currency_code → EUR, USD) gider.
 * Kural yoksa ya da karşılık boşsa kod aynen döner.
 */
class CurrencyIso
{
    /**
     * Kod → ISO karşılığı haritası; önbellek yok (uzun yaşayan kuyruk sürecinde kural değişikliği hemen görünsün). Dışa aktarım başına
     * bir kez okunur.
     *
     * @return array<string, string>
     */
    public static function map(int $propertyId): array
    {
        return DB::table('pms_exchange_rate_rules')->where('property_id', $propertyId)->whereNotNull('source_currency_code')
            ->pluck('source_currency_code', 'currency_code')->map(fn ($v) => (string) $v)->all();
    }

    public static function code(int $propertyId, ?string $code, ?array $map = null): ?string
    {
        if ($code === null || $code === '') {
            return $code;
        }

        return ($map ?? self::map($propertyId))[$code] ?? $code;
    }
}
