<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Sync\FidelioSource;
use Illuminate\Support\Facades\DB;

/** Testlerde Fidelio veritabanı yerine (FidelioSyncTest, MigrationCenterTest). */
class FakeFidelioSource implements FidelioSource
{
    public ?int $failAfter = null;

    /** @var list<array<string, mixed>> */
    public array $reservations = [];

    /** @var list<array<string, mixed>> */
    public array $guests = [];

    /** @var list<array<string, mixed>> */
    public array $postings = [];

    /** @var list<array<string, mixed>> PRO_ISV_RESERVATIONREVENUE (folyo arşivi) */
    public array $revenue = [];

    /** @var list<string> okunamayan (ORA-00942) view'lar: postings, revenue */
    public array $missingViews = [];

    /** @var list<array<string, mixed>> profil diliminden sonra açılan profiller (yalnız kimlikle bulunur) */
    public array $lateProfiles = [];

    /** @var list<array<string, mixed>> PRO_GIYKIMBIL */
    public array $identities = [];

    public ?string $closed = null;

    /** @var list<array<string, mixed>> canlı eşitleme penceresi (Geçiş Merkezi) */
    public array $live = [];

    /** @param list<array<string, mixed>> $profiles */
    public function __construct(private readonly array $profiles)
    {
        $this->base = DB::transactionLevel();   // RefreshDatabase'in açtığı işlem taban düzeydir
    }

    /** Okuma anındaki taban işlem düzeyi; üstünde okuma = yazma işlemi içinde Oracle okuması (inceleme Y1) */
    public int $base = 0;

    /** @var list<string> yazma işlemi içinde yapılan okumalar (test bunu boş bekler; ayrıca hata fırlatılır) */
    public array $readsInTransaction = [];

    /** Fidelio okuması hiçbir yazma işlemi açık değilken yapılmalı: işlem içindeyse hata (kilitler yavaş Oracle'ı beklemesin). */
    private function guard(string $what): void
    {
        $level = DB::transactionLevel();
        if ($level > $this->base) {
            $this->readsInTransaction[] = $what;
            throw new \LogicException('Fidelio okuması yazma işlemi içinde: '.$what.' (düzey '.$level.' > '.$this->base.')');
        }
    }

    /** Okunan satır sayısı (parti boyu denetimi) */
    public int $read = 0;

    /** Her parti okumasında bekleme (yavaş parti denemesi) */
    public int $sleepMs = 0;

    /** Sayım ve bağlantı denemesi sayacı */
    public int $counts = 0;

    public int $pings = 0;

    /** @var array{TR: ?string, CS: ?string} */
    public array $charset = ['TR' => 'şğİçöüı', 'CS' => 'WE8ISO8859P9'];

    public function ping(): array
    {
        $this->guard('ping');
        $this->pings++;
        if ($this->failAfter === 0) {
            throw new \RuntimeException('ORA-12541: dinleyici yok');
        }

        return $this->charset;
    }

    public function count(string $entity): int
    {
        $this->guard('count');
        $this->counts++;

        return $entity === 'reservations' ? count(array_unique(array_column($this->reservations, 'RESERVATION_ID'))) : count($this->profiles);
    }

    /** @var list<array<string, mixed>> okunan pencereler (sınamada pencere izlenir) */
    public array $windows = [];

    public function maxId(string $entity): ?string
    {
        $this->guard('maxId');
        $this->missing($entity);
        $column = ['profiles' => 'PROFILE_ID', 'reservations' => 'RESERVATION_ID', 'postings' => 'POSTING_ID', 'revenue' => 'RESERVATION_ID', 'revenue_fa' => 'FA_ID'][$entity];
        $ids = array_map(fn ($r) => (int) $r[$column], array_filter($this->list($entity), fn ($r) => ($r[$column] ?? null) !== null));

        return $ids ? (string) max($ids) : null;
    }

    /** @var list<array<string, mixed>> PRO_ISV_PROMOTIONS */
    public array $promotions = [];

    /** @var list<array<string, mixed>> PRO_ISV_VIRTUALNUMBERS */
    public array $virtualNumbers = [];

