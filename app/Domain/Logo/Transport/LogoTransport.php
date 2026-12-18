<?php

namespace App\Domain\Logo\Transport;

use App\Domain\Logo\LogoException;
use Illuminate\Support\Collection;

/**
 * Logo'ya gönderim yöntemi (docs/05 §5.4): XML dosyası (muhasebe elle içe aktarır), Logo REST servisi ya da LObjects köprüsü.
 * PMS tarafındaki parti / satır tasarımı üçünde aynıdır; yalnız gönderici değişir.
 */
interface LogoTransport
{
    /** Ayar değeri: xml / rest / lobjects. */
    public function key(): string;

    /**
     * Partiyi gönderir ya da dosyasını üretir.
     *
     * @param  Collection<int, object>  $lines
     * @param  array<string, mixed>  $settings  Genel ayarlar → Logo
     * @return array{file_name?: string, content?: string, document_number?: string, response?: array<string, mixed>}
     *
     * @throws LogoException yapılandırılmamış ya da başarısız
     */
    public function export(object $batch, Collection $lines, array $settings): array;
}
