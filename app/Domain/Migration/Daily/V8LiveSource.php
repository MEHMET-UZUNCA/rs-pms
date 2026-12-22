<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use RuntimeException;

/**
 * V8LIVE şemasındaki ek kaynaklar (docs/fidelio/README.md): günlük özet view'ları, kurlar, para birimi / oda tipi / oda sınıfı tanımları.
 * Asıl aktarım kaynağı değildir (o PROISV'dir): bağlantı ayarı aynıdır, şema burada sabittir. Bağlantı, karakter kümesi ve sınırsız
 * okuma koruması (assertBounded, ROWNUM tavanı) OdbcFidelioSource'tan gelir.
 */
class V8LiveSource extends OdbcFidelioSource
{
    public const SCHEMA = 'V8LIVE';

    /** Tanım tablosu / view → kimlik kolonu */
    public const TABLES = ['PRO_ISV_ZCUR' => 'ZCUR_ID', 'YCAT' => 'YCAT_ID', 'YCAD' => 'YCAD_ID'];

    /** Tanım tablosunda en çok satır (tavana değilirse hata) */
    public const TABLE_CAP = 1000;

    /** Günde en çok satır (oda tipi ya da para birimi başına bir satır) */
    public const ROWS_PER_DAY = 200;

    public static function for(int $propertyId): self
    {
        return app()->bound(self::class) ? app(self::class) : new self(app(FidelioSyncService::class)->settings($propertyId));
    }

    /** @return list<array<string, mixed>> [from, to) aralığının satırları */
    public function daily(string $view, string $dateColumn, string $from, string $to): array
    {
        return $this->capped($this->dailySql($view, $dateColumn, $from, $to));
    }

    public function dailySql(string $view, string $dateColumn, string $from, string $to): string
    {
        foreach ([$from, $to] as $d) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                throw new RuntimeException('Geçersiz tarih: '.$d);
            }
        }
        $days = max(1, (int) round((strtotime($to) - strtotime($from)) / 86400));

        return 'SELECT * FROM '.$this->name($view)." WHERE {$dateColumn} >= TO_DATE('{$from}', 'YYYY-MM-DD') AND {$dateColumn} < TO_DATE('{$to}', 'YYYY-MM-DD') AND ROWNUM <= ".($days * self::ROWS_PER_DAY);
    }

    /** @return list<array<string, mixed>> küçük tanım tablosunun bütün satırları */
    public function definitions(string $table): array
    {
        $id = self::TABLES[$table] ?? throw new RuntimeException('Bilinmeyen tanım tablosu: '.$table);

        return $this->capped('SELECT * FROM '.$this->name($table)." WHERE {$id} < 1000000000 AND {$id} >= 0 AND ROWNUM <= ".self::TABLE_CAP);
    }

    private function name(string $view): string
    {
        if (! preg_match('/^\w+$/', $view)) {
            throw new RuntimeException('Geçersiz view adı.');
        }

        return self::SCHEMA.'.'.$view;
    }
}
