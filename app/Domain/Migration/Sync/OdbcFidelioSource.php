<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\Sync\Connection\FidelioTransport;
use App\Domain\Migration\Sync\Connection\JdbcTransport;
use App\Domain\Migration\Sync\Connection\OdbcTransport;
use RuntimeException;

/**
 * Fidelio Suite8 (Oracle 19c) veritabanı. SQL üretimi, sınır denetimi ve satır tavanları burada; sorguyu çalıştıran taşıyıcıdır
 * (Connection\FidelioTransport): varsayılan Oracle'ın resmî JDBC thin sürücüsüyle Java köprüsü (JdbcTransport), seçenek ODBC
 * (OdbcTransport, PDO_ODBC). Yalnız okuma (SELECT) yapılır. Sorgular PROISV view'larından (PROISV.PRO_ISV_*): Fidelio'nun dış sistemlere
 * açtığı, sürümden bağımsız görünümler. Sınıf adı geçmişten kalır (ODBC ile başladı).
 */
class OdbcFidelioSource implements FidelioSource
{
    /** Varlık → [view, tarih kolonu, sıra, kimlik kolonu] */
    public const VIEWS = [
        // Tamamlama imleci (docs/06 §6.10): gece promosyonları (gece kimliğiyle) ve sanal dahili numaralar (rezervasyon kimliğiyle)
        'promotions' => ['PRO_ISV_PROMOTIONS', null, 'RESDETAIL_ID, PROM_SHORTDESC', 'RESDETAIL_ID'],
        'virtual_numbers' => ['PRO_ISV_VIRTUALNUMBERS', null, 'RESERVATION_ID, VIRTUALNUMBER', 'RESERVATION_ID'],
        'profiles' => ['PRO_ISV_PROFILEINFO', 'CREATIONDATE', 'PROFILE_ID', 'PROFILE_ID'],
        'reservations' => ['PRO_ISV_RESERVATIONINFO', 'ARRIVALDATE', 'RESERVATION_ID, DETAIL_DATE', 'RESERVATION_ID'],
        'postings' => ['PRO_ISV_POSTINGS', 'POSTING_DATE', 'POSTING_ID', 'POSTING_ID'],
        'guests' => ['PRO_ISV_MULTIGUEST_LIST', null, 'RESERVATION_ID', 'RESERVATION_ID'],
        'balances' => ['PRO_ISV_POSTINGS', null, 'POSTING_RES_ID, POSTING_ID', 'POSTING_RES_ID'],
        // Giriş kimlik bildirimi: TC kimlik no ve uyruk (profil başına en son geliş önce)
        'identities' => ['PRO_GIYKIMBIL', null, 'PROFILE_ID, GELISTARIHI2 DESC', 'PROFILE_ID'],
        // Profil ayrıntısı: bağlı profiller (aile / kişi bağları) ve üyelik kartları (A/R no, IATA, vergi no, sadakat)
        'links' => ['PRO_ISV_IND_FAM_LINKS', null, 'PROFILE_ID, LINKED_PROFILE_ID', 'PROFILE_ID'],
        'cards' => ['PRO_ISV_MEMBERCARDINFO', null, 'PROFILE_ID, CARDROLE', 'PROFILE_ID'],
        // Folyo arşivi (§6.11): gece başına gelir, rezervasyonun ya da (rezervasyonsuz) hesabın bütün satırları bir arada
        'revenue' => ['PRO_ISV_RESERVATIONREVENUE', null, 'RESERVATION_ID, DDATE', 'RESERVATION_ID'],
        'revenue_fa' => ['PRO_ISV_RESERVATIONREVENUE', null, 'FA_ID, DDATE', 'FA_ID'],
        // Ne rezervasyonu ne hesabı olan gelir satırları: tarih pencereleriyle (kimlik yok)
        'revenue_none' => ['PRO_ISV_RESERVATIONREVENUE', null, 'DDATE', 'DDATE'],
    ];

    /** Pencereli sayfa: varlık → [view, tarih kolonu, tarih penceresinde seçilen kolonlar, kimlik kolonu] */
    public const WINDOW = [
        'profiles' => ['PRO_ISV_PROFILEINFO', 'CREATIONDATE', '*', 'PROFILE_ID'],
        'reservations' => ['PRO_ISV_RESERVATIONINFO', 'ARRIVALDATE', 'ARRIVALDATE, RESERVATION_ID', 'RESERVATION_ID'],
        'postings' => ['PRO_ISV_POSTINGS', 'POSTING_DATE', '*', 'POSTING_ID'],
        'revenue' => ['PRO_ISV_RESERVATIONREVENUE', 'DDATE', 'RESERVATION_ID', 'RESERVATION_ID'],
        'revenue_fa' => ['PRO_ISV_RESERVATIONREVENUE', 'DDATE', 'FA_ID', 'FA_ID'],
        'revenue_none' => ['PRO_ISV_RESERVATIONREVENUE', 'DDATE', '*', 'DETAIL_ID'],
    ];

    /** Kimlik sayfası alınıp satırları kimlikle okunan (kimlik başına çok satırlı) varlıklar */
    public const GROUPED = ['reservations', 'revenue', 'revenue_fa'];

