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
    /** Varlık → [view, tarih kolonu, sıra, kimlik kolonu] */
    public const VIEWS = [
        'profiles' => ['PRO_ISV_PROFILEINFO', 'CREATIONDATE', 'PROFILE_ID', 'PROFILE_ID'],
        'reservations' => ['PRO_ISV_RESERVATIONINFO', 'ARRIVALDATE', 'RESERVATION_ID, DETAIL_DATE', 'RESERVATION_ID'],
        'postings' => ['PRO_ISV_POSTINGS', 'POSTING_DATE', 'POSTING_ID', 'POSTING_ID'],
        'guests' => ['PRO_ISV_MULTIGUEST_LIST', null, 'RESERVATION_ID', 'RESERVATION_ID'],
        'balances' => ['PRO_ISV_POSTINGS', null, 'POSTING_RES_ID, POSTING_ID', 'POSTING_RES_ID'],
        // Giriş kimlik bildirimi: TC kimlik no ve uyruk (profil başına en son geliş önce)
        'identities' => ['PRO_GIYKIMBIL', null, 'PROFILE_ID, GELISTARIHI2 DESC', 'PROFILE_ID'],
    ];

    /** İçerideki (Fidelio CALCULATEDSTATUS): giriş yapılmış, günübirlik içeride */
    private const IN_HOUSE = 'CALCULATEDSTATUS IN (2, 3, 4, 8)';

    private ?PDO $pdo = null;

    /** @param array{dsn: string, username?: ?string, password?: ?string, schema?: ?string, encoding?: ?string, timeout?: ?int} $config */
    public function __construct(private readonly array $config) {}

    public function count(string $entity): int
    {
        $what = $entity === 'reservations' ? 'COUNT(DISTINCT RESERVATION_ID)' : 'COUNT(*)';

        return (int) $this->pdo()->query('SELECT '.$what.' FROM '.$this->table($this->view($entity)[0]))->fetchColumn();
    }

    public function page(string $entity, string $phase, ?string $afterKey, ?string $afterId, int $limit, ?string $stopAt = null): iterable
    {
        $sql = $this->pageSql($entity, $phase, $afterKey, $afterId, $limit, $stopAt);
        if ($entity !== 'reservations' || $phase === 'in_house') {
            return $this->fetch($sql);
        }
        // Rezervasyon gece başına satırdır: önce sıradaki $limit rezervasyonun anahtarları, sonra bütün geceleri
        $ids = [];
        foreach ($this->fetch($sql) as $row) {
            $ids[] = (string) $row['RESERVATION_ID'];
        }

        return $ids ? $this->rowsByIds('reservations', $ids) : [];
    }

    /**
     * Oracle 10.2 uyumlu keyset sayfası (FETCH FIRST / OFFSET yok): iç sorgu sıralar, dış sorgu ROWNUM ile keser. Anahtar ve kimlik
     * metne gömülmeden önce biçimce denetlenir (tarih Y-m-d H:i:s, kimlik yalnız rakam, sayı tam sayı).
     */
    public function pageSql(string $entity, string $phase, ?string $afterKey, ?string $afterId, int $limit, ?string $stopAt = null): string
    {
        $limit = max(1, min(5000, $limit));
        $this->checkKey($afterKey);
        if ($afterId !== null && ! ctype_digit($afterId)) {
            throw new RuntimeException('Geçersiz kimlik: '.$afterId);
        }
        $this->checkDate($stopAt);
        $date = fn (string $v) => "TO_DATE('{$v}', 'YYYY-MM-DD HH24:MI:SS')";
        [$view, $keyColumn, $select, $idColumn] = match ($entity) {
            'profiles' => ['PRO_ISV_PROFILEINFO', 'CREATIONDATE', '*', 'PROFILE_ID'],
            'reservations' => ['PRO_ISV_RESERVATIONINFO', 'ARRIVALDATE', 'ARRIVALDATE, RESERVATION_ID', 'RESERVATION_ID'],
            'postings' => ['PRO_ISV_POSTINGS', 'POSTING_DATE', '*', 'POSTING_ID'],
            default => throw new RuntimeException('Bilinmeyen varlık: '.$entity),
        };
        $table = $this->table($view);
        if ($entity === 'reservations' && $phase === 'in_house') {
            return 'SELECT * FROM '.$table.' WHERE '.self::IN_HOUSE.' ORDER BY RESERVATION_ID, DETAIL_DATE';
        }
        if ($entity === 'profiles' && $phase === 'undated') {
            $where = ["{$keyColumn} IS NULL"];
            if ($afterId !== null) {
                $where[] = "{$idColumn} < {$afterId}";
            }
            $order = "{$idColumn} DESC";
        } else {
            $where = ["{$keyColumn} IS NOT NULL"];
            if ($afterKey !== null) {
                $where[] = $afterId !== null
                    ? "({$keyColumn} < {$date($afterKey)} OR ({$keyColumn} = {$date($afterKey)} AND {$idColumn} < {$afterId}))"
                    : "{$keyColumn} < {$date($afterKey)}";
            }
            if ($stopAt !== null) {
                $where[] = "{$keyColumn} >= TO_DATE('{$stopAt}', 'YYYY-MM-DD')";
            }
            $order = "{$keyColumn} DESC, {$idColumn} DESC";
        }
        // Rezervasyonda gece başına satır: anahtar başına bir satır (GROUP BY), sonra geceler kimlikle okunur
        $group = $entity === 'reservations' ? ' GROUP BY ARRIVALDATE, RESERVATION_ID' : '';

        return 'SELECT * FROM (SELECT '.$select.' FROM '.$table.' WHERE '.implode(' AND ', $where).$group.' ORDER BY '.$order.') WHERE ROWNUM <= '.$limit;
    }

    public function rowsByIds(string $entity, array $ids): iterable
    {
        [$view, , $order, $idColumn] = $this->view($entity);
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => ctype_digit($id))));
        foreach (array_chunk($ids, 500) as $part) {   // Oracle IN listesi en çok 1000
            yield from $this->fetch('SELECT * FROM '.$this->table($view).' WHERE '.$idColumn.' IN ('.implode(', ', $part).') ORDER BY '.$order);
        }
    }

    public function live(int $daysAhead, int $changedMinutes): iterable
    {
        $days = max(0, $daysAhead) + 1;
        $minutes = max(1, $changedMinutes);
        // Sabit SYSDATE sınırları: PROISV view'ında indeks kullanılsın diye alt sorgu yok
        $where = ' WHERE '.self::IN_HOUSE
            ." OR (ARRIVALDATE >= TRUNC(SYSDATE) - 1 AND ARRIVALDATE < TRUNC(SYSDATE) + {$days})"
            ." OR (DEPARTUREDATE >= TRUNC(SYSDATE) - 1 AND DEPARTUREDATE < TRUNC(SYSDATE) + {$days})"
            ." OR LASTUPDATETIME >= SYSDATE - {$minutes} / 1440";

        return $this->fetch('SELECT * FROM '.$this->table('PRO_ISV_RESERVATIONINFO').$where.' ORDER BY RESERVATION_ID, DETAIL_DATE');
    }

    public function postingsOn(string $date): iterable
    {
        $this->checkDate($date);

        return $this->fetch('SELECT * FROM '.$this->table('PRO_ISV_POSTINGS')
            ." WHERE POSTING_DATE >= TO_DATE('{$date}', 'YYYY-MM-DD') AND POSTING_DATE < TO_DATE('{$date}', 'YYYY-MM-DD') + 1 ORDER BY POSTING_ID");
    }

    /**
     * Fidelio'nun son kapanan günü: gün sonunda (ertesi gün, bilgisayar tarihi > gün) yazılan oda ücretinin (DC 100) en büyük tarihi.
     * Son 7 gün sabit SYSDATE sınırıyla okunur (PROISV view'ına alt sorgu indirilemez, indeks kullanılsın diye).
     */
    public function closedDate(): ?string
    {
        $v = $this->pdo()->query("SELECT TO_CHAR(MAX(TRUNC(POSTING_DATE)), 'YYYY-MM-DD') AS D FROM ".$this->table('PRO_ISV_POSTINGS')
            .' WHERE POSTING_DC_NUMBER = 100 AND POSTING_DATE >= TRUNC(SYSDATE) - 7 AND POSTING_PCDATE >= TRUNC(POSTING_DATE) + 1')->fetchColumn();

        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function fetch(string $sql): \Generator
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

    private function checkDate(?string $d): void
    {
        if ($d !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            throw new RuntimeException('Geçersiz tarih: '.$d);
        }
    }

    private function checkKey(?string $k): void
    {
        if ($k !== null && ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $k)) {
            throw new RuntimeException('Geçersiz anahtar: '.$k);
        }
    }

    /** @return array{0: string, 1: ?string, 2: string, 3: string} */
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

        $pdo = new PDO('odbc:'.$dsn, $this->config['username'] ?? null, $this->config['password'] ?? null,
            // Sorgu zaman aşımı (sürücü destekliyorsa; yavaş Fidelio veritabanında parti asılı kalmasın, docs/06 §6.6)
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER, PDO::ATTR_STRINGIFY_FETCHES => true,
                PDO::ATTR_TIMEOUT => max(10, (int) ($this->config['timeout'] ?? 300))]);
        // Tarihler sabit biçimde metin gelsin (saat kayması / gün-ay karışması olmasın), ondalık ayırıcı nokta
        foreach (["NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'", "NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'", "NLS_NUMERIC_CHARACTERS = '.,'"] as $nls) {
            $pdo->exec('ALTER SESSION SET '.$nls);
        }

        return $this->pdo = $pdo;
    }
}
