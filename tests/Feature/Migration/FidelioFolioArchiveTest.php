<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Folyo arşivi (docs/06 §6.11): PRO_ISV_POSTINGS ve PRO_ISV_RESERVATIONREVENUE bütün kolonlarıyla tipli, salt okunur arşiv tablolarına; RS PMS
 * folyosuna, defterine, gelirine karışmaz. Ayrı imleç: rezervasyon aktarımı bitmeden ve hazırlanan varlıkken başlamaz; kimlik pencereleriyle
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
        $this->app->bind(FidelioFolioArchive::class, fn ($app) => new class($app->make(FidelioSyncService::class)) extends FidelioFolioArchive
        {
            public static bool $ready = true;

            protected function preparing(): bool
            {
                return ! self::$ready;
            }
        });
        app(FidelioSyncService::class)->cursors($this->property);
        $this->reservationsDone(true);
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
    private function runUntilDone(int $max = 200): array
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
        $this->assertStringContainsString('RESERVATION_ID IS NULL', $odbc->pageSql('revenue_fa', ['strategy' => 'id', 'upper' => 50, 'span' => 10], 10));
        $this->assertStringContainsString('GROUP BY RESERVATION_ID', $odbc->pageSql('revenue', ['strategy' => 'id', 'upper' => 50, 'span' => 10], 10));
        $this->assertStringContainsString('RESERVATION_ID IS NULL', $odbc->idsSql('revenue_fa', ['7']));
    }

    public function test_archive_waits_for_reservations_and_the_preparing_guard(): void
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

        // Gerçek sınıf: 'postings' hazırlanan varlık (ikinci yayın) olduğu sürece başlatılamaz
        $real = new FidelioFolioArchive(app(FidelioSyncService::class));
        if (in_array('postings', FidelioSyncService::PREPARING, true)) {
            $this->assertSame('pms.fidelio_folio.blocked_preparing', $real->blocker($this->property));
            $this->expectException(\InvalidArgumentException::class);
            $real->control($this->property, 'start');
        } else {
            $this->assertNull($real->blocker($this->property));
        }
    }

    public function test_every_posting_and_revenue_row_is_archived_typed_once_and_never_touches_the_live_folio(): void
    {
        // 130 hareket, seyrek kimlikler (dolu ve boş pencereler); biri kart numaralı açıklama, biri tipe uymayan değer ve yeni kolonla
        $postings = [];
        foreach (range(1, 120) as $i) {
            $postings[] = self::posting(80000 + $i * 3, 7001 + $i % 3);
        }
        $postings[] = self::posting(15, 7001, ['POSTING_COMMENT' => 'Kart 4111 1111 1111 1111 ile ödendi', 'CDT' => '5', 'POSTING_SUMUPAMOUNT' => '-2501.125']);
        $postings[] = self::posting(16, 7001, ['CASHIER_NUMBER' => 'X9', 'POSTING_DATE' => 'bilinmiyor', 'YENIKOLON' => 'yeni değer']);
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
        $this->source->revenue = $revenue;
        $before = $this->snapshot();

        $this->archive()->control($this->property, 'start', null, 50);
        $s = $this->runUntilDone();
        $this->assertSame(['done', 'done', 0], [$s['status'], $s['phase'], $s['failures']], (string) $s['last_error']);
        $this->assertSame(130, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertSame(11, DB::table(LegacyFolio::REVENUE)->count());
        $this->assertSame([130, 11], [$s['postings'], $s['revenue']]);
        $this->assertSame($before, $this->snapshot(), 'canlı folyo, rezervasyon, gelir ve ham kayıt değişmez');
        // Yalnız kimlik pencereleri (sınırlı okuma), en büyükten küçüğe
        $this->assertSame(['id'], array_values(array_unique(array_column($this->source->windows, 'strategy'))));

        $p = DB::table(LegacyFolio::POSTINGS)->where('posting_id', 15)->first();
        $this->assertSame('Kart ••••••••••••1111 ile ödendi', $p->posting_comment);
        $this->assertEquals(-2501.125, (float) $p->posting_sumupamount);
        $this->assertSame([5, 7001, '2024-05-02', 'EUR', 'TRL'], [(int) $p->cdt, (int) $p->posting_res_id, substr((string) $p->posting_date, 0, 10), $p->posting_currency, $p->basecurrency]);
        $this->assertStringStartsWith('2024-05-02 21:14:05', (string) $p->posting_pcdate);
        $this->assertEquals(30.31515152, (float) $p->posting_exchrate);
        $this->assertNull($p->extra);
        $odd = DB::table(LegacyFolio::POSTINGS)->where('posting_id', 16)->first();
        $this->assertSame([null, null], [$odd->cashier_number, $odd->posting_date]);
        $this->assertSame(['CASHIER_NUMBER' => 'X9', 'POSTING_DATE' => 'bilinmiyor', 'YENIKOLON' => 'yeni değer'], json_decode((string) $odd->extra, true), 'hiçbir değer kaybolmaz');
        $this->assertNotEmpty(array_filter($s['notes'], fn ($n) => str_contains((string) $n, 'YENIKOLON')));
        $this->assertSame(8, DB::table(LegacyFolio::POSTINGS)->where('posting_fa_id', 501)->whereNull('posting_res_id')->count());

        $this->assertSame(4, LegacyFolio::revenueOf($this->property, '7001')->count());
        $this->assertSame(2, DB::table(LegacyFolio::REVENUE)->where('reservation_id', 7001)->where('ddate', 'like', '2024-05-02%')->count());
        $fa = DB::table(LegacyFolio::REVENUE)->where('fa_id', 501)->first();
        $this->assertSame(['F501|0|2024-05-02', null], [$fa->row_key, $fa->reservation_id]);
        $this->assertEquals(120, (float) $fa->grossmisc);
        $night = DB::table(LegacyFolio::REVENUE)->where('row_key', '7002|70020|2024-05-03')->first();
        $this->assertEquals([3000.0, 2542.37, 450.0], [(float) $night->grossroom, (float) $night->netroom, (float) $night->grossfb]);
        $this->assertSame(['BAR', 2, 6], [$night->ratecode, (int) $night->noofadults, (int) $night->calcstatus]);
        $this->assertSame(40, LegacyFolio::postingsOf($this->property, '7002')->count());

        // Baştan: yeniden okunur, güncellenir, çift kayıt olmaz, satır silinmez
        $this->source->postings[0]['POSTING_COMMENT'] = 'Düzeltildi';
        array_pop($this->source->postings);   // Fidelio'dan kalkmış hareket arşivde kalır
        $this->archive()->control($this->property, 'restart', null, 50);
        $this->runUntilDone();
        $this->assertSame([130, 11], [DB::table(LegacyFolio::POSTINGS)->count(), DB::table(LegacyFolio::REVENUE)->count()]);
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
        $this->assertStringContainsString('PRO_ISV_RESERVATIONREVENUE', (string) ($s['notes']['revenue'] ?? ''));
        $this->assertSame(10, DB::table(LegacyFolio::POSTINGS)->count(), 'aynı kimlik ikinci kez yazılmaz');
    }

    public function test_archive_runs_from_the_scheduler_command_under_the_sync_lock_and_from_the_screen(): void
    {
        $this->source->postings = [self::posting(1, 7001), self::posting(2, 7001)];
        Artisan::call('pms:fidelio-folio');   // başlatılmamış: bir şey yapmaz
        $this->assertSame('idle', $this->archive()->state($this->property)['status']);

        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $this->assertTrue($lock->get());
        $this->archive()->control($this->property, 'start');
        Artisan::call('pms:fidelio-folio');   // aktarım partisi sürüyor: istek sırada kalır
        $this->assertSame(0, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertSame('queued', DB::table('pms_fidelio_sync_requests')->where('kind', 'folio')->value('status'));
        $lock->release();
        Artisan::call('pms:fidelio-folio');
        $this->assertSame(2, DB::table(LegacyFolio::POSTINGS)->count());
        $this->assertContains('folio', FidelioRequests::KINDS);

        $this->reservationsDone(false);
        Artisan::call('pms:fidelio-folio');   // rezervasyon imleci baştan alındı: arşiv duraklar, okumaz
        $s = $this->archive()->state($this->property);
        $this->assertSame('paused', $s['status']);
        $this->assertStringContainsString('fidelio_folio.blocked_reservations', (string) $s['last_error']);

        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-folio="paused"', false)
            ->assertSee(__('pms.fidelio_folio.title'))->assertSee(__('pms.fidelio_folio.blocked_reservations'));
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
            ->assertSee('data-legacy-revenue-night="7001|70010|2024-05-01"', false);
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
    }
}