    /** Varlığa eklenen süzgeç (pencere ve kimlik sorgusunda): rezervasyonsuz hesabın gelir satırları */
    public const FILTER = ['revenue_fa' => 'NVL(RESERVATION_ID, 0) <= 0', 'revenue_none' => 'NVL(RESERVATION_ID, 0) <= 0 AND NVL(FA_ID, 0) <= 0'];

    /** İçerideki (Fidelio CALCULATEDSTATUS): giriş yapılmış, günübirlik içeride */
    private const IN_HOUSE = 'CALCULATEDSTATUS IN (2, 3, 4, 8)';

    /** Kimlik listesi sorgusunda en çok kimlik (IN listesi küçük kalır; parti 100'ken bir sorgu) */
    public const IDS_PER_QUERY = 100;

    /** Kimlik başına en çok satır (sorgunun ROWNUM tavanı = kimlik sayısı × bu); tavana değilirse sorgu hata verir, parti küçülür */
    public const ROWS_PER_ID = ['promotions' => 20, 'virtual_numbers' => 20, 'profiles' => 1, 'reservations' => 400, 'guests' => 20, 'balances' => 500, 'identities' => 50, 'links' => 50, 'cards' => 50, 'revenue' => 2000, 'revenue_fa' => 4000];

    /** Gün aralığıyla okunan PROISV view'ları (tamamlama imleci): varlık → [view, tarih kolonu]. Oda tipi × gün satırları. */
    public const BY_DATE = ['room_beds' => ['PRO_ISV_DAILY_ROOMBED_RMTYP', 'DDATE'], 'ooo_beds' => ['PRO_ISV_OOOROOMBEDS_ROOMTYPE', 'DDATE']];

    /** Gün aralığı okumasında günde en çok satır (oda tipi başına bir); tavana değilirse aralık ikiye bölünür */
    public const ROWS_PER_DAY = 200;

    /** Canlı eşitleme / içerideki misafir listesinde sorgu başına en çok rezervasyon (tavana değilirse hata, veri kesilmez) */
    public const LIVE_CAP = 5000;

    /** İçerideki misafir sorgusunda geliş aralığı (gün, iş gününden geriye); daha eskiler olağan kimlik pencereleriyle gelir */
    public const IN_HOUSE_DAYS = 60;

    public const POSTINGS_PAGE = 1000;

    private ?FidelioTransport $transport = null;

    /**
     * @param  array{driver?: ?string, host?: ?string, port?: int|string|null, service?: ?string, service_form?: ?string, dsn?: ?string, username?: ?string,
     *     password?: ?string, schema?: ?string, encoding?: ?string, timeout?: ?int}  $config  driver: jdbc (varsayılan) / odbc
     */
    public function __construct(private readonly array $config, ?FidelioTransport $transport = null)
    {
        $this->transport = $transport;
    }

    /**
     * Toplam sayım: tek sınırsız sorgu, yalnız ekrandaki *Toplamı say* düğmesiyle (büyük view'da yavaş olabilir). Bağlantı denemesi,
     * Geçiş Merkezi denetimi ve partiler saymaz.
     */
    public function count(string $entity): int
    {
        $what = $entity === 'reservations' ? 'COUNT(DISTINCT RESERVATION_ID)' : 'COUNT(*)';

        return (int) $this->scalar('SELECT '.$what.' FROM '.$this->table($this->view($entity)[0]));
    }

    /** Hafif bağlantı denemesi: DUAL ve profil view'ından tek satır (sayım yok). */
    public function ping(): array
    {
        $out = ['TR' => null, 'CS' => null];
        foreach ($this->pingSql() as $sql) {
            foreach ($this->fetch($sql) as $row) {
                $out = array_intersect_key($row, $out) + $out;
            }
        }

        return $out;
    }

    /** Türkçe karakter denemesi: ş ğ İ ç ö ü ı (UNISTR: istemci / sunucu karakter kümesinden bağımsız üretilir) */
    public const TR_PROBE = 'şğİçöüı';

    /** @return list<string> */
    public function pingSql(): array
    {
        return ['SELECT 1 AS OK FROM DUAL WHERE ROWNUM <= 1', 'SELECT PROFILE_ID FROM '.$this->table('PRO_ISV_PROFILEINFO').' WHERE ROWNUM <= 1',
            "SELECT TO_CHAR(UNISTR('\\015F\\011F\\0130\\00E7\\00F6\\00FC\\0131')) AS TR FROM DUAL WHERE ROWNUM <= 1",
            "SELECT VALUE AS CS FROM (SELECT VALUE FROM NLS_DATABASE_PARAMETERS WHERE PARAMETER = 'NLS_CHARACTERSET') WHERE ROWNUM <= 1"];
    }

    /**
     * En büyük kimlik (kimlik penceresinin başlangıcı; bir kez okunur). Birincil anahtar indeksinden gelir, canlıda hızlı
     * (PROFILE_ID: 217594). count() gibi korumanın bilinçli istisnasıdır: tek değer döner, satır taramaz.
     */
    public function maxId(string $entity): ?string
    {
        $v = $this->scalar($this->maxIdSql($entity));

        return is_numeric($v) ? (string) (int) $v : null;
    }

