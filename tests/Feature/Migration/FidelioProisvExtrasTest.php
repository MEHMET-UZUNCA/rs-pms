<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioProisvExtras;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Domain\NightAudit\Services\DailyStatistics;
use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Rezervasyona ve güne bağlı PROISV view'ları (proisv-tam, docs/06 §6.10): gece promosyonları, sanal dahili numaralar, geçmiş günlerin
 * oda / OOO / OOS envanteri. Tamamlama imlecinin rezervasyon ve envanter aşamaları. Veriler uydurmadır.
 */
class FidelioProisvExtrasTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $res;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->type = $this->roomType('DBL', 3);
        DB::table('pms_room_types')->where('id', $this->type)->update(['legacy_id' => '41']);
        $this->res = $this->reservation($this->type, $this->rateCode(), '2026-10-01', 2);
        DB::table('pms_reservations')->where('id', $this->res)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9001']);
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $this->res)->orderBy('stay_date')->pluck('id');
        DB::table('pms_reservation_nights')->where('id', $nights[0])->update(['legacy_id' => '800001', 'amount' => 1000]);
        DB::table('pms_reservation_nights')->where('id', $nights[1])->update(['legacy_id' => '800002', 'amount' => 1000]);
    }

    private function runUntilDone(FidelioCompletion $completion): array
    {
        for ($i = 0; $i < 20 && ($s = $completion->runBatch($this->property))['status'] === 'running'; $i++) {
            $this->assertSame(0, $s['failures'], (string) $s['last_error']);
        }

        return $s;
    }

    public function test_promotions_and_virtual_numbers_are_added_to_imported_reservations_once(): void
    {
        $rsPromo = DB::table('pms_promotions')->insertGetId(['property_id' => $this->property, 'code' => 'EAR', 'name' => 'Erken rezervasyon (RS PMS)',
            'rule_type' => 'percent', 'value' => 10, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $promo = fn ($night, $code, $local, $type = '2') => ['RESDETAIL_ID' => $night, 'RESDETAIL_DATE' => '2026-10-01', 'PROM_SHORTDESC' => $code,
            'PROM_LONGDESC' => $code.' promosyonu', 'RULE_SHORTDESC' => 'R'.$type, 'RULE_LONGDESC' => 'Kural '.$type, 'RULE_TYPE' => $type,
            'LOCAL_AMOUNT' => $local, 'FOREIGN_AMOUNT' => '10.5'];
        $this->source->promotions = [$promo('800001', 'EAR', '100'), $promo('800001', 'LNG', '50', '1'), $promo('800002', 'LNG', '50', '1'),
            $promo('999999', 'LNG', '50')];   // gecesi RS PMS'te yok: okunmaz
        $this->source->virtualNumbers = [['RESERVATION_ID' => '9001', 'VIRTUALNUMBER' => '7001', 'ISINUSE' => '0'],
            ['RESERVATION_ID' => '9555', 'VIRTUALNUMBER' => '7002', 'ISINUSE' => '1']];   // RS PMS'te yok
        $folio = DB::table('pms_postings')->count();

        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $s = $this->runUntilDone($completion);
        $this->assertSame([1, 3, 1], [$s['reservations_processed'], $s['promotions_added'], $s['virtual_added']]);

        // RS PMS'in promosyonu değişmez; yeni kod pasif, değer 0, kural aynen
        $rs = DB::table('pms_promotions')->where('id', $rsPromo)->first();
        $this->assertSame(['Erken rezervasyon (RS PMS)', 'percent', 10.0, 1], [$rs->name, $rs->rule_type, (float) $rs->value, (int) $rs->is_active]);
        $lng = DB::table('pms_promotions')->where('code', 'LNG')->first();
        $this->assertSame(['R1', 'Kural 1', '1', 0, 0.0], [$lng->rule_code, $lng->rule_name, $lng->rule_type, (int) $lng->is_active, (float) $lng->value]);
        $rows = DB::table('pms_reservation_night_promotions as np')->join('pms_reservation_nights as n', 'n.id', '=', 'np.reservation_night_id')
            ->orderBy('n.legacy_id')->orderBy('np.promotion_id')->get(['n.legacy_id', 'np.promotion_id', 'np.amount', 'np.foreign_amount']);
        $this->assertSame([['800001', $rsPromo, 100.0, 10.5], ['800001', (int) $lng->id, 50.0, 10.5], ['800002', (int) $lng->id, 50.0, 10.5]],
            $rows->map(fn ($r) => [$r->legacy_id, (int) $r->promotion_id, (float) $r->amount, (float) $r->foreign_amount])->all());
        // Gece fiyatı ve folyo değişmez
        $this->assertSame([1000.0, 1000.0], DB::table('pms_reservation_nights')->where('reservation_id', $this->res)->orderBy('stay_date')->pluck('amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame($folio, DB::table('pms_postings')->count());
        // Ham kayıt ve veri farkı: kural kolonları doğrulanacak
        $this->assertCount(2, LegacyRawRecords::get($this->property, 'promotions', '800001')['rows']);
        $this->assertNull(LegacyRawRecords::get($this->property, 'promotions', '999999'), 'yalnız RS PMS gecelerinin kimlikleriyle okunur');
        $this->assertSame(['RULE_LONGDESC', 'RULE_SHORTDESC', 'RULE_TYPE'], DB::table('pms_legacy_field_gaps')->where('view_name', 'PRO_ISV_PROMOTIONS')
            ->where('kind', 'to_verify')->orderBy('column_name')->pluck('column_name')->all());

        // Sanal numara: atama ISINUSE gibi; RS PMS'te olmayan rezervasyon okunmaz
        $vn = DB::table('pms_virtual_numbers')->where('number', '7001')->value('id');
        $this->assertSame([[$this->res, 0]], DB::table('pms_virtual_number_assignments')->where('virtual_number_id', $vn)->get(['reservation_id', 'is_active'])
            ->map(fn ($r) => [(int) $r->reservation_id, (int) $r->is_active])->all());
        $this->assertSame(0, DB::table('pms_virtual_numbers')->where('number', '7002')->count());
        $this->assertNull(LegacyRawRecords::get($this->property, 'virtual_numbers', '9555'), 'yalnız RS PMS rezervasyonlarının kimlikleriyle okunur');
        $this->assertNotNull(LegacyRawRecords::get($this->property, 'virtual_numbers', '9001'));

        // Baştan: çift kayıt yok
        $count = fn () => [DB::table('pms_promotions')->count(), DB::table('pms_reservation_night_promotions')->count(), DB::table('pms_virtual_numbers')->count(),
            DB::table('pms_virtual_number_assignments')->count(), DB::table('pms_legacy_raw_records')->count()];
        $before = $count();
        $completion->control($this->property, 'restart');
        $this->runUntilDone($completion);
        $this->assertSame($before, $count());
    }

    public function test_past_inventory_is_written_only_before_the_first_own_day_and_never_over_rs_pms(): void
    {
        // RS PMS'in ilk kendi günü: ilk gece kapanışı 2026-11-20 (iş günü 2026-12-01)
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-11-20', 'status' => 'completed']);
        $this->assertSame('2026-11-20', FidelioCompletion::firstOwnDay($this->property));
        app(AvailabilityService::class)->rebuild($this->property, CarbonImmutable::parse('2026-11-20'), CarbonImmutable::parse('2026-12-10'));
        DB::table('pms_inventory_daily')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'date' => '2026-10-02',
            'physical_rooms' => 9, 'available' => 9]);   // RS PMS'in satırı: korunur
        $stats = ['property_id' => $this->property, 'business_date' => '2026-11-20', 'dimension' => 'room_type', 'dimension_key' => 'DBL', 'rooms_available' => 3];
        DB::table('pms_daily_statistics')->insert($stats);
        $own = fn () => DB::table('pms_inventory_daily')->where('date', '>=', '2026-11-20')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $ownBefore = $own();

        $row = fn ($d, $extra) => $extra + ['ROOMTYPE_ID' => '41', 'DDATE' => $d, 'HOTELSEGMENT' => 'STD', 'ROOMTYPE_SHORTDESC' => 'DBL', 'ROOMTYPE_LONGDESC' => 'Double'];
        foreach (['2026-10-01', '2026-10-02', '2026-11-19', '2026-11-20', '2026-11-25', '2026-12-05'] as $d) {
            $this->source->byDate['room_beds'][] = $row($d, ['NOOFROOMS' => '3', 'NOOFBEDS' => $d === '2026-10-01' ? '7' : '6']);
            $this->source->byDate['ooo_beds'][] = $row($d, ['OOSROOMS' => '1', 'OOSBEDS' => '2', 'OOOROOMS' => '1', 'OOOBEDS' => '2']);
        }
        $this->source->byDate['room_beds'][] = $row('2026-10-01', ['ROOMTYPE_ID' => '77', 'ROOMTYPE_SHORTDESC' => 'XXX', 'NOOFROOMS' => '1']);   // RS PMS'te yok

        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $s = $this->runUntilDone($completion);
        $this->assertSame('done', $s['status']);
        $this->assertTrue($s['inventory_done']);
        $this->assertSame(2, $s['inventory_written']);

        $this->assertSame([['2026-10-01', 3, 1, 1, 2], ['2026-10-02', 9, 0, 0, 9], ['2026-11-19', 3, 1, 1, 2]],
            DB::table('pms_inventory_daily')->where('date', '<', '2026-11-20')->orderBy('date')->get()
                ->map(fn ($r) => [substr((string) $r->date, 0, 10), (int) $r->physical_rooms, (int) $r->out_of_order, (int) $r->out_of_service, (int) $r->available])->all());
        // İlk kendi gününden sonrası (iş günü ve ilerisi dahil) hiç değişmez: müsaitlik etkilenmez; kapatılmış günün istatistiği aynı
        $this->assertSame($ownBefore, $own());
        $this->assertSame(3, (int) DB::table('pms_daily_statistics')->where('business_date', '2026-11-20')->where('dimension_key', 'DBL')->value('rooms_available'));
        $this->assertSame(0, (int) DB::table('pms_daily_statistics')->where('business_date', '2026-11-20')->where('dimension_key', 'DBL')->value('rooms_ooo'));

        // Ham kayıt gün başına; yatak farkı ve tanınmayan oda tipi veri farkında
        $this->assertSame('7', LegacyRawRecords::get($this->property, 'room_beds', '2026-10-01')['rows'][0]['NOOFBEDS']);
        $this->assertNotNull(LegacyRawRecords::get($this->property, 'ooo_beds', '2026-11-19'));
        $this->assertNull(LegacyRawRecords::get($this->property, 'ooo_beds', '2026-12-05'), 'RS PMS\'in kendi günleri okunmaz');
        $gaps = DB::table('pms_legacy_field_gaps')->whereIn('view_name', ['PRO_ISV_DAILY_ROOMBED_RMTYP', 'PRO_ISV_OOOROOMBEDS_ROOMTYPE'])
            ->whereNotIn('kind', ['columns', 'seen'])->orderBy('column_name')->get(['column_name', 'kind'])->map(fn ($g) => $g->column_name.':'.$g->kind)->all();
        $this->assertSame(['NOOFBEDS:differs', 'ROOMTYPE_ID:unknown_code'], $gaps);

        // İstatistik bu envanterden hesaplanır (pms:statistics-backfill yolu)
        app(DailyStatistics::class)->write($this->property, '2026-10-01', withTotal: false);
        $this->assertSame([3, 1, 1, 6], array_map('intval', array_values((array) DB::table('pms_daily_statistics')->where('business_date', '2026-10-01')
            ->where('dimension_key', 'DBL')->first(['rooms_available', 'rooms_ooo', 'rooms_oos', 'beds_available']))));

        // Pencereler RS PMS'in ilk gününden geriye 31 gün; satırsız ilk dilimde biter. Tekrarında çift kayıt yok
        $this->assertSame([['room_beds', '2026-10-20', '2026-11-20'], ['room_beds', '2026-09-19', '2026-10-20'], ['room_beds', '2026-08-19', '2026-09-19']],
            array_values(array_filter($this->source->dateReads, fn ($r) => $r[0] === 'room_beds')));
        $before = DB::table('pms_inventory_daily')->count();
        $completion->control($this->property, 'restart');
        $this->runUntilDone($completion);
        $this->assertSame($before, DB::table('pms_inventory_daily')->count());
    }

    public function test_odbc_queries_are_bounded_and_split_when_the_row_cap_is_reached(): void
    {
        $odbc = new class(['schema' => 'PROISV']) extends OdbcFidelioSource
        {
            public array $sql = [];

            protected function rows(string $sql): array
            {
                $this->sql[] = $sql;
                preg_match_all("/TO_DATE\\('([^']+)'/", $sql, $m);
                $days = (int) round((strtotime($m[1][1]) - strtotime($m[1][0])) / 86400);

                return $days > 4 ? array_fill(0, $days * self::ROWS_PER_DAY + 1, ['DDATE' => $m[1][0]]) : [['DDATE' => $m[1][0]]];
            }
        };
        $rows = $odbc->rowsByDate('ooo_beds', '2026-10-01', '2026-10-09');
        $this->assertCount(2, $rows);
        $this->assertStringContainsString("FROM PROISV.PRO_ISV_OOOROOMBEDS_ROOMTYPE WHERE DDATE >= TO_DATE('2026-10-01', 'YYYY-MM-DD') AND DDATE < TO_DATE('2026-10-09'", $odbc->sql[0]);
        foreach ($odbc->sql as $sql) {
            OdbcFidelioSource::assertBounded($sql);
        }
        OdbcFidelioSource::assertBounded($odbc->idsSql('promotions', ['800001', '800002']));
        $this->assertStringContainsString('PRO_ISV_VIRTUALNUMBERS WHERE RESERVATION_ID IN (9001)', $odbc->idsSql('virtual_numbers', ['9001']));
    }

    /** İnceleme Dev3-4: tek profilin bildirimi satır tavanını aşarsa bütün satırlar sayfa sayfa okunur (eskiden yalnız ilki). */
    public function test_identity_rows_over_the_cap_are_paged_not_cut(): void
    {
        $odbc = new class(['schema' => 'PROISV']) extends OdbcFidelioSource
        {
            public array $sql = [];

            protected function rows(string $sql): array
            {
                $this->sql[] = $sql;
                $all = array_map(fn ($i) => ['PROFILE_ID' => '3001', 'GELISTARIHI2' => sprintf('2020-01-%02d', $i % 28 + 1), 'YDET_ID' => (string) (5000 + $i)], range(1, 260));
                if (preg_match('/PAGE_RN > (\d+)/', $sql, $m)) {
                    return array_map(fn ($r) => $r + ['PAGE_RN' => 0], array_slice($all, (int) $m[1], self::SUB_PAGE));
                }

                return $all;   // kimlik listesi sorgusu: tavan (50 + 1) aşılır
            }
        };
        $rows = iterator_to_array($odbc->rowsByIds('identities', ['3001']), false);
        $this->assertCount(260, $rows);
        $this->assertCount(260, array_unique(array_column($rows, 'YDET_ID')));
        $this->assertArrayNotHasKey('PAGE_RN', $rows[0]);
        $this->assertStringContainsString('ORDER BY NVL(TO_CHAR(GELISTARIHI2), CHR(1)), NVL(TO_CHAR(YDET_ID), CHR(1))', $odbc->sql[1]);
        $this->assertSame('2020-01-28', $rows[0]['GELISTARIHI2'], 'en son geliş önde (view sırası)');
    }

    /** İnceleme Dev3-2: gece kimliği dizini (yeniden çalıştırılabilir göç) */
    public function test_reservation_night_legacy_id_is_indexed(): void
    {
        $this->assertTrue(Schema::hasIndex('pms_reservation_nights', 'pms_res_nights_legacy_idx'));
        $migration = require base_path('database/migrations/2026_12_30_100000_reservation_night_legacy_id_index.php');
        $migration->up();   // ikinci kez: geçilir
        $this->assertTrue(Schema::hasIndex('pms_reservation_nights', ['property_id', 'legacy_id']));
    }

    /**
     * İnceleme Dev3-1: gecede aynı promosyonun her kuralı ayrı satır, kod kesilmez (EARLY ile EARTH birleşmez, RS PMS'in EAR'ına bağlanmaz),
     * aynı kural iki kez gelirse tutar toplanır: hiçbir tutar kaybolmaz.
     */
    public function test_each_rule_is_its_own_night_row_and_codes_are_not_cut(): void
    {
        $ear = DB::table('pms_promotions')->insertGetId(['property_id' => $this->property, 'code' => 'EAR', 'name' => 'RS PMS', 'rule_type' => 'percent',
            'value' => 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $row = fn ($code, $rule, $local, $foreign = null) => ['RESDETAIL_ID' => '800001', 'PROM_SHORTDESC' => $code, 'PROM_LONGDESC' => $code,
            'RULE_SHORTDESC' => $rule, 'RULE_LONGDESC' => 'Kural '.$rule, 'RULE_TYPE' => '2', 'LOCAL_AMOUNT' => $local, 'FOREIGN_AMOUNT' => $foreign];
        $rows = [$row('LONGSTAY', 'R1', '50'), $row('LONGSTAY', 'R2', '30'), $row('LONGSTAY', 'R2', '5', '1.5'), $row('EARLY', 'R1', '10'), $row('EARTH', 'R1', '20')];
        app(FidelioProisvExtras::class)->promotions($this->property, $rows);
        app(FidelioProisvExtras::class)->promotions($this->property, $rows);   // tekrarı: aynı satırlar

        $lines = DB::table('pms_reservation_night_promotions as np')->join('pms_promotions as p', 'p.id', '=', 'np.promotion_id')
            ->orderBy('p.code')->orderBy('np.rule_code')->get(['p.code', 'np.rule_code', 'np.amount', 'np.foreign_amount'])
            ->map(fn ($r) => [$r->code, $r->rule_code, (float) $r->amount, $r->foreign_amount === null ? null : (float) $r->foreign_amount])->all();
        $this->assertSame([['EARLY', 'R1', 10.0, null], ['EARTH', 'R1', 20.0, null], ['LONGSTAY', 'R1', 50.0, null], ['LONGSTAY', 'R2', 35.0, 1.5]], $lines);
        $this->assertSame(115.0, (float) DB::table('pms_reservation_night_promotions')->sum('amount'), 'okunan tutarların toplamı');
        $this->assertSame(0, DB::table('pms_reservation_night_promotions')->where('promotion_id', $ear)->count());
        $this->assertSame(['EARLY', 'EARTH'], DB::table('pms_promotions')->whereIn('legacy_id', ['EARLY', 'EARTH'])->orderBy('code')->pluck('code')->all());
        // PROISV view'ı gece satırının kuralını verir
        $this->assertSame(['R1', 'R2'], collect(DB::select("SELECT RULE_SHORTDESC FROM pro_isv_promotions WHERE PROM_SHORTDESC = 'LONGSTAY' ORDER BY RULE_SHORTDESC"))->pluck('RULE_SHORTDESC')->all());
    }

    /** İnceleme Dev3-2: günlük view'a izin yoksa envanter aşaması "atlandı" kalır; izin gelince Başlat yeniden okur ve yazar. */
    public function test_missing_daily_view_skips_inventory_without_marking_it_done(): void
    {
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-11-20', 'status' => 'completed']);
        $this->source->byDate['room_beds'][] = ['ROOMTYPE_ID' => '41', 'DDATE' => '2026-11-10', 'ROOMTYPE_SHORTDESC' => 'DBL', 'NOOFROOMS' => '3', 'NOOFBEDS' => '6'];
        $this->source->missingDate = ['ooo_beds'];
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $s = $this->runUntilDone($completion);
        $this->assertSame(['done', false, null, 0], [$s['status'], $s['inventory_done'], $s['inventory_to'], $s['inventory_written']]);
        $this->assertArrayHasKey('ooo_beds', $s['notes']);
        $this->assertSame(0, DB::table('pms_inventory_daily')->where('date', '2026-11-10')->count(), 'yarım okumayla gün geçilmez');

        $this->source->missingDate = [];
        $completion->control($this->property, 'start');
        $s = $this->runUntilDone($completion);
        $this->assertSame([true, 1], [$s['inventory_done'], $s['inventory_written']]);
        $this->assertArrayNotHasKey('ooo_beds', $s['notes']);
    }

    /** İnceleme Dev3-4: rezervasyon partisi gece bütçesiyle sınırlı (Fidelio sorgusu ve kilit süresi); tek büyük rezervasyon yine okunur. */
    public function test_reservation_batch_is_limited_by_its_night_budget(): void
    {
        $big = $this->reservation($this->type, (int) DB::table('pms_rate_codes')->value('id'), '2020-01-01', 1);
        $small = $this->reservation($this->type, (int) DB::table('pms_rate_codes')->value('id'), '2026-10-05', 1);
        DB::table('pms_reservations')->where('id', $big)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9002']);
        DB::table('pms_reservations')->where('id', $small)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9003']);
        $night = (array) DB::table('pms_reservation_nights')->where('reservation_id', $big)->first();
        unset($night['id']);
        $extra = [];
        for ($i = 0; $i < FidelioCompletion::MAX_NIGHTS; $i++) {
            $extra[] = ['stay_date' => date('Y-m-d', strtotime('2020-01-02 +'.$i.' day')), 'legacy_id' => (string) (700000 + $i)] + $night;
        }
        foreach (array_chunk($extra, 200) as $chunk) {
            DB::table('pms_reservation_nights')->insert($chunk);
        }
        DB::table('pms_reservation_nights')->where('reservation_id', $small)->update(['legacy_id' => '800010']);

        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $completion->runBatch($this->property);   // profiller: boş, rezervasyon aşamasına geçer
        $sizes = [];
        for ($i = 0; $i < 3; $i++) {
            $sizes[] = $completion->runBatch($this->property)['last_rows'];
        }
        $this->assertSame([1, 1, 1], $sizes, '2 gece | 2001 gece (tek başına) | 1 gece');
        $this->assertSame(3, $completion->state($this->property)['reservations_processed']);
    }
}
