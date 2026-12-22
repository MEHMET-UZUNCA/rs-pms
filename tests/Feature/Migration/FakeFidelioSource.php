<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Sync\FidelioSource;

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

    /** @var list<array<string, mixed>> profil diliminden sonra açılan profiller (yalnız kimlikle bulunur) */
    public array $lateProfiles = [];

    /** @var list<array<string, mixed>> PRO_GIYKIMBIL */
    public array $identities = [];

    public ?string $closed = null;

    /** @var list<array<string, mixed>> canlı eşitleme penceresi (Geçiş Merkezi) */
    public array $live = [];

    /** @param list<array<string, mixed>> $profiles */
    public function __construct(private readonly array $profiles) {}

    /** Okunan satır sayısı (parti boyu denetimi) */
    public int $read = 0;

    /** Her parti okumasında bekleme (yavaş parti denemesi) */
    public int $sleepMs = 0;

    /** Sayım ve bağlantı denemesi sayacı */
    public int $counts = 0;

    public int $pings = 0;

    public function ping(): void
    {
        $this->pings++;
        if ($this->failAfter === 0) {
            throw new \RuntimeException('ORA-12541: dinleyici yok');
        }
    }

    public function count(string $entity): int
    {
        $this->counts++;

        return $entity === 'reservations' ? count(array_unique(array_column($this->reservations, 'RESERVATION_ID'))) : count($this->profiles);
    }

    /** OdbcFidelioSource::pageSql ile aynı sıralama ve süzme, PHP'de. */
    public function page(string $entity, string $phase, ?string $afterKey, ?string $afterId, int $limit, ?string $stopAt = null): iterable
    {
        if ($this->sleepMs > 0) {
            usleep($this->sleepMs * 1000);
        }
        $key = fn ($v) => $v === null || $v === '' ? null : (strlen((string) $v) === 10 ? $v.' 00:00:00' : substr((string) $v, 0, 19));
        if ($entity === 'reservations' && $phase === 'in_house') {
            // OdbcFidelioSource gibi: içerideki rezervasyon kimlikleri büyükten küçüğe, imleçten küçük, en çok $limit; sonra bütün geceleri
            $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['RESERVATION_ID'],
                array_filter($this->reservations, fn ($r) => in_array((int) $r['CALCULATEDSTATUS'], [2, 3, 4, 8], true) && ($afterId === null || (int) $r['RESERVATION_ID'] < (int) $afterId)))));
            rsort($ids);
            $ids = array_slice($ids, 0, $limit);
            $rows = array_values(array_filter($this->reservations, fn ($r) => in_array((int) $r['RESERVATION_ID'], $ids, true)));
            usort($rows, fn ($a, $b) => [(int) $a['RESERVATION_ID'], $a['DETAIL_DATE']] <=> [(int) $b['RESERVATION_ID'], $b['DETAIL_DATE']]);

            return $this->emit($rows);
        }
        [$list, $keyColumn, $idColumn] = match ($entity) {
            'profiles' => [$this->profiles, 'CREATIONDATE', 'PROFILE_ID'],
            'reservations' => [array_values(array_column(array_map(fn ($r) => ['ARRIVALDATE' => $r['ARRIVALDATE'], 'RESERVATION_ID' => $r['RESERVATION_ID']], $this->reservations), null, 'RESERVATION_ID')), 'ARRIVALDATE', 'RESERVATION_ID'],
            'postings' => [$this->postings, 'POSTING_DATE', 'POSTING_ID'],
        };
        $undated = $entity === 'profiles' && $phase === 'undated';
        $keep = array_filter($list, function ($r) use ($key, $keyColumn, $idColumn, $undated, $afterKey, $afterId, $stopAt) {
            $k = $key($r[$keyColumn] ?? null);
            $id = (int) $r[$idColumn];
            if ($undated) {
                return $k === null && ($afterId === null || $id < (int) $afterId);
            }

            return $k !== null && ($stopAt === null || $k >= $stopAt.' 00:00:00')
                && ($afterKey === null || $k < $afterKey || ($afterId !== null && $k === $afterKey && $id < (int) $afterId));
        });
        usort($keep, fn ($a, $b) => [$key($b[$keyColumn] ?? null), (int) $b[$idColumn]] <=> [$key($a[$keyColumn] ?? null), (int) $a[$idColumn]]);
        $keep = array_slice($keep, 0, $limit);
        if ($entity === 'reservations') {
            $ids = array_map(fn ($r) => (string) $r['RESERVATION_ID'], $keep);
            $keep = array_values(array_filter($this->reservations, fn ($r) => in_array((string) $r['RESERVATION_ID'], $ids, true)));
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

    public function rowsByIds(string $entity, array $ids): iterable
    {
        $this->byIds[] = [$entity, count($ids)];
        [$list, $column] = match ($entity) {
            'profiles' => [array_merge($this->profiles, $this->lateProfiles), 'PROFILE_ID'],
            'guests' => [$this->guests, 'RESERVATION_ID'],
            'balances' => [$this->postings, 'POSTING_RES_ID'],
            'identities' => [$this->identities, 'PROFILE_ID'],
        };
        foreach ($list as $row) {
            if (in_array((string) $row[$column], array_map('strval', $ids), true)) {
                yield $row;
            }
        }
    }

    public function live(int $daysAhead, int $changedMinutes): iterable
    {
        yield from $this->live;
    }

    public function postingsOn(string $date): iterable
    {
        foreach ($this->postings as $p) {
            if (substr((string) ($p['POSTING_DATE'] ?? ''), 0, 10) === $date) {
                yield $p;
            }
        }
    }

    public function closedDate(): ?string
    {
        return $this->closed;
    }
}