    public function maxIdSql(string $entity): string
    {
        [$view, , , $id] = self::WINDOW[$entity] ?? throw new RuntimeException('Bilinmeyen varlık: '.$entity);

        return 'SELECT MAX('.$id.') AS M FROM '.$this->table($view);
    }

    /**
     * Sınırsız okuma koruması: Fidelio'ya giden her satır sorgusunda bir pencere süzgeci (kimlik aralığı, tarih aralığı, kimlik listesi
     * ya da SYSDATE'ten geriye pencere) ve ROWNUM tavanı olmalı (docs/06 §6.6). Yoksa sorgu gönderilmeden reddedilir. Durum süzgeci
     * (CALCULATEDSTATUS) tek başına pencere sayılmaz: indeksi yoksa her seferinde view'ın tamamı taranır.
     */
    public static function assertBounded(string $sql): void
    {
        $window = preg_match('/\b\w+_ID < \d+ AND \w+_ID >= -?\d+/', $sql)                          // kimlik aralığı
            || preg_match("/\\b(\\w+) >= TO_DATE\\('[^']+', '[^']+'\\) AND \\1 < TO_DATE/", $sql)      // tarih aralığı
            || preg_match('/\b\w+_ID IN \(\d/', $sql)                                                  // kimlik listesi
            || preg_match("/\\((\\w+) < TO_DATE\\('[^']+', '[^']+'\\) OR \\1 IS NULL\\) AND NVL\\(\\w+_ID, 0\\) <= 0/", $sql)   // folyo arşivi son penceresi (turda bir kez)
            || preg_match('/\b\w+ >= (TRUNC\()?SYSDATE\)? - /', $sql)                                // canlı / kesim penceresi (SYSDATE'ten geriye)
            || preg_match('/ FROM DUAL WHERE ROWNUM <= 1$|WHERE ROWNUM <= 1$/', $sql);                 // bağlantı denemesi: tek satır
        if (! preg_match('/\bWHERE\b/i', $sql) || ! preg_match('/\bROWNUM\s*<=\s*\d+/i', $sql) || ! $window) {
            throw new RuntimeException('Sınırsız Fidelio sorgusu reddedildi (pencere süzgeci ve ROWNUM gerekli): '.substr($sql, 0, 200));
        }
    }

    /**
     * Bir pencere (docs/06 §6.6). View'ın tamamı hiçbir zaman sıralanmaz: önce pencere süzülür, ORDER BY yalnız pencerenin içinde.
     *  - id: KİMLİK < üst AND KİMLİK >= üst − genişlik (en az taban + 1), büyükten küçüğe; null_dates: yalnız tarihi boş olanlar.
     *  - date: TARİH >= başlangıç AND TARİH < bitiş, pencere içinde (anahtar, kimlik) keyset.
     * Rezervasyon gece başına satırdır: pencere rezervasyon kimliklerini seçer, geceleri sonra kimlikle okunur.
     *
     * @param  array<string, mixed>  $window
     */
    public function page(string $entity, array $window, int $limit): iterable
    {
        $sql = $this->pageSql($entity, $window, $limit);
        $rows = $this->rows($sql);
        $this->windowRows = count($rows);
        if (! in_array($entity, self::GROUPED, true)) {
            return $rows;
        }
        $id = self::WINDOW[$entity][3];
        $ids = array_map(fn ($row) => (string) $row[$id], $rows);

        return $ids ? $this->rowsByIds($entity, $ids) : [];
    }

    private int $windowRows = 0;

    public function windowRows(): int
    {
        return $this->windowRows;
    }