    /** @var array<string, list<array<string, mixed>>> room_beds / ooo_beds → oda tipi × gün satırları */
    public array $byDate = ['room_beds' => [], 'ooo_beds' => []];

    /** @var list<array{0: string, 1: string, 2: string}> okunan gün aralıkları */
    public array $dateReads = [];

    public function oldestDate(string $entity, string $before): ?string
    {
        $this->dateReads[] = [$entity, 'oldest', $before];
        if (in_array($entity, $this->missingDate, true)) {
            throw new \RuntimeException('ORA-00942: table or view does not exist');
        }
        if ($this->oldestFails) {
            throw new \RuntimeException($this->oldestFails === 'unsupported' ? 'ORA-00904: "DDATE": invalid identifier' : 'ORA-01013: user requested cancel of current operation');
        }
        $days = array_filter(array_map(fn ($r) => substr((string) $r['DDATE'], 0, 10), $this->byDate[$entity] ?? []), fn ($d) => $d < $before);

        return $days ? min($days) : null;
    }

    /** En eski gün sorgusu hata verir: 'unsupported' (yedek: art arda boş dilim / 1990) ya da 'transient' (parti hatası, yeniden denenir) */
    public string|false $oldestFails = false;

    /** @var list<string> okunamayan (ORA-00942) günlük view'lar */
    public array $missingDate = [];

    public function rowsByDate(string $entity, string $from, string $to): iterable
    {
        $this->dateReads[] = [$entity, $from, $to];
        if (in_array($entity, $this->missingDate, true)) {   // izin verilmemiş view
            throw new \RuntimeException('ORA-00942: table or view does not exist');
        }
        if (($this->failSub[$entity] ?? 0) > 0) {
            $this->failSub[$entity]--;
            throw new \RuntimeException('ORA-03113: end-of-file on communication channel');
        }

        return array_values(array_filter($this->byDate[$entity] ?? [], fn ($r) => substr((string) $r['DDATE'], 0, 10) >= $from && substr((string) $r['DDATE'], 0, 10) < $to));
    }

    /** @var list<array<string, mixed>> PRO_ISV_IND_FAM_LINKS */
    public array $links = [];

    /** @var array<string, int> alt okuma → kalan geçici hata sayısı */
    public array $failSub = [];

    /** Kart view'ı okunamıyor (izin yok) */
    public bool $failCards = false;

    /** @var list<array<string, mixed>> PRO_ISV_MEMBERCARDINFO */
    public array $cards = [];

    /** @var array<string, array<string, mixed>> profil → gelir view'ı özeti (OdbcFidelioSource::statsSql sonucu, kesimden bağımsız) */
    public array $stats = [];

    /** @var list<string> okunan istatistik kesim günleri */
    public array $statsReads = [];

    public function profileStats(array $ids, string $before, array $exclude = []): array
    {
        $this->guard('profileStats');
        $this->statsReads[] = $before;
        if (($this->failSub['stats'] ?? 0) > 0) {
            $this->failSub['stats']--;
            throw new \RuntimeException('ORA-03113: end-of-file on communication channel');
        }

        if ($this->statStays) {   // konaklama başına satırlardan (OdbcFidelioSource gibi: kesimden önce ayrılanlar, RS PMS'tekiler hariç)
            $out = [];
            foreach ($this->statStays as $st) {
                if (! in_array($st['PROFILE_ID'], array_map('strval', $ids), true) || $st['DEP'] >= $before || in_array($st['RESERVATION_ID'], $exclude, true)) {
                    continue;
                }
                $o = &$out[$st['PROFILE_ID']];
                $nights = (int) round((strtotime($st['DEP']) - strtotime($st['ARR'])) / 86400);
                $o = ['PROFILE_ID' => $st['PROFILE_ID'], 'STAYS' => ($o['STAYS'] ?? 0) + 1, 'NIGHTS' => ($o['NIGHTS'] ?? 0) + $nights,
                    'FIRST_STAY' => min($o['FIRST_STAY'] ?? '9999', $st['ARR']), 'LAST_STAY' => max($o['LAST_STAY'] ?? '0000', $st['DEP']),
                    'ROOM_REVENUE' => ($o['ROOM_REVENUE'] ?? 0) + $st['ROOM'], 'OTHER_REVENUE' => ($o['OTHER_REVENUE'] ?? 0) + $st['OTHER']];
                unset($o);
            }

            return array_values($out);
        }

        return array_values(array_filter(array_map(fn ($id) => isset($this->stats[(string) $id]) ? ['PROFILE_ID' => (string) $id] + $this->stats[(string) $id] : null, $ids)));
    }

