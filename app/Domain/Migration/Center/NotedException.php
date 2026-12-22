<?php

namespace App\Domain\Migration\Center;

use App\Support\NotedError;
use RuntimeException;

/** Çevirisi saklanmayan, anahtar + parametre olarak saklanan hata (HATA-146): zamanlayıcıda atılsa da ekranın dilinde gösterilir. */
class NotedException extends RuntimeException implements NotedError
{
    /** @param array<string, scalar|null> $params */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct((string) __($key, $params));
    }

    public function note(): string
    {
        return MigrationNote::make($this->key, $this->params);
    }
}
