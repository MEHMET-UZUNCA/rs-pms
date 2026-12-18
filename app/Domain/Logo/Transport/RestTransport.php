<?php

namespace App\Domain\Logo\Transport;

use App\Domain\Logo\LogoException;
use Illuminate\Support\Collection;

/**
 * Logo REST servisi / LObjects köprüsü — henüz yapılandırılmadı. Otel Logo test firmasını, REST erişimini ve fiş yazma yetkili
 * kullanıcıyı verdiğinde yazılacak; adres ve kullanıcı ekrandan, şifre şifrelenmiş saklanacak (docs/05). O zamana kadar hiçbir
 * kimlik bilgisi tutulmaz, gönderim "yapılandırılmadı" hatası verir.
 */
class RestTransport implements LogoTransport
{
    public function __construct(private readonly string $key = 'rest') {}

    public function key(): string
    {
        return $this->key;
    }

    public function export(object $batch, Collection $lines, array $settings): array
    {
        throw new LogoException(__('pms.logo.err_not_configured', ['transport' => strtoupper($this->key)]));
    }
}