    /** @param array<string, mixed> $window */
    public function pageSql(string $entity, array $window, int $limit): string
    {
        $limit = max(1, min(5000, $limit));
        [$view, $keyColumn, $select, $idColumn] = self::WINDOW[$entity] ?? throw new RuntimeException('Bilinmeyen varlık: '.$entity);
        $table = $this->table($view);
        $int = function ($v, string $what): string {
            $v = (string) $v;
            if (! preg_match('/^-?\d+$/', $v)) {
                throw new RuntimeException('Geçersiz '.$what.': '.$v);
            }

            return $v;
        };
        $group = $entity === 'reservations' ? ' GROUP BY '.$select : '';
        switch ($window['strategy'] ?? null) {
            case 'id':
                $upper = (int) $int($window['upper'] ?? '', 'üst sınır');
                $lower = $upper - max(1, (int) ($window['span'] ?? 200));
                if (isset($window['floor'])) {
                    $lower = max($lower, (int) $int($window['floor'], 'taban') + 1);
                }
                $where = ["{$idColumn} < {$upper} AND {$idColumn} >= {$lower}", ...(isset(self::FILTER[$entity]) ? [self::FILTER[$entity]] : [])];
                if (! empty($window['null_dates'])) {
                    $where[] = "{$keyColumn} IS NULL";
                } elseif (! empty($window['stop_at'])) {
                    $this->checkDate($window['stop_at']);
                    $where[] = "({$keyColumn} >= TO_DATE('{$window['stop_at']}', 'YYYY-MM-DD') OR {$keyColumn} IS NULL)";
                }
                $grouped = in_array($entity, self::GROUPED, true);
                $select = $grouped ? $idColumn : '*';
                $group = $grouped ? ' GROUP BY '.$idColumn : '';

                return 'SELECT * FROM (SELECT '.$select.' FROM '.$table.' WHERE '.implode(' AND ', $where).$group.' ORDER BY '.$idColumn.' DESC) WHERE ROWNUM <= '.$limit;
            case 'date':
                $this->checkDate($window['from'] ?? '');
                $this->checkDate($window['to'] ?? '');
                $where = ["{$keyColumn} >= TO_DATE('{$window['from']}', 'YYYY-MM-DD') AND {$keyColumn} < TO_DATE('{$window['to']}', 'YYYY-MM-DD')"];
                if (! empty($window['rest'])) {   // son pencere: bitişten eski ve tarihi boş satırlar
                    $where = ["({$keyColumn} < TO_DATE('{$window['to']}', 'YYYY-MM-DD') OR {$keyColumn} IS NULL)"];
                }
                if (isset(self::FILTER[$entity])) {
                    $where[] = self::FILTER[$entity];
                }
                if (($key = $window['key'] ?? null) !== null) {
                    $this->checkKey($key);
                    $date = "TO_DATE('{$key}', 'YYYY-MM-DD HH24:MI:SS')";
                    $where[] = isset($window['id'])
                        ? "({$keyColumn} < {$date} OR ({$keyColumn} = {$date} AND {$idColumn} < ".$int($window['id'], 'kimlik').'))'
                        : "{$keyColumn} < {$date}";
                }

                return 'SELECT * FROM (SELECT '.$select.' FROM '.$table.' WHERE '.implode(' AND ', $where).$group." ORDER BY {$keyColumn} DESC, {$idColumn} DESC) WHERE ROWNUM <= ".$limit;
            default:
                throw new RuntimeException('Bilinmeyen pencere: '.json_encode($window));
        }
    }

