<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Yavaş Fidelio view'ı (otel ölçümü: PRO_ISV_RESERVATIONREVENUE sorgu başına ~53 sn, 62–100 kimlikte aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti): gerçekten beklemeden,
 * saatle. Rezervasyon partisinin konaklama özeti okuma bütçesinde (READ_BUDGET_SECONDS) bölünür: kesin sınıra (900 sn) varılmaz, parti
 * öldürülüp yeniden denenmez, ilerleme ve veri kaybolmaz; hızlı kaynakla aynı sonuç. Veriler uydurmadır.
 */
class FidelioSlowViewTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    /** Sahte saat (ms) */
    private float $now = 0.0;

    /** Bir konaklama özeti sorgusunun süresi (ms); 0: hızlı */
    private float $queryMs = 0.0;

    /** @var list<int> sorgu başına kimlik sayısı */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->source = new class([['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-01-15 10:00:00', 'NATION' => 'TR', 'COUNTRY' => 'TR', 'ACTIVE_STATUS' => '1']], $test) extends FakeFidelioSource
        {
            public function __construct(array $profiles, private readonly FidelioSlowViewTest $test)
            {
                parent::__construct($profiles);
            }

            public function stayStats(array $reservationIds): array
            {
                $this->test->tick(count($reservationIds));

                return parent::stayStats($reservationIds);
            }
        };
        $this->app->instance(FidelioSource::class, $this->source);
        $this->roomType('DBL', 8);
        $this->rateCode();
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        FidelioSyncService::$clock = fn () => $this->now;
    }

    protected function tearDown(): void
    {
        FidelioSyncService::$clock = null;
        parent::tearDown();
    }

    /** Sahte kaynağın sorgusu: saat sorgu süresi kadar ilerler */
    public function tick(int $ids): void
    {
        $this->queries[] = $ids;
        $this->now += $this->queryMs;
    }

    private function d(int $days): string
    {
        $bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);

        return date('Y-m-d', strtotime($bd." {$days} day"));
    }

    /** Fidelio'da kesimden sonra çıkış yapmış, RS PMS'e gelmemiş $count konaklama (her biri bir gece) */
    private function lateStays(int $first, int $count, bool $spread = false): void
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        [$rows, $stays] = [[], []];
        for ($id = $first; $id < $first + $count; $id++) {
            $arr = $spread ? $this->d(-3 - ($id * 7) % 4) : $this->d(-3);   // tarih aşamasında sıra (geliş, kimlik)
            $rows[] = ['RESERVATION_ID' => (string) $id, 'DETAIL_ID' => $id * 10, 'DETAIL_DATE' => $arr, 'ARRIVALDATE' => $arr, 'DEPARTUREDATE' => $this->d(-2),
                'ROOMNUMBER' => '', 'ROOMTYPE' => 'DBL', 'RATEROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0, 'RATECODE' => 'BAR',
                'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY', 'RATECODEAMOUNT' => '4500',
                'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 6, 'GUESTNAME' => 'KAYA AYSE'];
            $stays[] = ['PROFILE_ID' => '1002', 'RESERVATION_ID' => (string) $id, 'ARR' => $arr, 'DEP' => $this->d(-2), 'ROOM' => 100 + $id % 7, 'OTHER' => 1];
        }
        $this->source->reservations = $rows;
        $this->source->statStays = $stays;
    }

    /** @return list<object> partiler bitene dek (en çok 20); her partinin sonundaki imleç */
    private function batches(int $size, array $cursor = []): array
    {
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['status' => 'done', 'stats_cutoff' => $this->d(-7)]);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')
            ->update(['batch_size' => $size, 'start_batch' => $size, 'max_batch' => $size, 'adaptive' => false] + $cursor);
        $out = [];
        for ($i = 0; $i < 20; $i++) {
            $this->now += 1000;
            $out[] = $c = $sync->runBatch($this->property, 'reservations');
            if (in_array($c->status, ['done', 'paused'], true)) {
                break;
            }
        }

        return $out;
    }

    /** Konaklama özetinden gelen geç konaklamalar ve rezervasyonlar: [sayı, oda geliri toplamı, rezervasyon sayısı] (kimlik aralığı) */
    private function snapshot(int $first, int $count): array
    {
        $late = DB::table('pms_legacy_late_stays')->whereBetween(DB::raw('CAST(reservation_legacy_id AS UNSIGNED)'), [$first, $first + $count - 1]);
        $res = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->whereIn('legacy_id', array_map('strval', range($first, $first + $count - 1)));

        return [(clone $late)->count(), round((float) (clone $late)->sum('room_revenue'), 2), $res->count()];
    }

    public function test_slow_revenue_view_splits_the_reservation_batch_inside_the_budget_without_losing_data(): void
    {
        $this->source->closed = $this->d(-1);
        // Hızlı kaynak: tek parti, 4 sorgu (100'er kimlik)
        $this->lateStays(1000, 350);
        $fast = $this->batches(500);
        $this->assertSame('done', end($fast)->status);
        $this->assertSame([100, 100, 100, 50], $this->queries);
        $expected = $this->snapshot(1000, 350);
        $this->assertSame(350, $expected[0]);

        // Yavaş kaynak: sorgu başına 200 sn (bütçe 450 sn): parti iki sorgudan sonra bölünür, kalan sonraki partide; hata yok, kesin sınıra varılmaz
        app(FidelioSyncService::class)->control($this->property, 'reservations', 'restart');
        [$this->queries, $this->queryMs] = [[], 200_000.0];
        $this->lateStays(2000, 350);
        $slow = $this->batches(500);
        $this->assertSame('done', end($slow)->status);
        $this->assertSame([100, 100, 100, 50], $this->queries, 'her konaklama bir kez okunur');
        $this->assertSame([0], array_values(array_unique(array_map(fn ($c) => (int) $c->failures_in_row, $slow))));
        $this->assertSame([500], array_values(array_unique(array_map(fn ($c) => (int) $c->batch_size, $slow))), 'parti küçülmez');
        $this->assertSame([200, 150], array_values(array_filter(array_map(fn ($c) => (int) $c->last_rows, $slow))));
        $this->assertSame(350, (int) end($slow)->processed);
        $this->assertSame($expected, $this->snapshot(2000, 350), 'hızlı kaynakla aynı sonuç');
    }

    /** Bütçe her partide en az bir sorguya izin verir: sorgu bütçeden uzun sürse de parti ilerler (100'er), döngüye girmez. */
    public function test_a_single_query_longer_than_the_budget_still_moves_forward(): void
    {
        $this->source->closed = $this->d(-1);
        $this->queryMs = 600_000.0;
        $this->lateStays(3000, 250);
        $runs = $this->batches(500);
        $this->assertSame('done', end($runs)->status);
        $this->assertSame([100, 100, 50], array_values(array_filter(array_map(fn ($c) => (int) $c->last_rows, $runs))));
        $this->assertSame([100, 100, 50], $this->queries);
        $this->assertSame([250, 250], array_slice($this->snapshot(3000, 250), 0, 1) + [1 => (int) end($runs)->processed]);
    }

    /** Tarih aşamasında da (geliş, kimlik sırası) bölünen parti okunan en eski rezervasyonun ardından sürer: hiçbiri atlanmaz, iki kez okunmaz. */
    public function test_date_strategy_split_keeps_the_key_order(): void
    {
        $this->source->closed = $this->d(-1);
        $this->queryMs = 200_000.0;
        $this->lateStays(4000, 330, true);
        $runs = $this->batches(500, ['strategy' => 'date', 'phase' => 'dated', 'window_to' => $this->d(1), 'window_days' => 30, 'stop_at' => $this->d(-40)]);
        $this->assertSame('done', end($runs)->status);
        $this->assertSame([200, 130], array_values(array_filter(array_map(fn ($c) => (int) $c->last_rows, $runs))));
        $this->assertSame([100, 100, 100, 30], $this->queries, 'her konaklama bir kez okunur');
        $this->assertSame(330, $this->snapshot(4000, 330)[0]);
    }
}
