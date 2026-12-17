<?php

namespace App\Domain\Cashiering\Exceptions;

/** Kayıt folyonun kredi limitini aşıyor (CreditLimitService::assertWithinLimit); ayrıntı amir onayı penceresi için taşınır. */
class CreditLimitException extends PostingException
{
    /** @param array<string, mixed> $details limit, source, balance, after, over */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
