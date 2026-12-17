<?php

namespace App\Domain\Cashiering\Exceptions;

/**
 * HATA-106: o iş günü için gece kapanışı çalışırken folyo kaydı alınmaz (Suite8: kapanış sırasında kayıt kilitlidir).
 * Geçici hata: kapanış bitince aynı istek yeniden denenebilir. Arayüzler bunu ayrı kodla bildirir (Simphony "retry", FIAS AS=RY).
 */
class NightAuditRunningException extends PostingException
{
    public const CODE = 'night_audit_running';
}