    public function rowsByIds(string $entity, array $ids): iterable
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => ctype_digit($id))));
        $order = $this->view($entity)[2];
        foreach (array_chunk($ids, self::IDS_PER_QUERY) as $part) {
            yield from self::sortRows($this->readIds($entity, $part), $order);
        }
    }

    public function rowsByDate(string $entity, string $from, string $to): iterable
    {
        try {
            return $this->capped($this->dateSql($entity, $from, $to));
        } catch (RowCapException $e) {
            $days = (int) round((strtotime($to) - strtotime($from)) / 86400);
            if ($days <= 1) {
                throw $e;
            }
            $mid = date('Y-m-d', strtotime($from) + intdiv($days, 2) * 86400);

            return array_merge($this->rowsByDate($entity, $from, $mid), $this->rowsByDate($entity, $mid, $to));
        }
    }

    public function oldestDate(string $entity, string $before): ?string
    {
        $row = $this->rows($this->oldestSql($entity, $before))[0] ?? [];
        $v = trim((string) ($row['OLDEST'] ?? ''));

        return $v === '' ? null : substr($v, 0, 10);
    }

    /** En eski gün: tek satır (MIN), tarih penceresi 1900 → $before; ROWNUM dış sorguda (toplamdan önce kesmesin). */
    public function oldestSql(string $entity, string $before): string
    {
        [$view, $column] = self::BY_DATE[$entity] ?? throw new RuntimeException('Bilinmeyen varlık: '.$entity);
        $this->checkDate($before);

        return 'SELECT * FROM (SELECT MIN('.$column.') AS OLDEST FROM '.$this->table($view)." WHERE {$column} >= TO_DATE('1900-01-01', 'YYYY-MM-DD')"
            ." AND {$column} < TO_DATE('{$before}', 'YYYY-MM-DD')) WHERE ROWNUM <= 1";
    }

    /** [from, to) gün aralığının satırları; ORDER BY yok, ROWNUM tavanı gün × ROWS_PER_DAY (+1: taşmayı gösterir). */
    public function dateSql(string $entity, string $from, string $to): string
    {
        [$view, $column] = self::BY_DATE[$entity] ?? throw new RuntimeException('Bilinmeyen varlık: '.$entity);
        $this->checkDate($from);
        $this->checkDate($to);
        $days = max(1, (int) round((strtotime($to) - strtotime($from)) / 86400));

        return 'SELECT * FROM '.$this->table($view)." WHERE {$column} >= TO_DATE('{$from}', 'YYYY-MM-DD') AND {$column} < TO_DATE('{$to}', 'YYYY-MM-DD')"
            .' AND ROWNUM <= '.($days * self::ROWS_PER_DAY + 1);
    }

    /** Tek kimlikte tavan aşılırsa sayfa sayfa okunan alt view'lar: varlık → [sıralama anahtarları] (NULL'a dayanıklı sıra, ROWNUM aralığı) */
    public const PAGE_KEYS = ['promotions' => ['PROM_SHORTDESC', 'RULE_SHORTDESC', 'LOCAL_AMOUNT'], 'virtual_numbers' => ['VIRTUALNUMBER', 'ISINUSE'],
        'identities' => ['GELISTARIHI2', 'YDET_ID'], 'links' => ['LINKED_PROFILE_ID', 'LINK_TYPE'], 'cards' => ['CARDROLE', 'CARDVALUE'],
        // Gelir: çok gecelik / çok satırlı hesap (ör. kurumsal hesap) satırları; sıra tarih, detay, tutarlar, oluşturma (eş satırlar aynı içerikte)
        'revenue' => ['DDATE', 'DETAIL_ID', 'POSTAMOUNT', 'NETPOSTAMOUNT', 'GROSSROOM', 'RATECODE', 'CREATED_DATE'],
        'revenue_fa' => ['DDATE', 'DETAIL_ID', 'POSTAMOUNT', 'NETPOSTAMOUNT', 'GROSSROOM', 'RATECODE', 'CREATED_DATE']];

    /** Sayfa büyüklüğü (tek kimliğin alt satırları) */
    public const SUB_PAGE = 200;

    /**
     * Kimlik listesinin satırları. Satır tavanına değilirse liste ikiye bölünüp yeniden okunur; tek kimlik tavanı aşıyorsa (çok bağlı
     * acenta, çok gelişli misafir, uzun süreli hesap) kimlik bildirimi / bağ / kart / gelir satırları anahtar sırasıyla sayfa sayfa okunur:
     * bütün satırlar ham kayda (gelirde arşive) girer ve her satırın plakası yazılır (inceleme Dev3-4; eskiden kimlik bildiriminde yalnız ilk
     * satır okunuyordu).
     * Başka varlıkta tek kimlik tavanı aşarsa hata kalır (parti yeniden denenir, sonra duraklar; veri sessizce kesilmez).
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    protected function readIds(string $entity, array $ids): array
    {
        try {
            return $this->capped($this->idsSql($entity, $ids));
        } catch (RowCapException $e) {
            if (count($ids) > 1) {
                $half = (int) ceil(count($ids) / 2);

                return array_merge($this->readIds($entity, array_slice($ids, 0, $half)), $this->readIds($entity, array_slice($ids, $half)));
            }
            if (! isset(self::PAGE_KEYS[$entity])) {
                throw $e;
            }
            $out = [];
            $offset = 0;
            do {
                $page = array_map(function ($r) {
                    unset($r['PAGE_RN']);

                    return $r;
                }, $this->rows($this->subPageSql($entity, $ids[0], $offset)));
                array_push($out, ...$page);
                $offset += count($page);
            } while (count($page) === self::SUB_PAGE);

            return $out;
        }
    }

    /** Tek kimliğin alt satırlarından bir sayfa: yalnız o kimlik süzülür, ORDER BY yalnız onun satırlarında. */
    public function subPageSql(string $entity, string $id, int $offset): string
    {
        [$view, , , $idColumn] = $this->view($entity);
        $keys = self::PAGE_KEYS[$entity] ?? throw new RuntimeException('Sayfalanamaz: '.$entity);
        if (in_array($entity, ['revenue', 'revenue_fa'], true)) {   // gelirde bütün kolonlar: sayfa sınırında eşit sıralı farklı satır kalmaz
            $keys = array_keys(LegacyFolio::REVENUE_COLUMNS);
        }
        if (! ctype_digit($id)) {
            throw new RuntimeException('Geçersiz kimlik: '.$id);
        }
        // Oracle boş metni NULL sayar: anahtar karşılaştırması (k > '') satır vermezdi. Sıra NULL'a dayanıklı ifadeyle, sayfa ROWNUM
        // aralığıyla (iç içe ROWNUM: 19c OFFSET bilir ama sorgular sürümden bağımsız kalsın); eş anahtarlı satırlar da sayfa sınırında kaybolmaz.
        $order = implode(', ', array_map(fn ($k) => 'NVL(TO_CHAR('.$k.'), CHR(1))', $keys));
        $hi = $offset + self::SUB_PAGE;

        $filter = isset(self::FILTER[$entity]) ? ' AND '.self::FILTER[$entity] : '';

        return 'SELECT * FROM (SELECT T.*, ROWNUM AS PAGE_RN FROM (SELECT * FROM '.$this->table($view).' WHERE '.$idColumn.' IN ('.$id.')'.$filter
            .' ORDER BY '.$order.') T WHERE ROWNUM <= '.$hi.') WHERE PAGE_RN > '.$offset;
    }

    /**
     * Kimlik listesinin satırları PHP'de sıralanır (Oracle'da ORDER BY yok): "KOLON [DESC], ..." sırası; sayısal kolonlar sayı olarak,
     * Fidelio tarihleri metin olarak (YYYY-MM-DD... biçimi sıralanabilir).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function sortRows(array $rows, string $order): array
    {
        $keys = array_map(fn ($part) => preg_split('/\s+/', trim($part)), explode(',', $order));
        usort($rows, function ($a, $b) use ($keys) {
            foreach ($keys as $k) {
                [$x, $y] = [$a[$k[0]] ?? null, $b[$k[0]] ?? null];
                $cmp = is_numeric($x) && is_numeric($y) ? (float) $x <=> (float) $y : strcmp((string) $x, (string) $y);
                if ($cmp !== 0) {
                    return strtoupper($k[1] ?? '') === 'DESC' ? -$cmp : $cmp;
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * Kimlik listesi sorgusu: yalnız bu kimlikler (en çok IDS_PER_QUERY), ORDER BY yok (sıra PHP'de), ROWNUM tavanı kimlik × ROWS_PER_ID.
     *
     * @param  list<string>  $ids
     */
    public function idsSql(string $entity, array $ids): string
    {
        [$view, , , $idColumn] = $this->view($entity);
        $ids = array_values(array_filter(array_map('strval', $ids), fn ($id) => ctype_digit($id)));
        if (! $ids || count($ids) > self::IDS_PER_QUERY) {
            throw new RuntimeException('Kimlik listesi boş ya da '.self::IDS_PER_QUERY.'\'den uzun.');
        }

        return 'SELECT * FROM '.$this->table($view).' WHERE '.$idColumn.' IN ('.implode(', ', $ids).')'
            .(isset(self::FILTER[$entity]) ? ' AND '.self::FILTER[$entity] : '').' AND ROWNUM <= '.(count($ids) * (self::ROWS_PER_ID[$entity] ?? 50) + 1);   // +1: tavana değen satır taşmayı gösterir
    }

    /**
     * İçerideki misafirlerin rezervasyon kimlikleri, bir kez (sayfa sayfa yeniden taranmaz). Durum süzgecinin yanında seçici bir geliş
     * aralığı vardır: iş gününden $days gün öncesinden yarına dek gelenler. Daha önce gelmiş uzun konaklamalar kaybolmaz, olağan kimlik
     * pencereleriyle gelir. ORDER BY yok; sıra PHP'de.
     *
     * @return list<string>
     */
    public function inHouseIds(int $days, string $businessDate): array
    {
        $ids = [];
        foreach ($this->fetchCapped($this->inHouseSql($days, $businessDate)) as $row) {
            $ids[] = (string) $row['RESERVATION_ID'];
        }
        $ids = array_values(array_unique($ids));
        rsort($ids, SORT_NUMERIC);

        return $ids;
    }

    public function inHouseSql(int $days, string $businessDate): string
    {
        $this->checkDate($businessDate);
        $from = date('Y-m-d', strtotime($businessDate.' -'.max(0, $days).' days'));
        $to = date('Y-m-d', strtotime($businessDate.' +2 days'));

        return 'SELECT * FROM (SELECT RESERVATION_ID FROM '.$this->table('PRO_ISV_RESERVATIONINFO')
            ." WHERE ARRIVALDATE >= TO_DATE('{$from}', 'YYYY-MM-DD') AND ARRIVALDATE < TO_DATE('{$to}', 'YYYY-MM-DD') AND ".self::IN_HOUSE
            .' GROUP BY RESERVATION_ID) WHERE ROWNUM <= '.(self::LIVE_CAP + 1);
    }

    /**
     * Canlı eşitleme: dört ayrı, her biri kendi aralığıyla süzülen sorgu (tek bir OR süzgeci indeks kullanamaz, view'ı tarar):
     * içerideki misafirler (geliş son IN_HOUSE_DAYS gün), dün–N gün gelişler, dün–N gün çıkışlar, son dakikalarda değişenler.
     * Kimlikler PHP'de birleşir, geceler kimlik listesiyle okunur. Her sorgu tavanlıdır (LIVE_CAP).
     */
    public function live(int $daysAhead, int $changedMinutes): iterable
    {
        $ids = [];
        foreach ($this->liveSql($daysAhead, $changedMinutes) as $sql) {
            foreach ($this->fetchCapped($sql) as $row) {
                $ids[(string) $row['RESERVATION_ID']] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);

        return $ids ? $this->rowsByIds('reservations', array_map('strval', $ids)) : [];
    }

    /** @return list<string> */
    public function liveSql(int $daysAhead, int $changedMinutes): array
    {
        $days = max(0, $daysAhead) + 1;
        $minutes = max(1, $changedMinutes);
        $table = $this->table('PRO_ISV_RESERVATIONINFO');
        $wrap = fn (string $where) => 'SELECT * FROM (SELECT RESERVATION_ID FROM '.$table.' WHERE '.$where.' GROUP BY RESERVATION_ID) WHERE ROWNUM <= '.(self::LIVE_CAP + 1);

        // Sabit SYSDATE sınırları: PROISV view'ında indeks kullanılsın diye alt sorgu yok
        return [
            $wrap('ARRIVALDATE >= TRUNC(SYSDATE) - '.self::IN_HOUSE_DAYS.' AND ARRIVALDATE < TRUNC(SYSDATE) + 2 AND '.self::IN_HOUSE),
            $wrap("ARRIVALDATE >= TRUNC(SYSDATE) - 1 AND ARRIVALDATE < TRUNC(SYSDATE) + {$days}"),
            $wrap("DEPARTUREDATE >= TRUNC(SYSDATE) - 1 AND DEPARTUREDATE < TRUNC(SYSDATE) + {$days}"),
            $wrap("LASTUPDATETIME >= SYSDATE - {$minutes} / 1440"),
        ];
    }

    /**
     * Profil başına Fidelio konaklama / gelir özeti (PRO_ISV_RESERVATIONINFO değil gelir view'ı, kimlik listesiyle, profil başına tek satır):
     * kesim gününden önce ayrılan konaklamalar (bunlar rezervasyon olarak aktarılmaz; sonrakiler RS PMS'te sayılır, çift sayım olmaz).
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function profileStats(array $ids, string $before, array $exclude = []): array
    {
        $out = [];
        $exclude = array_values(array_unique(array_filter(array_map('strval', $exclude), 'ctype_digit')));
        foreach (array_chunk(array_values(array_filter(array_map('strval', $ids), 'ctype_digit')), self::IDS_PER_QUERY) as $part) {
            $rows = [];
            foreach ($this->fetchCapped($this->statsSql($part, $before)) as $row) {
                $rows[(string) $row['PROFILE_ID']] = $row;
            }
            // RS PMS'te olan konaklamalar (kesimden önce ayrılmış ama aktarılmış): aynı özet yalnız onlar için okunup düşülür.
            // İlk / son konaklama düşülmez: RS PMS'teki aynı konaklama birleşik istatistikte aynı tarihi verir.
            foreach (array_chunk($exclude, self::IDS_PER_QUERY) as $res) {
                foreach ($this->fetchCapped($this->statsSql($part, $before, $res)) as $minus) {
                    $p = (string) $minus['PROFILE_ID'];
                    if (! isset($rows[$p])) {
                        continue;
                    }
                    foreach (['STAYS', 'NIGHTS', 'ROOM_REVENUE', 'OTHER_REVENUE'] as $k) {
                        $rows[$p][$k] = (float) ($rows[$p][$k] ?? 0) - (float) ($minus[$k] ?? 0);
                    }
                    if ($rows[$p]['STAYS'] <= 0) {
                        unset($rows[$p]);
                    }
                }
            }
            array_push($out, ...array_values($rows));
        }

        return $out;
    }

    /** @param list<string> $ids */
    public function statsSql(array $ids, string $before, array $reservations = []): string
    {
        $this->checkDate($before);
        $ids = array_values(array_filter(array_map('strval', $ids), 'ctype_digit'));
        if (! $ids || count($ids) > self::IDS_PER_QUERY) {
            throw new RuntimeException('Kimlik listesi boş ya da '.self::IDS_PER_QUERY.'\'den uzun.');
        }
        $other = 'NVL(GROSSFB, 0) + NVL(GROSSMINIBAR, 0) + NVL(GROSSTELEPHONE, 0) + NVL(GROSSMISC, 0)';
        $reservations = array_values(array_filter(array_map('strval', $reservations), 'ctype_digit'));
        if (count($reservations) > self::IDS_PER_QUERY) {
            throw new RuntimeException('Rezervasyon listesi '.self::IDS_PER_QUERY.'\'den uzun.');
        }
        $only = $reservations ? ' AND RESERVATION_ID IN ('.implode(', ', $reservations).')' : '';

        return 'SELECT * FROM (SELECT PROFILE_ID, COUNT(DISTINCT RESERVATION_ID) AS STAYS, COUNT(*) AS NIGHTS,'
            ." TO_CHAR(MIN(ARRDATE), 'YYYY-MM-DD') AS FIRST_STAY, TO_CHAR(MAX(DEPDATE), 'YYYY-MM-DD') AS LAST_STAY,"
            ." SUM(NVL(GROSSROOM, 0)) AS ROOM_REVENUE, SUM({$other}) AS OTHER_REVENUE FROM ".$this->table('PRO_ISV_RESERVATIONREVENUE')
            .' WHERE PROFILE_ID IN ('.implode(', ', $ids).')'.$only." AND DEPDATE < TO_DATE('{$before}', 'YYYY-MM-DD') GROUP BY PROFILE_ID)"
            .' WHERE ROWNUM <= '.(count($ids) + 1);
    }

    public function stayStats(array $reservationIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map('strval', $reservationIds), 'ctype_digit'))), self::IDS_PER_QUERY) as $part) {
            array_push($out, ...iterator_to_array($this->fetchCapped($this->stayStatsSql($part)), false));
        }

        return $out;
    }

    /** @param list<string> $reservations */
    public function stayStatsSql(array $reservations): string
    {
        $reservations = array_values(array_filter(array_map('strval', $reservations), 'ctype_digit'));
        if (! $reservations || count($reservations) > self::IDS_PER_QUERY) {
            throw new RuntimeException('Rezervasyon listesi boş ya da '.self::IDS_PER_QUERY.'\'den uzun.');
        }
        $other = 'NVL(GROSSFB, 0) + NVL(GROSSMINIBAR, 0) + NVL(GROSSTELEPHONE, 0) + NVL(GROSSMISC, 0)';

        return 'SELECT * FROM (SELECT RESERVATION_ID, MIN(PROFILE_ID) AS PROFILE_ID, COUNT(*) AS NIGHTS,'
            ." TO_CHAR(MIN(ARRDATE), 'YYYY-MM-DD') AS FIRST_STAY, TO_CHAR(MAX(DEPDATE), 'YYYY-MM-DD') AS LAST_STAY,"
            ." SUM(NVL(GROSSROOM, 0)) AS ROOM_REVENUE, SUM({$other}) AS OTHER_REVENUE FROM ".$this->table('PRO_ISV_RESERVATIONREVENUE')
            .' WHERE RESERVATION_ID IN ('.implode(', ', $reservations).') GROUP BY RESERVATION_ID)'
            .' WHERE ROWNUM <= '.(count($reservations) + 1);
    }

    /** Mutabakat: günün kayıtları, POSTING_ID sırasıyla sayfa sayfa. */
    public function postingsOn(string $date): iterable
    {
        $after = null;
        do {
            $n = 0;
            foreach ($this->fetch($this->postingsSql($date, $after, self::POSTINGS_PAGE)) as $row) {
                $n++;
                $after = (string) $row['POSTING_ID'];
                yield $row;
            }
        } while ($n === self::POSTINGS_PAGE);
    }

    public function postingsSql(string $date, ?string $afterId, int $limit): string
    {
        $this->checkDate($date);
        if ($afterId !== null && ! ctype_digit($afterId)) {
            throw new RuntimeException('Geçersiz kimlik: '.$afterId);
        }

        return 'SELECT * FROM (SELECT * FROM '.$this->table('PRO_ISV_POSTINGS')
            ." WHERE POSTING_DATE >= TO_DATE('{$date}', 'YYYY-MM-DD') AND POSTING_DATE < TO_DATE('{$date}', 'YYYY-MM-DD') + 1"
            .($afterId !== null ? " AND POSTING_ID > {$afterId}" : '').' ORDER BY POSTING_ID) WHERE ROWNUM <= '.max(1, min(5000, $limit));
    }

    /**
     * Fidelio'nun son kapanan günü: gün sonunda (ertesi gün, bilgisayar tarihi > gün) yazılan oda ücretinin (DC 100) en büyük tarihi.
     * Son 7 gün sabit SYSDATE sınırıyla okunur (PROISV view'ına alt sorgu indirilemez, indeks kullanılsın diye).
     */
    public function closedDate(): ?string
    {
        $v = null;
        foreach ($this->fetch($this->closedSql()) as $row) {
            $v = $row['D'] ?? null;
        }

        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    /** Son 7 gün, en çok 50.000 satır taranır (tek satır sonuç). */
    public function closedSql(): string
    {
        return "SELECT TO_CHAR(MAX(TRUNC(POSTING_DATE)), 'YYYY-MM-DD') AS D FROM ".$this->table('PRO_ISV_POSTINGS')
            .' WHERE POSTING_DC_NUMBER = 100 AND POSTING_DATE >= TRUNC(SYSDATE) - 7 AND POSTING_PCDATE >= TRUNC(POSTING_DATE) + 1 AND ROWNUM <= 50000';
    }

    /**
     * Tavanlı okuma: tavana değilirse (kimlik başına beklenenden çok satır) hata verir; veri sessizce kesilmez, parti küçülüp yeniden denenir.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function fetchCapped(string $sql): \Generator
    {
        yield from $this->capped($sql);
    }

    /** @return list<array<string, mixed>> */
    protected function capped(string $sql): array
    {
        $cap = preg_match('/ROWNUM <= (\d+)$/', $sql, $m) ? (int) $m[1] : PHP_INT_MAX;
        $rows = $this->rows($sql);
        if (count($rows) >= $cap) {
            throw new RowCapException('Fidelio sorgusu satır tavanına değdi ('.$cap.'); parti küçültülüp yeniden denenecek.');
        }

        return $rows;
    }

    /**
     * Sorgunun bütün satırları (sınır denetimiyle). Testte alt sınıf yerine koyar.
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql): array
    {
        return iterator_to_array($this->fetch($sql), false);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function fetch(string $sql): \Generator
    {
        self::assertBounded($sql);
        yield from $this->transport()->select($sql);
    }

    /** Tek değerlik sorgu (sayım, en büyük kimlik): sınır denetiminin bilinçli istisnası, tek satır döner. */
    private function scalar(string $sql): mixed
    {
        foreach ($this->transport()->select($sql) as $row) {
            return array_values($row)[0] ?? null;
        }

        return null;
    }

    /** Bağlantı bilgisi (bağlanır): sürücü, veritabanı sürümü, bağlanılan biçim (servis adı / SID) */
    public function transportInfo(): array
    {
        return $this->transport()->info();
    }

    public function transport(): FidelioTransport
    {
        return $this->transport ??= ($this->config['driver'] ?? 'jdbc') === 'odbc'
            ? new OdbcTransport($this->config)
            : JdbcTransport::fromSettings($this->config);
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
}
