<?php

namespace App\Domain\Migration\Sync;

/** Fidelio veritabanından satır okuyan kaynak (canlıda ODBC; testte sahte). */
interface FidelioSource
{
    /** Bağlantıyı dener; tablo için kayıt sayısı döner. */
    public function count(string $entity, ?string $from = null, ?string $to = null): int;

    /**
     * Dilimin satırları: tarih [from, to) aralığında; ikisi de null ise tarihi boş olanlar. Kolon adları büyük harf (PROISV).
     *
     * @return iterable<array<string, mixed>>
     */
    public function rows(string $entity, ?string $from, ?string $to): iterable;
}
