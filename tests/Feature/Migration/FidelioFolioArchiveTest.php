<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Domain\Migration\Sync\RowCapException;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Folyo arşivi (docs/06 §6.11): PRO_ISV_POSTINGS ve PRO_ISV_RESERVATIONREVENUE bütün kolonlarıyla tipli, salt okunur arşiv tablolarına; RS PMS
 * folyosuna, defterine, gelirine karışmaz. Ayrı imleç: rezervasyon aktarımı bitmeden başlamaz; kimlik pencereleriyle
 * en büyükten küçüğe, tekil, duraklat / sürdür. Veriler uydurmadır.
 */
class FidelioFolioArchiveTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([]);
        $this->app->instance(FidelioSource::class, $this->source);
        app(FidelioSyncService::class)->cursors($this->property);
        $this->reservationsDone(true);
        FidelioFolioArchive::$budgetSeconds = 0;   // bir çalıştırma bir pencere (süre bütçesi testi ayrı)
        FidelioFolioArchive::$startDelaySeconds = 0;
    }

    protected function tearDown(): void
    {
        FidelioFolioArchive::$budgetSeconds = 40.0;
        FidelioFolioArchive::$startDelaySeconds = 10;
        parent::tearDown();
    }

    private function reservationsDone(bool $done): void
    {
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => $done ? 'done' : 'active']);
    }

    private function archive(): FidelioFolioArchive
    {
        return app(FidelioFolioArchive::class);
    }

    /** @return array<string, mixed> 45 kolonlu hareket satırı */
    private static function posting(int $id, int $res, array $extra = []): array
    {
        return array_merge(['POSTING_ID' => (string) $id, 'CASHIER_ID' => '12', 'CASHIER_NUMBER' => '3', 'CASHIER_INITIALS' => 'AY',
            'POSTING_DATE' => '2024-05-02 00:00:00', 'POSTING_PCDATE' => '2024-05-02 21:14:05', 'POSTING_QUANTITY' => '2', 'POSTING_UNITPRICE' => '1250.5',
            'POSTING_SUMUPAMOUNT' => '2501', 'POSTING_FOREIGNPRICE' => '41.25', 'POSTING_FOREIGNSUMUPAMOUNT' => '82.5', 'POSTING_CURRENCY' => 'EUR',
            'POSTING_EXCHRATE' => '30.31515152', 'POSTING_CURRENCY_ID' => '2', 'CDT' => '1', 'PAYMENT_TYPE' => null, 'POSTING_LEDGERSTATUS' => '0',
            'POSTING_WINDOW_ID' => (string) ($res * 10 + 1), 'POSTING_DC_DESCRIPTION' => 'Restoran', 'POSTING_DC_NUMBER' => '200', 'POSTING_DC_ID' => '55',
            'POSTING_FA_ID' => null, 'POSTING_FA_LONGDESC' => null, 'POSTING_FA_ACTVALIDFROM' => null, 'POSTING_FA_ACTVALIDUNTIL' => null,
            'POSTING_FA_EXPVALIDFROM' => null, 'POSTING_FA_EXPVALIDUNTIL' => null, 'ROOMNUMBER' => '214', 'POSTING_RES_ID' => (string) $res,
            'POSTING_RES_ACTARRTIME' => '2024-05-01 14:02:00', 'POSTING_RES_ACTDEPTIME' => '2024-05-04 11:30:00', 'POSTING_RES_EXPARRTIME' => '2024-05-01 14:00:00',
            'POSTING_RES_EXPDEPTIME' => '2024-05-04 12:00:00', 'POSTING_RES_ROOMNUMBER' => '214', 'POSTING_PROFILE_ID' => '3001', 'POSTING_ORG_PROFILE_ID' => '3001',
            'POSTING_ORG_RES_ID' => (string) $res, 'POSTING_ORG_FA_ID' => null, 'POSTING_COMMENT' => 'Masa 4', 'AGENCY_NAME' => 'GEZI TUR', 'AGENCY_ID' => '900',
            'COMPANY_NAME' => null, 'COMPANY_ID' => null, 'POSTING_RESSTATUS' => 'CHECKED OUT', 'BASECURRENCY' => 'TRL'], $extra);
    }

    /** @return array<string, mixed> 86 kolonlu gelir satırı */
    private static function revenue(?int $res, string $date, array $extra = []): array
    {
        $row = array_fill_keys(array_keys(LegacyFolio::REVENUE_COLUMNS), null);

        return array_merge($row, ['RESERVATION_ID' => $res === null ? null : (string) $res, 'FA_ID' => null, 'DDATE' => $date.' 00:00:00', 'CDAY' => substr($date, 8),
            'CMONTH' => substr($date, 5, 2), 'CYEAR' => substr($date, 0, 4), 'PROFILE_ID' => '3001', 'DETAIL_ID' => (string) (($res ?? 0) * 10), 'ROOMTYPE' => 'DBL',
            'CURRENCY' => 'EUR', 'EXCHANGERATE' => '30.5', 'GUESTNAME' => 'YILMAZ, ZEYNEP', 'ARRDATE' => '2024-05-01', 'DEPDATE' => '2024-05-04',
            'RESERVATION_STATUS' => '1', 'CALCSTATUS' => '6', 'NOOFROOMS' => '1', 'NOOFADULTS' => '2', 'MARKETCODE' => 'LEI', 'RATECODE' => 'BAR',
            'ROOMNUMBER' => '214', 'BOARDTYPE' => 'BB', 'RATECODEAMOUNT' => '3000', 'GROSSROOM' => '3000', 'NETROOM' => '2542.37', 'GROSSFB' => '450',
            'NETFB' => '416.67', 'CREATED_DATE' => '2024-03-10 09:12:00', 'BOOKING_DATE' => '2024-03-10 00:00:00', 'PROFILE_TYPE' => '4'], $extra);
    }

    /** @return array<string, mixed> */
    private function runUntilDone(int $max = 400): array
    {
        for ($i = 0; $i < $max; $i++) {
            $s = $this->archive()->runBatch($this->property);
            if ($s['status'] !== 'running') {
                return $s;
            }
        }
        $this->fail('arşiv bitmedi');
    }

    private function snapshot(): array
    {
        return array_map(fn ($t) => DB::table($t)->count(), ['pms_postings' => 'pms_postings', 'pms_folios' => 'pms_folios',
            'pms_reservations' => 'pms_reservations', 'pms_daily_revenue' => 'pms_daily_revenue', 'pms_legacy_raw_records' => 'pms_legacy_raw_records']);
    }

    public function test_tables_have_a_typed_column_for_every_view_column(): void
    {
        foreach ([LegacyFolio::POSTINGS => LegacyFolio::POSTING_COLUMNS, LegacyFolio::REVENUE => LegacyFolio::REVENUE_COLUMNS] as $table => $spec) {
            $columns = Schema::getColumnListing($table);
            foreach (array_keys($spec) as $fidelio) {
                $this->assertContains(LegacyFolio::column($fidelio), $columns, $table.'.'.$fidelio);
            }
        }
        $this->assertSame([45, 86], [count(LegacyFolio::POSTING_COLUMNS), count(LegacyFolio::REVENUE_COLUMNS)]);
        // Folyo arşivi kimlik pencereleri sınırlı: pencere süzgeci + ROWNUM; hesap geliri yalnız rezervasyonsuz satırlar
        $odbc = new OdbcFidelioSource(['schema' => 'PROISV']);
        foreach (['postings', 'revenue', 'revenue_fa'] as $entity) {
            $sql = $odbc->pageSql($entity, ['strategy' => 'id', 'upper' => 5000, 'span' => 1000, 'floor' => 0], 100);
            OdbcFidelioSource::assertBounded($sql);
            $this->assertStringStartsWith('SELECT', $sql);
        }
        $this->assertStringContainsString('NVL(RESERVATION_ID, 0) <= 0', $odbc->pageSql('revenue_fa', ['strategy' => 'id', 'upper' => 50, 'span' => 10], 10));
        $this->assertStringContainsString('GROUP BY RESERVATION_ID', $odbc->pageSql('revenue', ['strategy' => 'id', 'upper' => 50, 'span' => 10], 10));
        $this->assertStringContainsString('NVL(RESERVATION_ID, 0) <= 0', $odbc->idsSql('revenue_fa', ['7']));
        // Sahipsiz gelir: tarih penceresi, yalnız rezervasyonu ve hesabı olmayan satırlar; son pencere daha eski ve tarihi boş olanlar
        foreach ([['from' => '2024-01-01', 'to' => '2024-02-01'], ['from' => '1990-01-01', 'to' => '1990-01-01', 'rest' => true]] as $w) {
            $sql = $odbc->pageSql('revenue_none', ['strategy' => 'date'] + $w, 100);
            OdbcFidelioSource::assertBounded($sql);
            $this->assertStringContainsString('NVL(RESERVATION_ID, 0) <= 0 AND NVL(FA_ID, 0) <= 0', $sql);
        }
        $this->assertStringContainsString('DDATE IS NULL', $odbc->pageSql('revenue_none', ['strategy' => 'date', 'from' => '1990-01-01', 'to' => '1990-01-01', 'rest' => true], 100));
    }

    public function test_archive_waits_for_reservations(): void
    {
        $this->reservationsDone(false);
        try {
            $this->archive()->control($this->property, 'start');
            $this->fail('rezervasyon bitmeden başlamamalı');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('pms.fidelio_folio.blocked_reservations'), $e->getMessage());
        }
        $this->reservationsDone(true);
        $this->assertNull($this->archive()->blocker($this->property));
        // Bittikten sonra "Yenileri al" (paralel dönem / geçiş gecesi): rezervasyon imleci yeniden çalışır, arşiv durmaz
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => 'active', 'floor_id' => 9000]);   // catchup'ın yazdığı
        $this->assertNull($this->archive()->blocker($this->property));
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['floor_id' => null]);   // baştan alındı
        $this->assertSame('pms.fidelio_folio.blocked_reservations', $this->archive()->blocker($this->property));
        $this->reservationsDone(true);
    }

    public function test_every_posting_and_revenue_row_is_archived_typed_once_and_never_touches_the_live_folio(): void
    {
        // 130 hareket, seyrek kimlikler (dolu ve boş pencereler); biri kart numaralı açıklama, biri tipe uymayan değer ve yeni kolonla
        $postings = [];
        foreach (range(1, 120) as $i) {
            $postings[] = self::posting(80000 + $i * 3, 7001 + $i % 3);
        }
        $postings[] = self::posting(15, 7001, ['POSTING_COMMENT' => 'Kart 4111 1111 1111 1111 ile ödendi', 'CDT' => '5', 'POSTING_SUMUPAMOUNT' => '-2501.125']);
        $postings[] = self::posting(16, 7001, ['CASHIER_NUMBER' => 'X9', 'POSTING_DATE' => '31.02.2025', 'POSTING_PCDATE' => '2025-02-30 10:00:00', 'YENIKOLON' => 'yeni değer']);
        foreach (range(1, 8) as $i) {   // rezervasyonsuz hesap (FA) hareketi
            $postings[] = self::posting(200 + $i, 0, ['POSTING_RES_ID' => null, 'POSTING_FA_ID' => '501', 'POSTING_FA_LONGDESC' => 'Lobi kasası',
                'POSTING_FA_ACTVALIDFROM' => '2024-01-01 00:00:00']);
        }
        $this->source->postings = $postings;
        $revenue = [];
        foreach ([7001, 7002, 7003] as $res) {
            foreach (['2024-05-01', '2024-05-02', '2024-05-03'] as $d) {
                $revenue[] = self::revenue($res, $d);
            }
        }
        $revenue[] = self::revenue(7001, '2024-05-02', ['GROSSFB' => '99']);   // aynı anahtar (rezervasyon, detay, gün): ikinci satır ayrı tutulur
        $revenue[] = self::revenue(null, '2024-05-02', ['FA_ID' => '501', 'GROSSMISC' => '120']);   // rezervasyonsuz hesap geliri
        $revenue[] = self::revenue(null, '2023-11-20', ['GROSSMISC' => '75']);   // ne rezervasyonu ne hesabı olan gelir satırı
        $this->source->revenue = $revenue;
        $before = $this->snapshot();

        $this->archive()->control($this->property, 'start', null, 50);
        $s = $this->runUntilDone();
        $this->assertSame(['done', 'done', 0], [$s['status'], $s['phase'], $s['failures']], (string) $s['last_error']);
        $this->assertSame(130, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertSame(12, DB::table(LegacyFolio::REVENUE)->count());
        $this->assertSame([130, 12], [$s['postings'], $s['revenue']]);
        $this->assertSame($before, $this->snapshot(), 'canlı folyo, rezervasyon, gelir ve ham kayıt değişmez');
        // Kimlik pencereleri (sınırlı okuma), en büyükten küçüğe; sahipsiz gelir tarih pencereleriyle
        $this->assertSame(['id', 'date'], array_values(array_unique(array_column($this->source->windows, 'strategy'))));

        $p = DB::table(LegacyFolio::POSTINGS)->where('posting_id', 15)->first();
        $this->assertSame('Kart ••••••••••••1111 ile ödendi', $p->posting_comment);
        $this->assertEquals(-2501.125, (float) $p->posting_sumupamount);
        $this->assertSame([5, 7001, '2024-05-02', 'EUR', 'TRL'], [(int) $p->cdt, (int) $p->posting_res_id, substr((string) $p->posting_date, 0, 10), $p->posting_currency, $p->basecurrency]);
        $this->assertStringStartsWith('2024-05-02 21:14:05', (string) $p->posting_pcdate);
        $this->assertEquals(30.31515152, (float) $p->posting_exchrate);
        $this->assertNull($p->extra);
        $odd = DB::table(LegacyFolio::POSTINGS)->where('posting_id', 16)->first();
        // Takvimde olmayan gün sonraki aya kaymaz (QA as): boş kalır, ham değer ek alanda
        $this->assertSame([null, null, null], [$odd->cashier_number, $odd->posting_date, $odd->posting_pcdate]);
        $this->assertSame(['CASHIER_NUMBER' => 'X9', 'POSTING_DATE' => '31.02.2025', 'POSTING_PCDATE' => '2025-02-30 10:00:00', 'YENIKOLON' => 'yeni değer'],
            json_decode((string) $odd->extra, true), 'hiçbir değer kaybolmaz');
        // "24:00": gün kaybolmaz (o günün tarihi), ham değer ek alanda
        [$midnight] = LegacyFolio::convert(self::posting(99, 7001, ['POSTING_PCDATE' => '2025-12-31 24:00:00']), LegacyFolio::POSTING_COLUMNS);
        $this->assertSame(['2025-12-31 00:00:00', ['POSTING_PCDATE' => '2025-12-31 24:00:00']], [$midnight['posting_pcdate'], json_decode((string) $midnight['extra'], true)]);
        $this->assertNotEmpty(array_filter($s['notes'], fn ($n) => str_contains((string) $n, 'YENIKOLON')));
        $this->assertSame(8, DB::table(LegacyFolio::POSTINGS)->where('posting_fa_id', 501)->whereNull('posting_res_id')->count());

        $this->assertSame(4, LegacyFolio::revenueOf($this->property, '7001')->count());
        $this->assertSame(2, DB::table(LegacyFolio::REVENUE)->where('reservation_id', 7001)->where('ddate', 'like', '2024-05-02%')->count());
        $fa = DB::table(LegacyFolio::REVENUE)->where('fa_id', 501)->first();
        $this->assertStringStartsWith('F501|0|2024-05-02|', $fa->row_key);
        $this->assertNull($fa->reservation_id);
        $orphan = DB::table(LegacyFolio::REVENUE)->whereNull('reservation_id')->whereNull('fa_id')->first();
        $this->assertStringStartsWith('-|0|2023-11-20|', $orphan->row_key);
        $this->assertEquals(75, (float) $orphan->grossmisc);
        $this->assertEquals(120, (float) $fa->grossmisc);
        $night = DB::table(LegacyFolio::REVENUE)->where('row_key', 'like', '7002|70020|2024-05-03|%')->first();
        $this->assertEquals([3000.0, 2542.37, 450.0], [(float) $night->grossroom, (float) $night->netroom, (float) $night->grossfb]);
        $this->assertSame(['BAR', 2, 6], [$night->ratecode, (int) $night->noofadults, (int) $night->calcstatus]);
        $this->assertSame(40, LegacyFolio::postingsOf($this->property, '7002')->count());

        // Baştan: yeniden okunur, güncellenir, çift kayıt olmaz, satır silinmez
        $this->source->postings[0]['POSTING_COMMENT'] = 'Düzeltildi';
        array_pop($this->source->postings);   // Fidelio'dan kalkmış hareket arşivde kalır, "Fidelio'da artık yok" işaretlenir
        $this->archive()->control($this->property, 'restart', null, 50);
        $this->runUntilDone();
        $this->assertSame([130, 12], [DB::table(LegacyFolio::POSTINGS)->count(), DB::table(LegacyFolio::REVENUE)->count()]);
        $this->assertSame([208], DB::table(LegacyFolio::POSTINGS)->whereNotNull('removed_at')->pluck('posting_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table(LegacyFolio::REVENUE)->whereNotNull('removed_at')->count());
        $this->assertSame(129, $this->archive()->progress($this->property)['postings']);
        $this->assertSame('Düzeltildi', DB::table(LegacyFolio::POSTINGS)->where('posting_id', 80003)->value('posting_comment'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_read_error_keeps_the_position_and_pauses_after_three_and_a_missing_view_is_skipped(): void
    {
        $this->source->postings = array_map(fn ($i) => self::posting($i, 7001), range(1, 10));
        $this->source->revenue = [self::revenue(7001, '2024-05-01')];
        $this->archive()->control($this->property, 'start');
        $this->archive()->runBatch($this->property);   // en büyük kimlik okundu, ilk pencere yazıldı
        $this->assertSame(10, DB::table(LegacyFolio::POSTINGS)->count());

        $this->source->postings[] = self::posting(5, 7001, ['POSTING_COMMENT' => 'yeni']);
        $position = $this->archive()->state($this->property)['upper'];
        $this->source->failAfter = 0;
        foreach ([1, 2, 3] as $n) {
            $s = $this->archive()->runBatch($this->property);
            $this->assertSame($n, $s['failures']);
            $this->assertSame($position, $s['upper'], 'konum ilerlemez');
        }
        $this->assertSame('paused', $s['status']);
        $this->assertStringContainsString('ORA-12541', (string) $s['last_error']);
        $this->assertSame('paused', $this->archive()->runBatch($this->property)['status'], 'duraklatılmış imleç okumaz');

        $this->source->failAfter = null;
        $this->source->missingViews = ['revenue'];
        $this->archive()->control($this->property, 'resume');
        $s = $this->runUntilDone();
        $this->assertSame('done', $s['status']);
        $this->assertSame(0, DB::table(LegacyFolio::REVENUE)->count());
        // QA ap: aynı view'ı okuyan üç gelir aşaması tek not, aşamaların adıyla
        $this->assertSame(['view_missing:revenue'], array_keys($s['notes']));
        $note = (string) MigrationNote::render($s['notes']['view_missing:revenue']);
        $this->assertStringContainsString('PRO_ISV_RESERVATIONREVENUE', $note);
        foreach (['revenue', 'revenue_fa', 'revenue_none'] as $phase) {
            $this->assertStringContainsString(__('pms.fidelio_folio.phases.'.$phase), $note);
        }
        $this->assertSame(10, DB::table(LegacyFolio::POSTINGS)->count(), 'aynı kimlik ikinci kez yazılmaz');

        // QA ap / aq: bittikten sonra Başlat yeni tur: önceki turun notları ve tur sayaçları silinir; view geri geldi, not yok
        $this->source->missingViews = [];
        $this->archive()->control($this->property, 'start');
        $fresh = $this->archive()->state($this->property);
        $this->assertSame([[], 0, null], [$fresh['notes'], $fresh['postings'], $fresh['last_error']]);
        $s = $this->runUntilDone();
        $this->assertSame('done', $s['status']);
        $this->assertArrayNotHasKey('view_missing:revenue', $s['notes'], 'önceki turun "view yok" notu kalmaz');
    }

    public function test_archive_runs_from_the_scheduler_command_under_the_sync_lock_and_from_the_screen(): void
    {
        $this->source->postings = [self::posting(1, 7001), self::posting(2, 7001)];
        Artisan::call('pms:fidelio-folio');   // başlatılmamış: bir şey yapmaz
        $this->assertSame('idle', $this->archive()->state($this->property)['status']);

        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $this->assertTrue($lock->get());
        $this->archive()->control($this->property, 'start');
        Artisan::call('pms:fidelio-folio');   // aktarım partisi sürüyor: istek sırada kalır, çıktı bunu söyler (QA aq)
        $this->assertSame(0, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertSame('queued', DB::table('pms_fidelio_sync_requests')->where('kind', 'folio')->value('status'));
        $this->assertStringContainsString(__('pms.fidelio_folio.cli_queued'), Artisan::output());
        $lock->release();
        Artisan::call('pms:fidelio-folio');
        $this->assertSame(2, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertStringContainsString(__('pms.fidelio_folio.cli', ['rows' => 2, 'postings' => 2, 'revenue' => 0]), Artisan::output());
        $this->assertContains('folio', FidelioRequests::KINDS);

        $this->reservationsDone(false);
        Artisan::call('pms:fidelio-folio');   // rezervasyon imleci baştan alındı: arşiv duraklar, okumaz
        $s = $this->archive()->state($this->property);
        // QA ap / ar: hata değil: son hata boş, istek "Hata" olmaz, neden çıktıda ve kartta bir kez
        $this->assertSame(['paused', null, 'pms.fidelio_folio.blocked_reservations', 0], [$s['status'], $s['last_error'], $s['blocked'], $s['failures']]);
        $this->assertSame('done', DB::table('pms_fidelio_sync_requests')->where('kind', 'folio')->orderByDesc('id')->value('status'));
        $this->assertStringContainsString(__('pms.fidelio_folio.blocked_reservations'), Artisan::output());

        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-folio="paused"', false)
            ->assertSee(__('pms.fidelio_folio.title'))->assertDontSee('data-folio-error', false)->getContent();
        $this->assertSame(1, substr_count($html, e(__('pms.fidelio_folio.blocked_reservations'))), 'engel metni tek');
        $this->actingAs($user)->post(route('setup.fidelio-sync.folio', 'resume'))->assertRedirect()->assertSessionHasErrors('folio');
        $this->reservationsDone(true);
        $this->actingAs($user)->post(route('setup.fidelio-sync.folio', 'resume'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('running', $this->archive()->state($this->property)['status']);
        $this->actingAs($user)->post(route('setup.fidelio-sync.folio', 'pause'))->assertRedirect();
        $this->assertSame('paused', $this->archive()->state($this->property)['status']);
    }

    /** Profil kartı: Fidelio geçmiş konaklamasından "Folyo hareketleri" salt okunur listesi; yalnız kendi satırı, yetkiyle, hareketi varsa. */
    public function test_profile_card_lists_folio_postings_of_a_past_fidelio_stay_read_only(): void
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'YILMAZ', 'first_name' => 'ZEYNEP',
            'display_name' => 'YILMAZ, ZEYNEP', 'legacy_system' => 'fidelio', 'legacy_id' => '3001']);
        $other = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'KAYA, ALI', 'legacy_system' => 'fidelio', 'legacy_id' => '3002']);
        foreach (['7001' => $profile, '7002' => $profile, '7003' => $other] as $res => $owner) {
            DB::table('pms_legacy_stays')->insert(['property_id' => $this->property, 'legacy_system' => 'fidelio', 'legacy_id' => $res, 'confirmation_number' => $res,
                'profile_legacy_id' => $owner === $profile ? '3001' : '3002', 'profile_id' => $owner, 'role' => 'guest', 'arrival_date' => '2024-05-01',
                'departure_date' => '2024-05-04', 'nights' => 3, 'status' => 'checked_out', 'created_at' => now(), 'updated_at' => now()]);
        }
        LegacyFolio::storePostings($this->property, [self::posting(11, 7001), self::posting(12, 7001, ['CDT' => '5', 'POSTING_DC_DESCRIPTION' => 'Nakit',
            'POSTING_SUMUPAMOUNT' => '-2501', 'POSTING_COMMENT' => 'Kart 4111 1111 1111 1111']), self::posting(13, 7003)]);
        LegacyFolio::storeRevenue($this->property, [self::revenue(7001, '2024-05-01'), self::revenue(7001, '2024-05-02')]);
        $before = $this->snapshot();
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        $html = $this->actingAs($user)->get(route('profiles.summary', $profile))->assertOk()->getContent();
        $this->assertStringContainsString('data-history-folio="7001"', $html);
        $this->assertStringNotContainsString('data-history-folio="7002"', $html, 'arşivde hareketi olmayan konaklamada bağlantı yok');
        $page = $this->actingAs($user)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertOk();
        $page->assertSee('data-legacy-posting="11"', false)->assertSee('data-legacy-posting="12"', false)->assertDontSee('data-legacy-posting="13"', false)
            ->assertSee('Kart ••••••••••••1111')->assertDontSee('4111 1111')->assertSee(__('pms.legacy_folio.title'))
            ->assertSee('data-legacy-revenue-night="7001|70010|2024-05-01|', false);
        $this->assertMatchesRegularExpression('/data-legacy-postings-total>\s*0,00 TRL/', $page->getContent());
        $this->actingAs($user)->get(route('profiles.fidelio-stay-folio', [$profile, '7003']))->assertNotFound();   // başka misafirin konaklaması
        $this->actingAs($user)->get(route('profiles.fidelio-stay-folio', [$profile, '7002']))->assertNotFound();   // arşivde yok
        $this->assertSame($before, $this->snapshot(), 'görüntüleme hiçbir şey yazmaz');

        // Folyo yetkisi olmayan kullanıcı: bağlantı yok, sayfa yasak
        $role = DB::table('pms_roles')->insertGetId(['code' => 'kart', 'name' => 'Yalnız kart', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['profiles.view', 'profiles.edit'] as $code) {
            DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', $code)->value('id')]);
        }
        $clerk = User::create(['username' => 'KART', 'name' => 'Kart', 'email' => 'kart@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->assertStringNotContainsString('data-history-folio', $this->actingAs($clerk)->get(route('profiles.summary', $profile))->assertOk()->getContent());
        $this->actingAs($clerk)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertForbidden();

        // SORU-44: salt okunur sayfa için profili görme + folyo görme yeter (düzenleme gerekmez); geri bağlantısı profil listesi
        $role = DB::table('pms_roles')->insertGetId(['code' => 'gor', 'name' => 'Görür', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['profiles.view', 'cashiering.billing'] as $code) {
            DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', $code)->value('id')]);
        }
        $viewer = User::create(['username' => 'GOR', 'name' => 'Gör', 'email' => 'gor@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $viewer->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->assertStringContainsString('data-history-folio="7001"', $this->actingAs($viewer)->get(route('profiles.summary', $profile))->assertOk()->getContent());
        $this->actingAs($viewer)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertOk()->assertSee('data-legacy-posting="11"', false)
            ->assertSee('href="'.route('profiles.index').'"', false);
        $this->actingAs($user)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertSee('href="'.route('profiles.edit', $profile).'"', false);
        // Yetki rota başına: rezervasyonu görmek profil yolunu açmaz
        DB::table('pms_role_permissions')->where('role_id', $role)->where('permission_id', DB::table('pms_permissions')->where('code', 'profiles.view')->value('id'))->delete();
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'reservations.view')->value('id')]);
        $this->actingAs($viewer)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertForbidden();
    }

    /** Bulgu 1: satır anahtarı pencerenin bütün satırlarıyla belirlenir; aynı satırlar 1000. ve 1001. sırada olsa da ikisi de kalır. */
    public function test_identical_revenue_rows_across_the_write_chunk_boundary_are_both_kept(): void
    {
        $rows = [];
        foreach (range(0, 998) as $i) {   // 999 gece: 9001'in satırları önce okunur
            $rows[] = self::revenue(9001, now()->parse('2020-01-01')->addDays($i)->toDateString());
        }
        $rows[] = self::revenue(9002, '2024-05-01');   // 1000. satır
        $rows[] = self::revenue(9002, '2024-05-01');   // 1001. satır: bütünüyle aynı (Fidelio'da iki ayrı satır)
        $this->source->revenue = $rows;
        $this->archive()->control($this->property, 'start');
        $this->assertSame('done', $this->runUntilDone()['status']);
        $this->assertSame(1001, DB::table(LegacyFolio::REVENUE)->count());
        $keys = DB::table(LegacyFolio::REVENUE)->where('reservation_id', 9002)->orderBy('row_key')->pluck('row_key')->all();
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0].'#2', $keys[1]);
    }

    /** Bulgu 6: yeniden okumada azalan satır silinmez, ayrılır; kalan satır kendi anahtarında, toplamlara bir kez girer; geri gelirse işaret kalkar. */
    public function test_a_revenue_row_gone_from_fidelio_is_kept_apart_and_never_counted_twice(): void
    {
        $this->source->revenue = [self::revenue(7001, '2024-05-02', ['GROSSROOM' => '100']), self::revenue(7001, '2024-05-02', ['GROSSROOM' => '200'])];
        $this->archive()->control($this->property, 'start');
        $this->runUntilDone();
        $live = fn () => DB::table(LegacyFolio::REVENUE)->whereNull('removed_at')->orderBy('grossroom')->pluck('grossroom')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([100.0, 200.0], $live());
        $key200 = DB::table(LegacyFolio::REVENUE)->where('grossroom', 200)->value('row_key');

        array_shift($this->source->revenue);   // 100'lük satır Fidelio'dan kalktı
        $this->archive()->control($this->property, 'start');   // bittikten sonra Başlat: son tur
        $this->runUntilDone();
        $this->assertSame(2, DB::table(LegacyFolio::REVENUE)->count(), 'satır silinmez');
        $this->assertSame([200.0], $live(), '200 bir kez');
        $this->assertSame($key200, DB::table(LegacyFolio::REVENUE)->where('grossroom', 200)->value('row_key'));
        $this->assertNotNull(DB::table(LegacyFolio::REVENUE)->where('grossroom', 100)->value('removed_at'));
        $this->assertSame(1, $this->archive()->progress($this->property)['removed']);

        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'YILMAZ, ZEYNEP',
            'legacy_system' => 'fidelio', 'legacy_id' => '3001']);
        DB::table('pms_legacy_stays')->insert(['property_id' => $this->property, 'legacy_system' => 'fidelio', 'legacy_id' => '7001', 'confirmation_number' => '7001',
            'profile_legacy_id' => '3001', 'profile_id' => $profile, 'role' => 'guest', 'arrival_date' => '2024-05-01', 'departure_date' => '2024-05-04', 'nights' => 3,
            'status' => 'checked_out', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($user)->get(route('profiles.fidelio-stay-folio', [$profile, '7001']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-legacy-revenue-night='));
        $this->assertSame(1, substr_count($html, 'data-legacy-removed-revenue='));

        $this->source->revenue[] = self::revenue(7001, '2024-05-02', ['GROSSROOM' => '100']);   // geri geldi
        $this->archive()->control($this->property, 'start');
        $this->runUntilDone();
        $this->assertSame([2, [100.0, 200.0]], [DB::table(LegacyFolio::REVENUE)->count(), $live()]);
    }

    /** Bulgu 3 ve tamamlama imlecindeki iki hata: pencere sürerken "Baştan" / parti büyüklüğü korunur; kesilen pencere hata sayılır. */
    public function test_restart_during_a_window_wins_and_an_interrupted_window_counts_as_a_failure(): void
    {
        $this->source->postings = array_map(fn ($i) => self::posting($i * 10, 7001), range(1, 300));
        $this->archive()->control($this->property, 'start', null, 100);
        $this->archive()->runBatch($this->property);
        $this->assertNotNull($this->archive()->state($this->property)['upper']['postings']);

        $seen = null;
        $this->source->onPage = function () use (&$seen) {
            $seen = $this->archive()->state($this->property);   // süreç burada ölse: sayaç artmış, pencere başlamış kalır
            $this->archive()->control($this->property, 'restart', null, 77);
        };
        $this->archive()->runBatch($this->property);
        $this->assertSame([1, true], [$seen['failures'], $seen['pending_since'] !== null]);
        $s = $this->archive()->state($this->property);
        $this->assertSame(['running', 'postings', null, 77, 0, null], [$s['status'], $s['phase'], $s['upper']['postings'], $s['batch'], $s['failures'], $s['pending_since']],
            'süren pencere "Baştan"ın konumunu ve parti büyüklüğünü ezmez');

        // Ölen süreç: iki kez kesildi, üçüncü deneme sayılır ve başarılıysa sıfırlanır
        $put = fn (array $v) => DB::table('pms_settings')->where('property_id', $this->property)->where('key', FidelioFolioArchive::KEY)
            ->update(['value' => json_encode($v + $this->archive()->state($this->property))]);
        $put(['failures' => 2, 'pending_since' => '2026-12-22 03:00:00']);
        $s = $this->archive()->runBatch($this->property);
        $this->assertSame(['running', 0], [$s['status'], $s['failures']]);
        // Üç kez kesildi: okumadan duraklar, nedeni panelde
        $put(['failures' => 3, 'pending_since' => '2026-12-22 03:05:00']);
        $windows = count($this->source->windows);
        $s = $this->archive()->runBatch($this->property);
        $this->assertSame('paused', $s['status']);
        $this->assertSame($windows, count($this->source->windows), 'duraklayan imleç okumaz');
        $this->assertStringContainsString('fidelio_folio.interrupted', (string) $s['last_error']);
    }

    /** Bulgu 2: seyrek kimliklerde pencere hızla genişler; bir çalıştırma süre bütçesi dolana dek art arda pencere işler. */
    public function test_windows_widen_on_sparse_ids_and_one_run_works_through_its_time_budget(): void
    {
        $this->source->postings = array_map(fn ($i) => self::posting($i * 4000, 7001), range(1, 1000));   // 4 milyonluk aralıkta 1000 hareket
        $this->archive()->control($this->property, 'start');
        FidelioFolioArchive::$budgetSeconds = 60;
        $s = $this->archive()->runBatch($this->property);   // tek çalıştırma
        $this->assertSame('done', $s['status'], (string) $s['last_error']);
        $this->assertSame(1000, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertSame(1000, $s['run_rows']);
        $postingWindows = array_filter($this->source->windows, fn ($w) => ($w['strategy'] ?? null) === 'id' && ($w['upper'] ?? 0) > 1000);
        $this->assertLessThan(30, count($postingWindows), 'yarıdan az satırlı pencere genişler (eski kural: 800 pencere)');
    }

    /** Bulgu 5: tek hesabın gelir satırları satır tavanını aşarsa sayfa sayfa okunur (yalnız rezervasyonsuz satırlar), arşiv durmaz. */
    public function test_a_huge_account_is_read_page_by_page(): void
    {
        $data = [];
        foreach (range(1, 450) as $n) {
            $data[] = self::revenue(null, now()->parse('2019-01-01')->addDays($n)->toDateString(), ['FA_ID' => '501', 'N' => $n]);
        }
        $odbc = new class(['schema' => 'V8LIVE'], $data) extends OdbcFidelioSource
        {
            /** @var list<string> */
            public array $sql = [];

            public function __construct(array $config, private readonly array $data)
            {
                parent::__construct($config);
            }

            protected function capped(string $sql): array
            {
                throw new RowCapException('tavan');
            }

            protected function rows(string $sql): array
            {
                OdbcFidelioSource::assertBounded($sql);
                $this->sql[] = $sql;
                if (preg_match('/PAGE_RN > (\d+)/', $sql, $lo) && preg_match('/ROWNUM <= (\d+)/', $sql, $hi)) {
                    return array_map(fn ($r) => $r + ['PAGE_RN' => 0], array_slice($this->data, (int) $lo[1], (int) $hi[1] - (int) $lo[1]));
                }

                return [];
            }
        };
        $got = iterator_to_array($odbc->rowsByIds('revenue_fa', ['501']), false);
        $this->assertCount(450, $got);
        $this->assertCount(450, array_unique(array_column($got, 'N')));
        $this->assertStringContainsString('NVL(RESERVATION_ID, 0) <= 0', $odbc->sql[0]);
        $this->assertStringContainsString('NVL(TO_CHAR(DDATE), CHR(1))', $odbc->sql[0]);
    }

    /** Rezervasyonu ve hesabı olmayan gelir satırları atlanmaz: tarih pencereleri (yoğun günde daralır), 1990 öncesi ve tarihsiz son pencerede. */
    public function test_ownerless_revenue_rows_are_archived_by_date_windows(): void
    {
        $rows = [];
        foreach (range(1, 60) as $n) {   // tek günde partiden çok satır
            $rows[] = self::revenue(null, '2024-05-02', ['GROSSMISC' => (string) $n]);
        }
        $rows[] = self::revenue(null, '1985-06-01', ['GROSSMISC' => '1']);
        $rows[] = array_merge(self::revenue(null, '2024-01-01', ['GROSSMISC' => '2']), ['DDATE' => null]);
        $rows[] = self::revenue(null, now()->addYears(2)->toDateString(), ['GROSSMISC' => '3']);   // ileri tarihli
        $rows[] = self::revenue(null, '2024-03-03', ['RESERVATION_ID' => '0', 'FA_ID' => '0', 'GROSSMISC' => '4']);   // kimlik 0: sahipsiz
        $rows[] = self::revenue(null, '2024-03-04', ['RESERVATION_ID' => '0', 'FA_ID' => '502', 'GROSSMISC' => '5']);   // rezervasyon 0: hesap geliri
        $rows[] = self::revenue(7001, '2024-05-02');
        $this->source->revenue = $rows;
        $this->archive()->control($this->property, 'start', null, 50);
        $s = $this->runUntilDone();
        $this->assertSame(['done', 0], [$s['status'], $s['failures']], (string) $s['last_error']);
        $none = fn () => DB::table(LegacyFolio::REVENUE)->whereNull('reservation_id')->whereNull('fa_id');
        $this->assertSame(63, $none()->count());
        $this->assertSame(1, $none()->whereNull('ddate')->count());
        $this->assertSame(1, DB::table(LegacyFolio::REVENUE)->where('reservation_id', 0)->where('fa_id', 0)->count());
        $this->assertStringStartsWith('F502|', (string) DB::table(LegacyFolio::REVENUE)->where('fa_id', 502)->value('row_key'));
        $this->assertSame(1, DB::table(LegacyFolio::REVENUE)->where('ddate', '>', now()->toDateString())->count());
        $this->assertSame(66, DB::table(LegacyFolio::REVENUE)->count());
        $this->assertSame(100.0, $this->archive()->progress($this->property)['percent']['revenue_none']);

        array_pop($this->source->revenue);   // rezervasyon gelirinin tek satırı: view boş görünür
        array_shift($this->source->revenue);   // sahipsiz bir satır kalktı
        $this->archive()->control($this->property, 'start', null, 50);
        $s = $this->runUntilDone();
        $this->assertSame(66, DB::table(LegacyFolio::REVENUE)->count());
        $this->assertSame(1, $none()->whereNotNull('removed_at')->count());
        $this->assertSame(0, DB::table(LegacyFolio::REVENUE)->where('reservation_id', 7001)->whereNotNull('removed_at')->count(),
            'boş dönen view arşivi "Fidelio\'da artık yok" yapmaz');
        $this->assertStringContainsString('fidelio_folio.view_empty', (string) ($s['notes']['view_empty:revenue'] ?? ''));
    }

    /** Kilit paylaşımı: aktarım imlecinin sırası geldiyse ya da başka istek bekliyorsa arşiv yol verir (canlı eşitleme gecikmez). */
    public function test_archive_yields_to_waiting_sync_requests(): void
    {
        $this->source->postings = array_map(fn ($i) => self::posting($i, 7001), range(1, 20));
        $this->archive()->control($this->property, 'start');
        FidelioFolioArchive::$budgetSeconds = 60;
        DB::table('pms_fidelio_sync_requests')->insert(['property_id' => $this->property, 'kind' => 'live', 'status' => 'queued', 'created_at' => now()]);
        $s = $this->archive()->runBatch($this->property);
        $this->assertSame([[], 0], [$this->source->windows, DB::table(LegacyFolio::POSTINGS)->count()], 'bekleyen istek varken Fidelio okunmaz');
        $this->assertSame('running', $s['status']);
        DB::table('pms_fidelio_sync_requests')->where('kind', 'live')->delete();
        $this->assertSame('done', $this->archive()->runBatch($this->property)['status']);
        $this->assertSame(20, DB::table(LegacyFolio::POSTINGS)->count());
    }

    /**
     * QA av: okumadan yol veren çalıştırma önceki turun sayısını basmaz, yol verdiğini söyler. QA au: istek listesinde arşiv ve tamamlama
     * satırı gerçek okunan sayıyı ve aşamayı gösterir ("Okunan: 0" değil).
     */
    public function test_yielding_run_prints_zero_and_request_list_shows_real_rows(): void
    {
        $this->source->postings = array_map(fn ($i) => self::posting($i * 4000, 7001), range(1, 50));
        $this->archive()->control($this->property, 'start');
        Artisan::call('pms:fidelio-folio');   // bir pencere okur, tur sürer
        $first = (int) $this->archive()->state($this->property)['run_rows'];
        $this->assertGreaterThan(0, $first);
        $this->assertSame('running', $this->archive()->state($this->property)['status']);

        DB::table('pms_fidelio_sync_requests')->insert(['property_id' => $this->property, 'kind' => 'live', 'status' => 'queued', 'created_at' => now()]);
        $windows = count($this->source->windows);
        Artisan::call('pms:fidelio-folio');
        $out = Artisan::output();
        $this->assertSame($windows, count($this->source->windows), 'yol verdi, okumadı');
        $this->assertStringContainsString(__('pms.fidelio_folio.cli', ['rows' => 0, 'postings' => $first, 'revenue' => 0]), $out);
        $this->assertStringContainsString(__('pms.fidelio_folio.yielded'), $out);
        $this->assertSame($first, (int) $this->archive()->state($this->property)['run_rows'], 'son çalıştırma satırı okuyan çalıştırmada kalır');
        DB::table('pms_fidelio_sync_requests')->where('kind', 'live')->delete();
        DB::table('pms_fidelio_sync_requests')->insert(['property_id' => $this->property, 'kind' => 'complete', 'status' => 'done', 'created_at' => now(), 'finished_at' => now(),
            'result' => json_encode(['rows' => 7025, 'processed' => 9000, 'filled' => 3, 'phase' => 'reservations', 'status' => 'running'])]);

        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()
            ->assertSee(__('pms.fidelio_sync.trial_read').': '.$first.' · '.__('pms.fidelio_folio.phases.postings'))
            ->assertSee(__('pms.fidelio_sync.trial_read').': 7.025 · '.__('pms.fidelio_completion.phases.reservations'))
            ->assertSee('data-request-yielded', false)->getContent();
        $this->assertSame(1, substr_count($html, 'data-request-yielded'));
    }

    /** Gelirde sayfa sırası bütün kolonlarla: yalnız sıra dışı bir kolonu farklı satırlar sayfa sınırında yer değiştiremez. */
    public function test_revenue_sub_pages_order_by_every_column(): void
    {
        $sql = (new OdbcFidelioSource(['schema' => 'PROISV']))->subPageSql('revenue', '7', 200);
        foreach (['GROSSMISC', 'GROSSFB', 'PROFILE_ID', 'PROFILE_TYPE'] as $column) {
            $this->assertStringContainsString('NVL(TO_CHAR('.$column.'), CHR(1))', $sql);
        }
        OdbcFidelioSource::assertBounded($sql);
    }

    /** Önceden dolu aralık ya da aşama bütünüyle boş dönerse (geçici okuma sorunu) arşiv toptan "artık yok" işaretlenmez, not yazılır. */
    public function test_an_empty_window_or_view_never_marks_the_archive_wholesale(): void
    {
        $this->source->postings = [self::posting(1, 7001), self::posting(2, 7001), self::posting(3, 7001), self::posting(900000, 7002)];
        $this->archive()->control($this->property, 'start');
        $this->runUntilDone();
        $this->assertSame(4, DB::table(LegacyFolio::POSTINGS)->whereNull('removed_at')->count());

        $this->source->postings = [self::posting(900000, 7002)];   // alt aralık boş döndü
        $this->archive()->control($this->property, 'start');
        $s = $this->runUntilDone();
        $this->assertSame(4, DB::table(LegacyFolio::POSTINGS)->whereNull('removed_at')->count());
        $this->assertStringContainsString('fidelio_folio.window_empty', (string) ($s['notes']['postings_empty'] ?? ''));

        $this->source->postings = [];   // view boş: MAX null
        $this->archive()->control($this->property, 'start');
        $s = $this->runUntilDone();
        $this->assertSame(4, DB::table(LegacyFolio::POSTINGS)->whereNull('removed_at')->count());
        $this->assertStringContainsString('fidelio_folio.view_empty', (string) ($s['notes']['view_empty:postings'] ?? ''));
        $this->assertStringContainsString(__('pms.fidelio_folio.phases.postings'), (string) MigrationNote::render($s['notes']['view_empty:postings']));
        $this->assertArrayNotHasKey('postings_empty', $s['notes'], 'yeni tur önceki turun notunu taşımaz');
        $this->assertSame(0, $this->archive()->state($this->property)['run_rows'], 'satırsız çalıştırma son çalıştırma satırını günceller (QA ap)');
    }

    /** QA aq: panelde yüzde ekranın dilinde (Türkçe ondalık virgül). */
    public function test_percent_follows_the_language(): void
    {
        app()->setLocale('tr');
        $this->assertSame(['12,5', '100', '0'], [FidelioFolioArchive::percent(12.5), FidelioFolioArchive::percent(100.0), FidelioFolioArchive::percent(0.0)]);
        app()->setLocale('en');
        $this->assertSame('12.5', FidelioFolioArchive::percent(12.5));
        app()->setLocale('tr');
    }

    /** HATA-151: istek listesinde her istek türünün adı iki dilde de var (anahtar görünmez). */
    public function test_every_request_kind_has_a_name_in_both_languages(): void
    {
        foreach (['tr', 'en'] as $locale) {
            foreach (FidelioRequests::KINDS as $kind) {
                $key = 'pms.fidelio_sync.request_kinds.'.$kind;
                $this->assertNotSame($key, __($key, [], $locale), $locale.': '.$kind);
            }
        }
    }

    /** Panel: elle duraklatılan kart "Sürdür", hatayla duran kart "Tekrar dene" (varlık, tamamlama, folyo arşivi). */
    public function test_resume_label_tells_a_manual_pause_from_an_error_stop(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $button = function (string $attr) use ($user): string {
            preg_match('/'.$attr.'[^>]*>([^<]+)</s', (string) $this->actingAs($user)->get(route('setup.fidelio-sync'))->getContent(), $m);

            return trim($m[1] ?? '');
        };
        $state = fn (string $key, array $values) => DB::table('pms_settings')->where('property_id', $this->property)->where('key', $key)
            ->update(['value' => json_encode(array_replace((array) json_decode((string) DB::table('pms_settings')->where('property_id', $this->property)->where('key', $key)->value('value'), true), $values))]);
        // Folyo arşivi
        $this->archive()->control($this->property, 'start');
        $this->archive()->control($this->property, 'pause');
        $this->assertSame(__('pms.fidelio_sync.continue'), $button('data-folio-resume'));
        $state(FidelioFolioArchive::KEY, ['failures' => FidelioFolioArchive::MAX_FAILURES, 'last_error' => 'x']);
        $this->assertSame(__('pms.fidelio_sync.resume'), $button('data-folio-resume'));

        // Tamamlama
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $completion->control($this->property, 'pause');
        $this->assertSame(__('pms.fidelio_sync.continue'), $button('data-completion-resume'));
        $state(FidelioCompletion::KEY, ['failures' => FidelioCompletion::MAX_FAILURES, 'last_error' => 'x']);
        $this->assertSame(__('pms.fidelio_sync.resume'), $button('data-completion-resume'));

        // Varlık kartı: hiç çalışmamış "Başlat", elle duraklatılmış "Sürdür", hatayla duran (paused) "Tekrar dene"
        $profiles = fn (array $v) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update($v);
        $profiles(['status' => 'stopped', 'last_run_at' => null]);
        $this->assertSame(__('pms.fidelio_sync.start'), $button('data-sync-cursor="profiles".*?data-sync-start'));
        $profiles(['status' => 'stopped', 'last_run_at' => now()]);
        $this->assertSame(__('pms.fidelio_sync.continue'), $button('data-sync-cursor="profiles".*?data-sync-start'));
        $profiles(['status' => 'paused', 'failures_in_row' => 3, 'last_error' => 'x']);
        $this->assertSame(__('pms.fidelio_sync.resume'), $button('data-sync-cursor="profiles".*?data-sync-resume'));
    }

    /**
     * Yavaş gelir view'ı (otel: sorgu başına ~53 sn, 62–100 kimlikte aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti), gerçek beklemeden saatle: pencere = sayfa sorgusu + 100
     * kimlikte bir satır sorgusu. Bütçeyi (450 sn) aşan pencereden sonra aşamanın penceresi orantılı küçülür, kesin sınıra (900 sn) varılmaz;
     * ekrandaki parti değişmez, satır kaybolmaz. Yarıda kalan (öldürülen) pencereden sonra pencere yarıya iner.
     */
    public function test_slow_revenue_view_shrinks_the_window_inside_the_budget_and_keeps_the_saved_batch(): void
    {
        $now = 0.0;
        FidelioSyncService::$clock = function () use (&$now) {
            return $now;
        };
        $windows = [];
        $this->source->onIds = function (string $entity) use (&$now, &$windows) {
            if ($entity === 'revenue') {
                $n = (int) end($this->source->byIds)[1];
                $windows[] = $n;
                $now += (1 + (int) ceil($n / 100)) * 53_000;   // sayfa sorgusu + satır sorguları
            }
        };
        try {
            $this->source->revenue = array_map(fn ($i) => self::revenue($i, '2024-05-02'), range(1, 2500));
            $this->archive()->control($this->property, 'start', null, 1000);
            $s = $this->runUntilDone();
            $this->assertSame(['done', 0], [$s['status'], $s['failures']], (string) $s['last_error']);
            $this->assertSame(2500, DB::table(LegacyFolio::REVENUE)->count(), 'satır kaybolmaz');
            $this->assertSame(1000, (int) $s['batch'], 'ekrandaki parti değişmez');
            $this->assertSame(1000, $windows[0]);
            foreach (array_slice($windows, 1) as $n) {
                $this->assertLessThanOrEqual(900, (1 + (int) ceil($n / 100)) * 53, 'kesin sınıra varılmaz: '.$n);
            }
            $this->assertLessThan(1000, max(array_slice($windows, 1)));

            // Yarıda kalan pencere (kesin sınır): sonraki pencere yarıya
            DB::table('pms_settings')->where('key', FidelioFolioArchive::KEY)->update(['value' => json_encode(['status' => 'running', 'phase' => 'revenue',
                'pending_since' => now()->toDateTimeString(), 'cap' => []] + array_diff_key($s, array_flip(['status', 'phase', 'pending_since', 'cap'])))]);
            $s = $this->archive()->state($this->property);
            $s['upper']['revenue'] = 2501;
            DB::table('pms_settings')->where('key', FidelioFolioArchive::KEY)->update(['value' => json_encode($s)]);
            $windows = [];
            $this->archive()->runBatch($this->property);
            $this->assertSame([500], $windows);
        } finally {
            FidelioSyncService::$clock = null;
        }
    }
}
