<?php

namespace App\Domain\Migration\Center;

use App\Support\NotedError;
use RuntimeException;

/** Çevirisi saklanmayan, anahtar + parametre olarak saklanan hata (HATA-146): zamanlayıcıda atılsa da ekranın dilinde gösterilir. */
class NotedException extends RuntimeException implements NotedError
{
    /** @param array<string, scalar|list<scalar>|null> $params  "@pms.…" değerler ve listeler MigrationNote::render ile çevrilir */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct((string) MigrationNote::render(MigrationNote::make($key, $params)));
    }

    public function note(): string
    {
        return MigrationNote::make($this->key, $this->params);
    }
}
