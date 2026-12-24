<?php

namespace App\Domain\Reservations\Exceptions;

/**
 * Suite8 Early Arrival / Late Departure "Ask": ücret sorulmadan giriş / çıkış yapılmaz. Çağıran ekran $quote ile soru penceresini açar;
 * $error doluysa verilen karar kabul edilmedi (neden yok, tutar değişti, atlama yetkisi yok …) ve pencere iletiyle yeniden açılır.
 */
class EarlyLateFeeException extends ReservationException
{
    /** @param array<string, mixed> $quote EarlyLateFeeService::quote */
    public function __construct(public readonly string $type, public readonly array $quote, public readonly ?string $error = null)
    {
        parent::__construct($error ?? __('pms.elf.ask_'.$type, ['amount' => number_format((float) $quote['amount'], 2, ',', '.').' '.$quote['currency']]));
    }
}
