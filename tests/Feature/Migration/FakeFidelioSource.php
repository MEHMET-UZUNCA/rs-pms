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

    public function count(string $entity): int
    {
        return count($this->profiles);
    }

    public function rows(string $entity, ?string $from, ?string $to, ?string $cutoff = null): iterable
    {
        $n = 0;
        $inRange = fn (?string $d) => $from === null && $to === null ? $d === null : ($d !== null && $d >= $from && $d < $to);
        foreach ($entity === 'profiles' ? $this->profiles : $this->reservations as $p) {
            if ($entity === 'profiles') {
                $in = $inRange($p['CREATIONDATE'] ? substr($p['CREATIONDATE'], 0, 10) : null);
            } else {
                $inHouse = in_array((int) $p['CALCULATEDSTATUS'], [2, 3, 4, 8], true);
                $in = $from === null && $to === null ? $inHouse : ($inRange($p['ARRIVALDATE']) && ($p['DEPARTUREDATE'] >= $cutoff || $inHouse));
            }
            if (! $in) {
                continue;
            }
            if ($this->failAfter !== null && $n >= $this->failAfter) {
                throw new \RuntimeException('ORA-03113: bağlantı koptu');
            }
            $n++;
            yield $p;
        }
    }

    public function rowsByIds(string $entity, array $ids): iterable
    {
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
