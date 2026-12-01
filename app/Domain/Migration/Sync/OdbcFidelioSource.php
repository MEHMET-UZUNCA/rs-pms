<?php

namespace App\Domain\Migration\Sync;

use PDO;
use RuntimeException;

/**
 * Fidelio Suite8 (Oracle) veritabanı, ODBC üzerinden (PDO_ODBC). Sunucuda unixODBC + Oracle Instant Client ODBC sürücüsü ve
 * php-odbc (pdo_odbc) kurulu olmalı; DSN /etc/odbc.ini'de ya da bağlantı dizesi olarak verilir. Yalnız okuma (SELECT) yapılır.
 * Sorgular PROISV view'larından (V8LIVE.PRO_ISV_*): Fidelio'nun dış sistemlere açtığı, sürümden bağımsız görünümler.
 */
class OdbcFidelioSource implements FidelioSource
{
    /** Varlık → [view, tarih kolonu, sıra] */
    public const VIEWS = [
        'profiles' => ['PRO_ISV_PROFILEINFO', 'CREATIONDATE', 'PROFILE_ID'],
    ];

    private ?PDO $pdo = null;

    /** @param array{dsn: string, username?: ?string, password?: ?string, schema?: ?string, encoding?: ?string} $config */
    public function __construct(private readonly array $config) {}

    public function count(string $entity, ?string $from = null, ?string $to = null): int
    {
        [$view, $dateColumn] = $this->view($entity);
        $sql = 'SELECT COUNT(*) FROM '.$this->table($view).($from || $to ? $this->where($dateColumn, $from, $to) : '');

        return (int) $this->pdo()->query($sql)->fetchColumn();
    }

    public function rows(string $entity, ?string $from, ?string $to): iterable
    {
        [$view, $dateColumn, $order] = $this->view($entity);
        $stmt = $this->pdo()->query('SELECT * FROM '.$this->table($view).$this->where($dateColumn, $from, $to).' ORDER BY '.$dateColumn.', '.$order);
        $encoding = $this->config['encoding'] ?? 'auto';
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            foreach ($row as $k => $v) {
                if (is_string($v) && $v !== '' && ($encoding === 'Windows-1254' || ($encoding === 'auto' && ! mb_check_encoding($v, 'UTF-8')))) {
                    $row[$k] = mb_convert_encoding($v, 'UTF-8', 'Windows-1254');
                }
            }
            yield array_change_key_case($row, CASE_UPPER);
        }
    }

    /** Tarihler içeride üretilir (Y-m-d); yine de biçim denetlenir. */
    private function where(string $column, ?string $from, ?string $to): string
    {
        foreach ([$from, $to] as $d) {
            if ($d !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                throw new RuntimeException('Geçersiz tarih: '.$d);
            }
        }
        if ($from === null && $to === null) {
            return " WHERE {$column} IS NULL";
        }

        return ' WHERE '.implode(' AND ', array_filter([
            $from ? "{$column} >= TO_DATE('{$from}', 'YYYY-MM-DD')" : null,
            $to ? "{$column} < TO_DATE('{$to}', 'YYYY-MM-DD')" : null,
        ]));
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function view(string $entity): array
    {
        return self::VIEWS[$entity] ?? throw new RuntimeException('Bilinmeyen varlık: '.$entity);
    }

    private function table(string $view): string
    {
        $schema = trim((string) ($this->config['schema'] ?? ''));
        if ($schema !== '' && ! preg_match('/^\w+$/', $schema)) {
            throw new RuntimeException('Geçersiz şema adı.');
        }

        return ($schema !== '' ? $schema.'.' : '').$view;
    }

    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        if (! in_array('odbc', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException(__('pms.fidelio_sync.err_no_odbc'));
        }
        $dsn = trim($this->config['dsn'] ?? '');
        if ($dsn === '') {
            throw new RuntimeException(__('pms.fidelio_sync.err_no_dsn'));
        }
        // "FIDELIO" gibi yalnız DSN adı verilirse "DSN=FIDELIO"; sürücü dizesi (Driver=…;Dbq=…) aynen
        $dsn = str_contains($dsn, '=') ? $dsn : 'DSN='.$dsn;

        return $this->pdo = new PDO('odbc:'.$dsn, $this->config['username'] ?? null, $this->config['password'] ?? null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER, PDO::ATTR_STRINGIFY_FETCHES => true]);
    }
}