    public function stayStats(array $reservationIds): array
    {
        $this->guard('stayStats');
        $out = [];
        foreach ($this->statStays as $st) {
            if (in_array((string) $st['RESERVATION_ID'], array_map('strval', $reservationIds), true)) {
                $out[] = ['RESERVATION_ID' => $st['RESERVATION_ID'], 'PROFILE_ID' => $st['PROFILE_ID'], 'NIGHTS' => (int) round((strtotime($st['DEP']) - strtotime($st['ARR'])) / 86400),
                    'FIRST_STAY' => $st['ARR'], 'LAST_STAY' => $st['DEP'], 'ROOM_REVENUE' => $st['ROOM'], 'OTHER_REVENUE' => $st['OTHER']];
            }
        }

        return $out;
    }

    /** @var list<array{PROFILE_ID: string, RESERVATION_ID: string, ARR: string, DEP: string, ROOM: float|int, OTHER: float|int}> konaklama başına gelir */
    public array $statStays = [];

    /** @return array<string, mixed> profil satırı */
    public function rowsOf(string $id): array
    {
        return collect($this->profiles)->firstWhere('PROFILE_ID', $id);
    }

    /** @var list<array{0: int, 1: string}> okunan içerideki misafir listeleri (gün, iş günü) */
    public array $inHouseReads = [];

