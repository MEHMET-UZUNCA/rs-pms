<?php

namespace App\Domain\Migration\Sync\Connection;

use App\Domain\Migration\Center\NotedException;
use PDO;

/**
 * Seçenek: ODBC (PDO_ODBC). Sunucuda unixODBC, Oracle ODBC sürücüsü ve php-odbc (pdo_odbc) kurulu olmalı; DSN /etc/odbc.ini'de ya da bağlantı
 * dizesi olarak verilir. Yalnız okuma. pdo_odbc sorgu zaman aşımını uygulamaz: kesin sınır partinin ayrı sürecindedir (docs/06 §6.6).
 */
class OdbcTransport implements FidelioTransport
{
    private ?PDO $pdo = null;

    /** @param array{dsn?: ?string, username?: ?string, password?: ?string, encoding?: ?string, timeout?: ?int} $config */
    public function __construct(private readonly array $config) {}

    public function select(string $sql): \Generator
    {
        $stmt = $this->pdo()->query($sql);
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

    public function info(): array
    {
        $pdo = $this->pdo();
        try {
            $version = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            $version = null;
        }

        return ['driver' => 'odbc', 'version' => $version ?: null, 'form' => null];
    }

    public function close(): void
    {
        $this->pdo = null;
    }

    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        if (! in_array('odbc', PDO::getAvailableDrivers(), true)) {
            throw new NotedException('pms.fidelio_sync.err_no_odbc');
        }
        $dsn = trim($this->config['dsn'] ?? '');
        if ($dsn === '') {
            throw new NotedException('pms.fidelio_sync.err_no_dsn');
        }
        // "FIDELIO" gibi yalnız DSN adı verilirse "DSN=FIDELIO"; sürücü dizesi (Driver=…;Dbq=…) aynen
        $dsn = str_contains($dsn, '=') ? $dsn : 'DSN='.$dsn;

        $pdo = new PDO('odbc:'.$dsn, $this->config['username'] ?? null, $this->config['password'] ?? null,
            // pdo_odbc ATTR_TIMEOUT'u uygulamaz (zararsız bırakıldı); kesin sınır partinin ayrı sürecindedir (pms:fidelio-batch, docs/06 §6.6)
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER, PDO::ATTR_STRINGIFY_FETCHES => true,
                PDO::ATTR_TIMEOUT => max(10, (int) ($this->config['timeout'] ?? 300))]);
        // Tarihler sabit biçimde metin gelsin (saat kayması / gün-ay karışması olmasın), ondalık ayırıcı nokta
        foreach (["NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'", "NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'", "NLS_NUMERIC_CHARACTERS = '.,'"] as $nls) {
            $pdo->exec('ALTER SESSION SET '.$nls);
        }

        return $this->pdo = $pdo;
    }
}
