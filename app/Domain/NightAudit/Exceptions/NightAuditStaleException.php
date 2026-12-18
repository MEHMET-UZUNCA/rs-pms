<?php

namespace App\Domain\NightAudit\Exceptions;

/** HATA-112: "running" görünen kapanış takılı (süreci yok ya da sinyal gelmiyor); yetkili kullanıcı gerekçeyle devralıp sürdürebilir. */
class NightAuditStaleException extends NightAuditException
{
    public function __construct(string $message, public readonly int $runId, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
