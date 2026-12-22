<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Daily\V8LiveSource;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** V8LIVE okumalarının sahtesi: gerçek SQL üretilir ve sınır denetiminden geçer, satırlar bellekten gelir. Veriler uydurmadır. */
class FakeV8LiveSource extends V8LiveSource
{
    /** @var array<string, list<array<string, mixed>>> view → satırlar */
    public array $data = [];

    /** @var list<string> */
    public array $queries = [];

    public ?string $failOn = null;

    private int $level;

    public function __construct()
    {
        parent::__construct(['dsn' => 'TEST', 'schema' => 'PROISV']);
        $this->level = DB::transactionLevel();
    }

    protected function rows(string $sql): array
    {
        OdbcFidelioSource::assertBounded($sql);
        if (DB::transactionLevel() > $this->level) {
            throw new RuntimeException('Yazma işlemi içinde Fidelio okundu.');
        }
        $this->queries[] = $sql;
        preg_match('/FROM V8LIVE\.(\w+) /', $sql, $m) || throw new RuntimeException('V8LIVE dışı okuma: '.$sql);
        if ($this->failOn === $m[1]) {
            throw new RuntimeException('ORA-00942: table or view does not exist');
        }
        $rows = $this->data[$m[1]] ?? [];
        if (preg_match("/(\w+) >= TO_DATE\('([\d-]+)', 'YYYY-MM-DD'\) AND \w+ < TO_DATE\('([\d-]+)'/", $sql, $w)) {
            $rows = array_filter($rows, fn ($r) => substr((string) $r[$w[1]], 0, 10) >= $w[2] && substr((string) $r[$w[1]], 0, 10) < $w[3]);
        }

        return array_values($rows);
    }
}
