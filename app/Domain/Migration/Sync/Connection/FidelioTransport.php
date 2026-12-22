<?php

namespace App\Domain\Migration\Sync\Connection;

/**
 * Fidelio sorgusunu çalıştıran taşıyıcı (docs/06 §6.6). SQL üretimi, sınır denetimi (assertBounded) ve satır tavanları OdbcFidelioSource'ta
 * kalır; taşıyıcı yalnız hazır SQL'i gönderir ve satırları döndürür. Varsayılan JDBC köprüsü (JdbcTransport), seçenek ODBC (OdbcTransport).
 */
interface FidelioTransport
{
    /**
     * Sorgunun satırları: kolon adları büyük harf, değerler metin (tarih YYYY-MM-DD HH:MM:SS, ondalık nokta) ya da null.
     *
     * @return \Generator<int, array<string, ?string>>
     */
    public function select(string $sql): \Generator;

    /** @return array{driver: string, version?: ?string, form?: ?string} bağlantı bilgisi (bağlanır) */
    public function info(): array;

    public function close(): void;
}