    public function inHouseIds(int $days, string $businessDate): array
    {
        $this->guard('inHouseIds');
        $this->inHouseReads[] = [$days, $businessDate];
        if ($this->failAfter === 0) {
            throw new \RuntimeException('ORA-12541: dinleyici yok');
        }
        $from = date('Y-m-d', strtotime($businessDate.' -'.$days.' days'));
        $to = date('Y-m-d', strtotime($businessDate.' +2 days'));
        $ids = array_values(array_unique(array_map(fn ($r) => (string) $r['RESERVATION_ID'], array_filter($this->reservations,
            fn ($r) => in_array((int) $r['CALCULATEDSTATUS'], [2, 3, 4, 8], true) && substr((string) $r['ARRIVALDATE'], 0, 10) >= $from && substr((string) $r['ARRIVALDATE'], 0, 10) < $to))));
        rsort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @return list<array<string, mixed>> */
    private function list(string $entity): array
    {
        return match ($entity) {
            'profiles' => $this->profiles, 'reservations' => $this->reservations, 'postings' => $this->postings,
            'revenue' => array_values(array_filter($this->revenue, fn ($r) => (int) ($r['RESERVATION_ID'] ?? 0) > 0)),
            'revenue_fa' => array_values(array_filter($this->revenue, fn ($r) => (int) ($r['RESERVATION_ID'] ?? 0) <= 0 && (int) ($r['FA_ID'] ?? 0) > 0)),
            'revenue_none' => array_values(array_filter($this->revenue, fn ($r) => (int) ($r['RESERVATION_ID'] ?? 0) <= 0 && (int) ($r['FA_ID'] ?? 0) <= 0)),
        };
    }

    private function missing(string $entity): void
    {
        if (in_array(in_array($entity, ['revenue_fa', 'revenue_none'], true) ? 'revenue' : $entity, $this->missingViews, true)) {
            throw new \RuntimeException('ORA-00942: table or view does not exist');
        }
    }

    public int $windowRows = 0;

    /** Bir kez, pencere okunurken çağrılır */
    public ?\Closure $onPage = null;

    public function windowRows(): int
    {
        return $this->windowRows;
    }

    /** OdbcFidelioSource::pageSql ile aynı pencere, süzme ve sıralama, PHP'de. */
    public function page(string $entity, array $window, int $limit): iterable
    {
        $this->guard('page');
        $this->windows[] = $window;
        if ($this->onPage) {   // parti sürerken ekrandan yapılan değişiklik (yarış)
            [$hook, $this->onPage] = [$this->onPage, null];
            $hook();
        }
        if ($this->failAfter === 0) {
            throw new \RuntimeException('ORA-12541: dinleyici yok');
        }
        if ($this->sleepMs > 0) {
            usleep($this->sleepMs * 1000);
        }
        $key = fn ($v) => $v === null || $v === '' ? null : (strlen((string) $v) === 10 ? $v.' 00:00:00' : substr((string) $v, 0, 19));
        $this->missing($entity);
        [$keyColumn, $idColumn] = ['profiles' => ['CREATIONDATE', 'PROFILE_ID'], 'reservations' => ['ARRIVALDATE', 'RESERVATION_ID'], 'postings' => ['POSTING_DATE', 'POSTING_ID'],
            'revenue' => ['DDATE', 'RESERVATION_ID'], 'revenue_fa' => ['DDATE', 'FA_ID'], 'revenue_none' => ['DDATE', 'DETAIL_ID']][$entity];
        $list = $this->list($entity);
        if (in_array($entity, ['revenue', 'revenue_fa'], true)) {   // kimlik başına bir satır (OdbcFidelioSource GROUPED), satırlar sonra
            $list = array_values(array_column(array_map(fn ($r) => [$idColumn => $r[$idColumn], $keyColumn => null], $list), null, $idColumn));
        }
        if ($entity === 'reservations') {   // rezervasyon başına bir satır (gece satırları sonra)
            $list = array_values(array_column(array_map(fn ($r) => ['ARRIVALDATE' => $r['ARRIVALDATE'], 'RESERVATION_ID' => $r['RESERVATION_ID'],
                'CALCULATEDSTATUS' => $r['CALCULATEDSTATUS']], $list), null, 'RESERVATION_ID'));
        }
        $strategy = $window['strategy'];
        $keep = array_values(array_filter($list, function ($r) use ($window, $strategy, $key, $keyColumn, $idColumn) {
            $k = $key($r[$keyColumn] ?? null);
            $id = (int) $r[$idColumn];
            if ($strategy === 'id') {
                $lower = (int) $window['upper'] - (int) $window['span'];
                if (isset($window['floor'])) {
                    $lower = max($lower, (int) $window['floor'] + 1);
                }

                return $id < (int) $window['upper'] && $id >= $lower
                    && (empty($window['null_dates']) ? (empty($window['stop_at']) || $k === null || $k >= $window['stop_at'].' 00:00:00') : $k === null);
            }

            if (! empty($window['rest'])) {   // son pencere: bitişten eski ve tarihi boş
                return $k === null || $k < $window['to'].' 00:00:00';
            }

            return $k !== null && $k >= $window['from'].' 00:00:00' && $k < $window['to'].' 00:00:00'
                && (($window['key'] ?? null) === null || $k < $window['key'] || (isset($window['id']) && $k === $window['key'] && $id < (int) $window['id']));
        }));
        usort($keep, fn ($a, $b) => $strategy === 'date'
            ? [$key($b[$keyColumn] ?? null), (int) ($b[$idColumn] ?? 0)] <=> [$key($a[$keyColumn] ?? null), (int) ($a[$idColumn] ?? 0)]
            : (int) $b[$idColumn] <=> (int) $a[$idColumn]);
        $keep = array_slice($keep, 0, $limit);
        $this->windowRows = count($keep);
        if (in_array($entity, ['revenue', 'revenue_fa'], true)) {
            return $this->rowsByIds($entity, array_map(fn ($r) => (string) $r[$idColumn], $keep));
        }
        if ($entity === 'reservations') {
            $ids = array_flip(array_map(fn ($r) => (string) $r['RESERVATION_ID'], $keep));
            $keep = array_values(array_filter($this->reservations, fn ($r) => isset($ids[(string) $r['RESERVATION_ID']])));
            usort($keep, fn ($a, $b) => [(int) $a['RESERVATION_ID'], $a['DETAIL_DATE']] <=> [(int) $b['RESERVATION_ID'], $b['DETAIL_DATE']]);
        }

        return $this->emit($keep);
    }

    /** @param list<array<string, mixed>> $rows */
    private function emit(array $rows): \Generator
    {
        $n = 0;
        foreach ($rows as $r) {
            if ($this->failAfter !== null && $n >= $this->failAfter) {
                throw new \RuntimeException('ORA-03113: bağlantı koptu');
            }
            $n++;
            $this->read++;
            yield $r;
        }
    }

    /** @var list<array{0: string, 1: int}> kimlik sorguları: varlık, kimlik sayısı */
    public array $byIds = [];

    /** Alt view okunurken (ör. o sırada ekranda "Baştan") @var (\Closure(string): void)|null */
    public ?\Closure $onIds = null;

    public function rowsByIds(string $entity, array $ids): iterable
    {
        $this->guard('rowsByIds');
        $this->byIds[] = [$entity, count($ids)];
        if ($this->onIds) {
            ($this->onIds)($entity);
        }
        if ($entity === 'cards' && $this->failCards) {
            throw new \RuntimeException('ORA-00942: table or view does not exist');
        }
        if (($this->failSub[$entity] ?? 0) > 0) {   // geçici hata (bağlantı koptu) ya da satır tavanı
            $this->failSub[$entity]--;
            throw new \RuntimeException('ORA-03113: end-of-file on communication channel');
        }
        $set = array_flip(array_map('strval', $ids));   // büyük provada (20 bin profil) kimlik başına arama doğrusal kalsın
        if ($entity === 'reservations') {   // OdbcFidelioSource gibi: geceler rezervasyon, gece sırasıyla
            $rows = array_values(array_filter($this->reservations, fn ($r) => isset($set[(string) $r['RESERVATION_ID']])));
            usort($rows, fn ($a, $b) => [(int) $a['RESERVATION_ID'], $a['DETAIL_DATE']] <=> [(int) $b['RESERVATION_ID'], $b['DETAIL_DATE']]);

            yield from $this->emit($rows);

            return;
        }
        [$list, $column] = match ($entity) {
            'profiles' => [array_merge($this->profiles, $this->lateProfiles), 'PROFILE_ID'],
            'guests' => [$this->guests, 'RESERVATION_ID'],
            'balances' => [$this->postings, 'POSTING_RES_ID'],
            'identities' => [$this->identities, 'PROFILE_ID'],
            'promotions' => [$this->promotions, 'RESDETAIL_ID'],
            'virtual_numbers' => [$this->virtualNumbers, 'RESERVATION_ID'],
            'links' => [$this->links, 'PROFILE_ID'],
            'cards' => [$this->cards, 'PROFILE_ID'],
            'revenue' => [$this->list('revenue'), 'RESERVATION_ID'],
            'revenue_fa' => [$this->list('revenue_fa'), 'FA_ID'],
        };
        foreach ($list as $row) {
            if (isset($set[(string) $row[$column]])) {
                yield $row;
            }
        }
    }

    public function live(int $daysAhead, int $changedMinutes): iterable
    {
        $this->guard('live');
        yield from $this->live;
    }

    public function postingsOn(string $date): iterable
    {
        $this->guard('postingsOn');
        foreach ($this->postings as $p) {
            if (substr((string) ($p['POSTING_DATE'] ?? ''), 0, 10) === $date) {
                yield $p;
            }
        }
    }

    /** Okuma sürerken ekrandan yapılan değişiklik (yarış): kesim günü okunurken bir kez çalışır */
    public ?\Closure $onClosed = null;

    public function closedDate(): ?string
    {
        $this->guard('closedDate');
        if ($this->onClosed) {
            [$hook, $this->onClosed] = [$this->onClosed, null];
            $hook();
        }

        return $this->closed;
    }
}
