<?php

namespace Tests\Feature\Migration;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Daily\DailyOccupancyService;
use App\Domain\Migration\Daily\FidelioDailyService;
use App\Domain\Migration\Daily\V8LiveSource;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Fidelio günlük toplamları, kurlar, oda tipi eşlemesi ve "Günlük doluluk" karşılaştırması (docs/06 §6.9). Veriler uydurmadır. */
class FidelioDailyTest extends ReservationFixtureTestCase
{
    private FakeV8LiveSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeV8LiveSource;
        $this->app->instance(V8LiveSource::class, $this->source);
        $this->source->data['PRO_EXCHANGERATES'] = [];
        $this->source->data['PRO_ISV_ZCUR'] = [
            self::zcur(1, 'TRL', 'TRY'), self::zcur(2, 'EUR', 'EUR'), self::zcur(3, 'SFR', 'CHF'), self::zcur(4, 'CDN', null),
            self::zcur(5, 'EUP', 'EUR'), self::zcur(9, 'UST', 'USD'), self::zcur(6, 'JPY', 'JPY'), self::zcur(7, 'USD', 'USD'),
        ];
    }

    private static function zcur(int $id, string $short, ?string $iso): array
    {
        return ['ZCUR_ID' => (string) $id, 'ZCUR_SHORTDESC' => $short, 'ZCUR_LONGDESC' => $short, 'ZCUR_ISO3' => $iso, 'ZCUR_ACTIVE' => '1', 'CURRENT_RATE' => '1'];
    }

    private static function rate(string $date, int $id, string $short, string $day, ?string $month = null, ?string $year = null): array
    {
        return ['WDAT_DATE' => $date.' 00:00:00', 'ZCUR_ID' => (string) $id, 'ZCUR_SHORTDESC' => $short, 'ZCUR_ISO3' => null, 'EXCH_RATE_DAY' => $day,
            'EXCH_RATE_MONTH' => $month ?? $day, 'EXCH_RATE_YEAR' => $year ?? $day, 'LYEAR_EXCH_RATE_DAY' => '9.99'];
    }

    private static function year(string $date, array $extra = []): array
    {
        return array_merge(['WDAT_DATE' => $date.' 00:00:00', 'NUMBEROFROOMS' => '155', 'NUMBEROFBEDS' => '310', 'OUTOFORDERROOMS' => '0', 'OUTOFSERVICEROOMS' => '0',
            'DEFNOOFROOMS' => '0', 'TENTNOOFROOMS' => '0', 'DEFCOMPNOOFROOMS' => '0', 'DEFHUSENOOFROOMS' => '0', 'DEFADULTNO' => '0', 'DEFCHILDREN' => '0',
            'DEFFREECHILD' => '0', 'DEFEXPROOM' => '0', 'DEFDEPROOM' => '0', 'DEFBLOCKSUBSTRACT' => '0', 'TENTBLOCKSUBSTRACT' => '0'], $extra);
    }

    private function own(string $currency, string $date, float $rate, string $source = 'tcmb'): void
    {
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => $currency, 'business_date' => $date, 'rate_type' => 'day',
            'posting_rate' => $rate, 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, float> döviz|tarih|tür → kur (yalnız Fidelio'dan yazılan) */
    private function written(): array
    {
        return DB::table('pms_exchange_rates')->where('property_id', $this->property)->where('source', 'fidelio')->get()
            ->mapWithKeys(fn ($r) => [$r->currency_code.'|'.substr((string) $r->business_date, 0, 10).'|'.$r->rate_type => (float) $r->posting_rate])->sortKeys()->all();
    }

    private function run_(?string $range = null): array
    {
        return app(FidelioDailyService::class)->run($this->property, $range);
    }

    public function test_daily_totals_keep_raw_columns_and_rereading_updates_the_same_row(): void
    {
        $this->source->data['PRO_YEARVIEW_NEW'] = [self::year('2026-11-20', ['DEFNOOFROOMS' => '41', 'DEFEXPADULT' => '7'])];
        $this->source->data['PRO_DAILYROOMRATETOTAL'] = [['YDET_DATE' => '2026-11-20 00:00:00', 'PENSION_GROSS' => '123456.78', 'PENSION_NET' => '100000.5']];
        $this->source->data['PRO_OOOROOMBEDS_YCAT'] = [
            ['WDAT_DATE' => '2026-11-20 00:00:00', 'YRMS_YCAT_ID' => '11', 'OOOROOMS' => '2', 'OOSROOMS' => '1'],
            ['WDAT_DATE' => '2026-11-20 00:00:00', 'YRMS_YCAT_ID' => '12', 'OOOROOMS' => '3', 'OOSROOMS' => '0'],
        ];
        $statistics = DB::table('pms_daily_statistics')->count();
        $this->run_('20261101-20261130');

        $rows = DB::table('pms_fidelio_daily_totals')->where('property_id', $this->property)->orderBy('source_view')->orderBy('item_legacy_id')->get();
        $this->assertCount(4, $rows);
        $year = $rows->firstWhere('source_view', 'PRO_YEARVIEW_NEW');
        $this->assertSame([41, 155, '7'], [(int) $year->sold_definite, (int) $year->rooms, json_decode($year->data, true)['DEFEXPADULT']]);
        $this->assertSame(123456.78, (float) $rows->firstWhere('source_view', 'PRO_DAILYROOMRATETOTAL')->pension_gross);

        // Yeniden okuma: aynı satır güncellenir; kaynakta artık olmayan oda tipi satırı kalkar
        $this->travel(1)->hours();
        $this->source->data['PRO_YEARVIEW_NEW'][0]['DEFNOOFROOMS'] = '42';
        array_pop($this->source->data['PRO_OOOROOMBEDS_YCAT']);
        $this->run_('20261101-20261130');
        $this->assertSame(3, DB::table('pms_fidelio_daily_totals')->count());
        $this->assertSame([(int) $year->id, 42], [(int) ($r = DB::table('pms_fidelio_daily_totals')->where('source_view', 'PRO_YEARVIEW_NEW')->first())->id, (int) $r->sold_definite]);
        $this->assertSame($statistics, DB::table('pms_daily_statistics')->count(), 'RS PMS istatistiğine yazılmaz');
        foreach ($this->source->queries as $q) {
            $this->assertStringContainsString('FROM V8LIVE.', $q);
        }
    }

    public function test_run_reads_a_year_ahead_then_history_in_slices_and_resumes(): void
    {
        for ($d = '2026-08-15'; $d < '2026-12-31'; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            $this->source->data['PRO_YEARVIEW_NEW'][] = self::year($d);
        }
        $r = $this->run_();
        $this->assertFalse($r['remaining']);
        $this->assertTrue($r['history_done']);
        $this->assertSame('2026-08-15', substr((string) DB::table('pms_fidelio_daily_totals')->min('business_date'), 0, 10));
        $this->assertSame(138, DB::table('pms_fidelio_daily_totals')->count());
        $windows = collect($this->source->queries)->map(fn ($q) => preg_match("/'([\d-]+)', 'YYYY-MM-DD'\) AND \w+ < TO_DATE\('([\d-]+)'/", $q, $m) ? [$m[1], $m[2]] : null)->filter();
        $this->assertTrue($windows->every(fn ($w) => (strtotime($w[1]) - strtotime($w[0])) / 86400 <= 31.1), 'en çok 31 günlük dilim');
        $this->assertGreaterThanOrEqual('2027-12-02', $windows->max(fn ($w) => $w[1]));

        // İkinci tur geçmişi yeniden okumaz, ileriyi yeniler
        $this->source->queries = [];
        $this->run_();
        $this->assertStringNotContainsString("TO_DATE('2026-08", implode("\n", $this->source->queries));
    }

    public function test_failed_view_stops_the_run_and_keeps_the_position(): void
    {
        $this->source->data['PRO_YEARVIEW_NEW'] = [self::year('2026-11-20')];
        $this->source->failOn = 'PRO_DAILYROOMRATETOTAL';
        $request = app(FidelioRequests::class)->runNow($this->property, 'daily');
        $this->assertSame('failed', $request->status);
        $this->assertStringContainsString('PRO_DAILYROOMRATETOTAL', $request->error);
        $this->assertSame(0, DB::table('pms_fidelio_daily_totals')->count());
        $this->source->failOn = null;
        $this->assertSame('done', app(FidelioRequests::class)->runNow($this->property, 'daily')->status);
        $this->assertSame(1, DB::table('pms_fidelio_daily_totals')->count());
    }

    public function test_rates_are_written_without_touching_own_rates_or_todays_rate(): void
    {
        $this->own('EUR', '2026-11-28', 54.50);
        $this->own('EUR', '2026-11-20', 53.00, 'manual');
        $this->own('USD', '2026-11-30', 51.40);
        $this->source->data['PRO_EXCHANGERATES'] = [
            self::rate('2026-11-19', 2, 'EUR', '53.9', '53.1', '50'), self::rate('2026-11-20', 2, 'EUR', '54'), self::rate('2026-11-28', 2, 'EUR', '54.9999'),
            self::rate('2026-11-29', 2, 'EUR', '55.1'), self::rate('2026-12-01', 2, 'EUR', '55.2'), self::rate('2026-12-02', 2, 'EUR', '55.3'),
            self::rate('2026-11-19', 1, 'TRL', '1'), self::rate('2026-11-19', 4, 'CDN', '1'), self::rate('2026-11-19', 5, 'EUP', '55'), self::rate('2026-11-19', 9, 'UST', '32.4'),
            self::rate('2026-11-19', 3, 'SFR', '1'), self::rate('2026-11-19', 6, 'JPY', '0.319'), self::rate('2026-11-19', 7, 'USD', '51.4406'),
        ];
        DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUP')->delete();   // bu testte otelde EUP satırı yok
        DB::table('pms_currencies')->where('code', 'EUP')->delete();
        $before = [app(ExchangeRateService::class)->current($this->property, 'EUR')->posting_rate, app(ExchangeRateService::class)->current($this->property, 'JPY')];
        $this->run_('20261101-20261231');

        $w = $this->written();
        $day = array_filter($w, fn ($k) => str_ends_with($k, '|day'), ARRAY_FILTER_USE_KEY);
        // Yalnız otelin / bankanın son kurundan önceki günler; bugün ve sonrası, var olan gün ve özel kodlar yazılmaz
        $this->assertEquals(['EUR|2026-11-19|day' => 53.9, 'USD|2026-11-19|day' => 51.4406], $day);
        $this->assertSame([53.1, 50.0], [$w['EUR|2026-11-19|month'], $w['EUR|2026-11-19|year']]);
        $this->assertSame([], array_filter($w, fn ($k) => str_starts_with($k, 'CHF') || str_starts_with($k, 'TRY') || str_starts_with($k, 'CAD'), ARRAY_FILTER_USE_KEY));
        $this->assertSame([], array_filter($w, fn ($k) => explode('|', $k)[1] >= '2026-12-01', ARRAY_FILTER_USE_KEY));
        $this->assertSame(53.0, (float) DB::table('pms_exchange_rates')->where('currency_code', 'EUR')->whereDate('business_date', '2026-11-20')->where('rate_type', 'day')->value('posting_rate'));
        $this->assertEquals($before, [app(ExchangeRateService::class)->current($this->property, 'EUR')->posting_rate, app(ExchangeRateService::class)->current($this->property, 'JPY')]);
        // Ham satırların hepsi durur; durumlar raporda
        $this->assertSame(13, DB::table('pms_fidelio_daily_totals')->where('source_view', 'PRO_EXCHANGERATES')->count());
        $status = collect(FidelioDailyService::state($this->property)['rates'])->pluck('status', 'short')->all();
        $this->assertSame(['TRL' => 'base', 'EUR' => 'written', 'SFR' => 'not_entered', 'CDN' => 'not_entered', 'EUP' => 'unmapped', 'UST' => 'special', 'JPY' => 'waiting', 'USD' => 'written'], $status);
    }

    /** Canlı sayılar (21 ve 22.12.2026): kur olduğu gibi, EUP / USP kendi satırına */
    public function test_eup_and_usp_go_to_their_own_rows(): void
    {
        $this->businessDate('2026-12-23');
        $this->source->data['PRO_ISV_ZCUR'][] = self::zcur(8, 'USP', 'USD');
        foreach (['EUP', 'USP'] as $code) {
            DB::table('pms_currencies')->insertOrIgnore(['code' => $code, 'name' => $code, 'is_active' => true]);
        }
        foreach (['EUR' => 54.98, 'USD' => 51.45, 'EUP' => 54.98, 'USP' => 51.45] as $code => $rate) {
            $this->own($code, '2026-12-23', $rate);
        }
        $live = ['2026-12-21' => ['55.0322', '55.03', '51.3241', '51.32'], '2026-12-22' => ['54.9999', '55', '51.4406', '51.44']];
        foreach ($live as $d => [$eur, $eup, $usd, $usp]) {
            array_push($this->source->data['PRO_EXCHANGERATES'], self::rate($d, 2, 'EUR', $eur), self::rate($d, 5, 'EUP', $eup), self::rate($d, 7, 'USD', $usd), self::rate($d, 8, 'USP', $usp));
        }
        $this->run_('20261220-20261231');
        $w = $this->written();
        foreach ($live as $d => $rates) {
            $this->assertSame(array_map(floatval(...), $rates), [$w["EUR|{$d}|day"], $w["EUP|{$d}|day"], $w["USD|{$d}|day"], $w["USP|{$d}|day"]]);
        }
        $this->assertSame(['5', '2'], [DB::table('pms_currencies')->where('code', 'EUP')->value('legacy_id'), DB::table('pms_currencies')->where('code', 'EUR')->value('legacy_id')]);
    }

    public function test_inverted_rate_and_iso_conflict_are_reported_not_written(): void
    {
        $this->own('EUR', '2026-11-28', 54.50);
        $this->own('USD', '2026-11-28', 51.40);
        array_push($this->source->data['PRO_ISV_ZCUR'], self::zcur(8, 'USX', 'USD'), self::zcur(10, 'SWF', 'CHF'));   // CHF: SFR ve SWF, hangisi belirsiz
        $this->source->data['PRO_EXCHANGERATES'] = [self::rate('2026-11-27', 2, 'EUR', '0.0183'), self::rate('2026-11-27', 7, 'USD', '51.3'), self::rate('2026-11-27', 8, 'USX', '32.4')];
        $this->run_('20261101-20261130');
        $status = collect(FidelioDailyService::state($this->property)['rates'])->pluck('status', 'short');
        $this->assertSame(['inverted', 'written', 'unmapped'], [$status['EUR'], $status['USD'], $status['USX']]);
        $this->assertSame(['unmapped', 'unmapped', null], [$status['SFR'], $status['SWF'], DB::table('pms_currencies')->where('code', 'CHF')->value('legacy_id')]);
        $this->assertSame(51.3, $this->written()['USD|2026-11-27|day']);
        $this->assertCount(3, $this->written());
    }

    public function test_currency_and_room_type_ids_are_filled_and_hotel_values_kept(): void
    {
        DB::table('pms_currencies')->where('code', 'USD')->update(['legacy_id' => '99']);
        DB::table('pms_room_types')->where('id', $this->type)->update(['name' => 'Otelin adı', 'max_occupancy' => 5, 'legacy_id' => null]);
        $this->source->data['YCAD'] = [['YCAD_ID' => '1', 'YCAD_SHORTDESC' => 'DLX', 'YCAD_LONGDESC' => 'Deluxe', 'YCAD_DISPLORDER' => '3', 'YCAD_INACTIVE' => '0', 'YCAD_EMAIL' => null]];
        $this->source->data['YCAT'] = [
            ['YCAT_ID' => '11', 'YCAT_SHORTDESC' => 'DBL', 'YCAT_LONGDESC' => 'Double', 'YCAT_MINNOOFPERSONS' => '1', 'YCAT_MAXNOOFPERSONS' => '3', 'YCAT_DONTSELLALONE' => '0',
                'YCAT_SUITE' => '1', 'YCAT_YIELDABLE' => '1', 'YCAT_DISABLED' => '0'],
            ['YCAT_ID' => '12', 'YCAT_SHORTDESC' => 'ZZZ', 'YCAT_LONGDESC' => 'Yok'],
        ];
        $types = DB::table('pms_room_types')->count();
        $this->run_('20261101-20261130');
        $this->run_('20261101-20261130');

        $t = DB::table('pms_room_types')->find($this->type);
        $this->assertSame(['11', 'Otelin adı', 5, 1, 0, 1], [$t->legacy_id, $t->name, (int) $t->max_occupancy, (int) $t->min_persons, (int) $t->not_sold_alone, (int) $t->is_suite]);
        $this->assertSame($types, DB::table('pms_room_types')->count(), 'oda tipi açılmaz');
        $this->assertSame(['DLX', 'Deluxe'], array_values((array) DB::table('pms_room_classes')->where('property_id', $this->property)->where('legacy_id', '1')->first(['code', 'name'])));
        $this->assertSame(['3', '99', '2'], [DB::table('pms_currencies')->where('code', 'CHF')->value('legacy_id'), DB::table('pms_currencies')->where('code', 'USD')->value('legacy_id'),
            DB::table('pms_currencies')->where('code', 'EUR')->value('legacy_id')]);
        $gaps = DB::table('pms_legacy_field_gaps')->where('entity', 'room_types')->where('kind', '<>', 'columns')->get()->mapWithKeys(fn ($g) => [$g->column_name.'|'.$g->kind => (int) $g->non_empty]);
        $this->assertSame([1, 1, 1, 1], [$gaps['YCAT_LONGDESC|kept_rs_pms'], $gaps['YCAT_MAXNOOFPERSONS|kept_rs_pms'], $gaps['YCAT_YIELDABLE|unmapped'], $gaps['YCAT_SHORTDESC|unknown_code']]);
        $this->assertSame('1', json_decode((string) DB::table('pms_legacy_extras')->where('entity', 'room_types')->where('legacy_id', '11')->value('data'), true)['YCAT_YIELDABLE']);
    }

    public function test_daily_comparison_page_and_csv(): void
    {
        $this->book('2026-12-02', '2026-12-04');
        $tentative = $this->book('2026-12-03', '2026-12-04', ['adults' => 1]);
        DB::table('pms_reservations')->where('id', $tentative->id)->update(['status' => 'tentative']);
        $this->source->data['PRO_YEARVIEW_NEW'] = [
            self::year('2026-12-02', ['DEFNOOFROOMS' => '1', 'DEFADULTNO' => '2', 'DEFEXPROOM' => '1']),
            self::year('2026-12-03', ['DEFNOOFROOMS' => '4', 'DEFADULTNO' => '2', 'TENTNOOFROOMS' => '1']),
            self::year('2026-12-04', ['DEFDEPROOM' => '1', 'DEFNOOFROOMS' => '2', 'DEFHUSENOOFROOMS' => '2', 'DEFBLOCKSUBSTRACT' => '5']),
        ];
        $this->source->data['PRO_DAILYROOMRATETOTAL'] = [['YDET_DATE' => '2026-12-02 00:00:00', 'PENSION_GROSS' => '900']];
        $this->run_('20261201-20261210');

        $days = app(DailyOccupancyService::class)->run($this->property, '2026-12-02', '2026-12-05')['days'];
        $cell = fn (string $d, string $m) => [$days[$d]['cells'][$m]['fidelio'], $days[$d]['cells'][$m]['rs'], $days[$d]['cells'][$m]['state']];
        $this->assertSame([1, 1, 'ok'], $cell('2026-12-02', 'definite'));
        $this->assertSame([1, 1, 'ok'], $cell('2026-12-02', 'arrivals'));
        $this->assertSame([900.0, 1000.0, 'unverified'], $cell('2026-12-02', 'revenue'));
        $this->assertSame([4, 1, 'diff'], $cell('2026-12-03', 'definite'));
        $this->assertSame([1, 1, 'ok'], $cell('2026-12-03', 'tentative'));
        $this->assertSame([1, 1, 'ok'], $cell('2026-12-04', 'departures'));
        $this->assertSame([2, 0, 'unverified'], $cell('2026-12-04', 'definite'));   // ev kullanımı dahil mi belirsiz
        $this->assertSame([2, 0, 'diff'], $cell('2026-12-04', 'house'));
        $this->assertSame([5, 0, 'unverified'], $cell('2026-12-04', 'block_definite'));
        $this->assertSame([null, 0, 'none'], $cell('2026-12-05', 'definite'));

        $this->actingAs($this->user());
        $url = ['from' => '02.12.2026', 'to' => '05.12.2026'];
        $this->get(route('migration.daily', $url))->assertOk()->assertSee('02.12.2026')->assertSee(route('reservations.navigator', ['stay' => '03.12.2026']), false);
        $this->get(route('migration.daily', $url + ['diff' => 1]))->assertOk()->assertSee('data-day="2026-12-03"', false)->assertDontSee('data-day="2026-12-02"', false);
        $csv = $this->get(route('migration.daily.export', $url))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-12-03;4;1;', $csv);
        $this->get(route('reservations.navigator', ['stay' => '03.12.2026']))->assertOk()->assertSee($tentative->confirmation_number);
        $this->get(route('reservations.navigator', ['stay' => '02.12.2026']))->assertOk()->assertDontSee($tentative->confirmation_number);

        $this->post(route('migration.daily.read'), $url)->assertRedirect();
        $this->assertSame('20261202-20261205', DB::table('pms_fidelio_sync_requests')->where('kind', 'daily')->value('entity'));
        $this->get(route('setup.fidelio-sync'))->assertOk();
    }

    public function test_page_and_reading_need_permission(): void
    {
        $this->actingAs($this->user('FOA'))->get(route('migration.daily'))->assertForbidden();
        $this->actingAs($this->user('ACC'))->get(route('migration.daily'))->assertOk()->assertDontSee(route('migration.daily.read'), false);
        $this->post(route('migration.daily.read'))->assertForbidden();
    }

    public function test_command_runs_through_the_request_queue(): void
    {
        $this->source->data['PRO_YEARVIEW_NEW'] = [self::year('2026-11-20')];
        $this->assertSame(0, Artisan::call('pms:fidelio-daily', ['--from' => '2026-11-01', '--to' => '2026-11-30']));
        $this->assertSame('done', DB::table('pms_fidelio_sync_requests')->where('kind', 'daily')->value('status'));
        $this->assertSame(1, Artisan::call('pms:fidelio-daily', ['--from' => 'yarın', '--to' => '2026-11-30']));
    }

    public function test_unreadable_definition_table_does_not_stop_daily_totals(): void
    {
        $this->source->data['PRO_YEARVIEW_NEW'] = [self::year('2026-11-20')];
        $this->source->failOn = 'YCAT';
        $r = app(FidelioRequests::class)->runNow($this->property, 'daily', '20261101-20261130');
        $this->assertSame('done', $r->status);
        $this->assertSame(1, DB::table('pms_fidelio_daily_totals')->count());
        $this->assertStringContainsString('V8LIVE.YCAT', json_decode($r->result, true)['definition_errors'][0]);
        $this->actingAs($this->user())->get(route('migration.daily'))->assertOk()->assertSee('data-definition-errors', false)->assertSee('V8LIVE.YCAT');
        $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee(__('pms.recon_daily.definition_errors'))->assertSee('V8LIVE.YCAT');
        $this->source->failOn = 'PRO_ISV_ZCUR';
        $this->assertSame('done', app(FidelioRequests::class)->runNow($this->property, 'daily', '20261101-20261130')->status);
        $this->source->failOn = null;
        $this->run_('20261101-20261130');
        $this->assertSame([], FidelioDailyService::state($this->property)['definition_errors']);
    }

    private function migration(string $mode, bool $enabled = true): void
    {
        MigrationSettings::forget($this->property);
        MigrationSettings::for($this->property)->update(['mode' => $mode, 'modules' => ['fidelio_daily' => ['enabled' => $enabled]]], null);
        MigrationSettings::forget($this->property);
    }

    public function test_nightly_reading_runs_once_only_in_migration_modes_without_history(): void
    {
        for ($d = '2026-09-01'; $d < '2026-12-31'; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            $this->source->data['PRO_YEARVIEW_NEW'][] = self::year($d);
        }
        $nightly = function (): int {
            $before = count($this->source->queries);
            Artisan::call('pms:fidelio-daily', ['--scheduled' => true]);

            return count($this->source->queries) - $before;
        };
        $this->migration('parallel');
        $this->assertSame(0, $nightly(), 'bağlantı girilmemiş');
        app(FidelioSyncService::class)->save($this->property, ['driver' => 'odbc', 'dsn' => 'FIDELIO'], null);
        $this->migration('done');
        $this->assertSame(0, $nightly());
        $this->migration('sync', false);
        $this->assertSame(0, $nightly());

        $this->assertSame([true, false, true, false], array_map([FidelioDailyService::class, 'connected'],
            [['dsn' => 'F'], ['dsn' => ''], ['driver' => 'jdbc', 'host' => '10.0.0.5', 'dsn' => null], ['driver' => 'jdbc', 'host' => null, 'dsn' => 'F']]));

        // Süre yetmezse kaldığı yerden sürer; biten gün yeniden okunmaz; geçmişe inmez
        $this->migration('sync');
        FidelioDailyService::$budget = 0;
        $nightly();
        $this->assertSame([0, null], [DB::table('pms_fidelio_daily_totals')->count(), FidelioDailyService::state($this->property)['forward_done']]);
        FidelioDailyService::$budget = 120;
        $this->assertGreaterThan(10, $nightly());
        $this->assertSame(0, $nightly());
        $this->assertSame(['2026-11-01', false], [substr((string) DB::table('pms_fidelio_daily_totals')->min('business_date'), 0, 10), FidelioDailyService::state($this->property)['history_done']]);

        // Dünden yarım kalan okuma baştan başlar: son günler yenilenir
        $this->travel(1)->days();
        DB::table('pms_settings')->where('key', FidelioDailyService::KEY)->update(['value' => json_encode(['forward' => '2027-06-01', 'forward_on' => '2026-12-01'] + FidelioDailyService::state($this->property))]);
        $this->assertGreaterThan(10, $nightly());
        $this->assertStringContainsString('2026-11-01', implode("\n", array_slice($this->source->queries, -90)));

        // Ertesi gece yeniden; hata üst üste üç denemede bırakılır
        $this->travel(1)->days();
        $this->source->failOn = 'PRO_YEARVIEW_NEW';
        $this->assertGreaterThan(0, $nightly());
        $nightly();
        $nightly();
        $this->assertSame(0, $nightly());
        $this->get('/')->assertRedirect();
        $this->actingAs($this->user())->get(route('setup.migration'))->assertOk()->assertSee('data-module="fidelio_daily"', false);
    }

    /** Kesin sınır (SIGALRM) çocuk süreci öldürünce istek hata olarak kapanır, istisna zamanlayıcıyı düşürmez. */
    public function test_killed_child_process_returns_an_exit_code(): void
    {
        $spawn = new \ReflectionMethod(FidelioSyncService::class, 'spawn');
        $this->assertSame(142, $spawn->invoke(app(FidelioSyncService::class), ['sh', '-c', 'kill -ALRM $$'], 10));
    }

    public function test_slice_shrinks_after_the_process_was_killed_and_grows_back(): void
    {
        $this->source->data['PRO_YEARVIEW_NEW'] = [self::year('2026-11-20')];
        DB::table('pms_settings')->insert(['property_id' => $this->property, 'key' => FidelioDailyService::KEY, 'value' => json_encode(['busy_days' => 31])]);
        $this->run_('20261101-20261130');
        $this->assertStringContainsString("WDAT_DATE < TO_DATE('2026-11-16'", implode("\n", $this->source->queries));
        $this->assertSame([30, null], [FidelioDailyService::state($this->property)['slice_days'], FidelioDailyService::state($this->property)['busy_days']]);
    }

    public function test_migrations_can_be_rerun_and_rolled_back(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('MariaDB şema değişikliği test işlemini bitirir; elle denendi.');
        }
        foreach (['2026_12_29_100000_create_fidelio_daily_totals', '2026_12_29_110000_exchange_rate_rule_rounding'] as $name) {
            $migration = require database_path("migrations/{$name}.php");
            $migration->up();
            $migration->down();
            $migration->down();
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumns('pms_room_types', ['min_persons', 'not_sold_alone', 'is_suite']) && Schema::hasTable('pms_fidelio_daily_totals')
            && Schema::hasColumn('pms_exchange_rate_rules', 'round_decimals'));
        $this->assertGreaterThan(0, DB::table('pms_exchange_rate_rules')->count());
    }

    /** 1. yayında elle ve yuvarlamasız açılan EUP / USP kuralı otomatik olur; personelin dokunduğu kural değişmez; göç yeniden çalışabilir. */
    public function test_pay_currency_rules_become_automatic_unless_staff_changed_them(): void
    {
        $m = require database_path('migrations/2026_12_29_120000_pay_currency_rules_auto.php');
        foreach (['EUP', 'USP'] as $code) {
            DB::table('pms_currencies')->insertOrIgnore(['code' => $code, 'name' => $code, 'is_active' => true]);
        }
        $user = User::create(['username' => 'KUR', 'name' => 'Kur', 'email' => 'kur@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true])->id;
        $q = fn (string $code) => DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)->where('currency_code', $code);
        $open = function (string $code, string $bank, array $extra = []) use ($q) {   // 2026_12_28_240000'in açtığı hâl
            $q($code)->delete();
            DB::table('pms_exchange_rate_rules')->insert($extra + ['property_id' => $this->property, 'currency_code' => $code, 'source_currency_code' => $bank, 'base' => 'forex_buy',
                'is_auto' => false, 'created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-20 10:00:01']);
        };
        $rule = function (string $code) use ($q): array {
            $r = $q($code)->first();

            return [(bool) $r->is_auto, $r->base, $r->round_decimals === null ? null : (int) $r->round_decimals, (float) $r->rate_margin_pct, (float) $r->cash_margin_pct, (float) $r->ratecode_margin_pct];
        };
        $auto = [true, 'forex_sell', 2, 0.0, 0.0, 0.0];
        $open('EUP', 'EUR');
        $open('USP', 'USD');
        $m->up();
        $this->assertSame([$auto, $auto], [$rule('EUP'), $rule('USP')]);

        // Personel sonra elleye alırsa yeniden çalıştırma dokunmaz
        $q('EUP')->update(['is_auto' => false, 'round_decimals' => null, 'updated_by' => $user, 'updated_at' => '2026-12-22 09:00:00']);
        $m->up();
        $this->assertFalse($rule('EUP')[0]);
        $q('EUP')->update(['updated_by' => null]);   // kaydeden kullanıcı silindi
        $m->up();
        $this->assertFalse($rule('EUP')[0]);
        foreach ([['cash_margin_pct' => -5], ['round_decimals' => 4], ['source_currency_code' => 'GBP']] as $changed) {
            $open('EUP', 'EUR', $changed);
            $before = $rule('EUP');
            $m->up();
            $this->assertSame($before, $rule('EUP'));
        }

        // Yeni kurulum: seeder aynı değerleri açar
        $q('EUP')->delete();
        $q('USP')->delete();
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->assertSame([$auto, $auto], [$rule('EUP'), $rule('USP')]);
        $this->assertSame(['EUR', 'USD'], [$q('EUP')->value('source_currency_code'), $q('USP')->value('source_currency_code')]);
    }
}
