<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\NightAudit\Services\DimensionStatistics;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Rates\Models\TransactionCode;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** Günlük istatistik boyutları: market, kaynak, fiyat kodu, uyruk, acenta, şirket (Suite8 Statistics by …). docs/03. */
class DimensionStatisticsTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
    }

    private function rows(string $dimension, string $bd = '2026-12-01')
    {
        return DB::table('pms_daily_statistics')->where('property_id', $this->property)->where('business_date', $bd)->where('dimension', $dimension)->get();
    }

    public function test_night_audit_writes_every_dimension_and_they_add_up_to_total(): void
    {
        $runId = app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $total = DB::table('pms_daily_statistics')->where('property_id', $this->property)->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertGreaterThan(0, (int) $total->rooms_sold);
        $roomRevenue = (float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $this->property)->where('p.business_date', '2026-12-01')->where('t.type', 'revenue')->where('t.revenue_bucket', 'room')
            ->sum('p.net_amount');
        foreach (DimensionStatistics::DIMENSIONS as $dimension) {
            $rows = $this->rows($dimension);
            $this->assertNotEmpty($rows, $dimension);
            $this->assertSame((int) $total->rooms_sold, (int) $rows->sum('rooms_sold'), $dimension.' oda gecesi toplamı');
            $this->assertEqualsWithDelta($roomRevenue, (float) $rows->sum('room_revenue'), 0.01, $dimension.' oda geliri');
            $this->assertSame(0, (int) $rows->sum('rooms_available'));
        }
        $result = json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'statistics')->value('result'), true);
        $this->assertSame(DimensionStatistics::DIMENSIONS, array_keys($result['dimensions']));

        // Yılmaz (1102): uyruğu ve fiyat kodu kendi satırında
        $yilmaz = DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->where('rm.number', '1102')->where('r.status', 'in_house')->first(['p.nationality_code']);
        $this->assertGreaterThanOrEqual(1, (int) $this->rows('nationality')->firstWhere('dimension_key', (string) $yilmaz->nationality_code)?->rooms_sold);
    }

    /**
     * HATA-131: günübirlik gece boyut satırlarında da satılan odaya / kişiye sayılmaz; oda tipi satırının geliri gelir kayıtlarından gelir
     * (gece tutarından değil) ve oda dışı geliri de içerir; rezervasyonsuz hesap (FA) gelirleri '' anahtarına. Her boyut toplam satırını verir.
     */
    public function test_every_dimension_adds_up_to_total_with_day_use_and_account_revenue(): void
    {
        $dayUse = $this->dayUseAndAccountRevenue();
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $total = $this->rows('total')->first();
        $this->assertGreaterThan(0, (int) $total->rooms_sold);
        $this->assertGreaterThan((float) $total->room_revenue, (float) $total->total_revenue);
        $dayUseAdults = (int) DB::table('pms_reservation_nights')->where('reservation_id', $dayUse)->where('stay_date', '2026-12-01')->where('status', 'posted')->sum('adults');
        $this->assertGreaterThan(0, $dayUseAdults, 'günübirlik gecesi yazılmış olmalı');

        $columns = ['rooms_sold', 'rooms_comp', 'rooms_house_use', 'adults', 'children', 'room_revenue', 'room_revenue_gross', 'total_revenue', 'total_revenue_gross',
            'breakfast_revenue', 'fnb_revenue', 'minibar_revenue', 'other_revenue'];
        foreach (['room_type', ...DimensionStatistics::DIMENSIONS] as $dimension) {
            $rows = $this->rows($dimension);
            foreach ($columns as $column) {
                $this->assertEqualsWithDelta((float) $total->{$column}, (float) $rows->sum($column), 0.011, "{$dimension}.{$column} toplam satırını vermeli");
            }
        }
        $types = $this->rows('room_type');
        $this->assertGreaterThan((float) $types->sum('room_revenue'), (float) $types->sum('total_revenue'), 'oda tipi toplam geliri oda gelirine eşit kalmamalı');
        $accountRevenue = (float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('t.type', 'revenue')
            ->where('p.property_id', $this->property)->where('p.business_date', '2026-12-01')->whereNull('p.reservation_id')->sum('p.net_amount');
        $this->assertGreaterThan(0, $accountRevenue);
        $this->assertEqualsWithDelta($accountRevenue, (float) $types->firstWhere('dimension_key', '')?->total_revenue, 0.011, 'FA gelirleri oda tipi dışı satırda');
    }

    /** HATA-131 senaryosu: içerideki bir rezervasyon günübirlik, misafire ve rezervasyonsuz hesaba (FA) oda ve oda dışı gelir. @return int günübirlik rezervasyon */
    /**
     * HATA-139 (Suite8): paylaşımlı oda bir satılan oda; kişiler ayrı ayrı. Oda birincil paylaşanın (küçük numaralı rezervasyon) boyutuna
     * yazılır. Gece kapanışı, oda tipi / boyut satırları, Manager ve Bütçe / Gerçekleşen raporları aynı sayıyı verir; boyutlar toplamı tutar.
     */
    public function test_shared_room_counts_once_everywhere_and_dimensions_still_add_up(): void
    {
        $pair = DB::table('pms_reservations as r')->join('pms_reservation_nights as n', 'n.reservation_id', '=', 'r.id')
            ->where('r.property_id', $this->property)->where('r.status', 'in_house')->where('r.is_day_use', false)->whereNull('r.share_group_id')
            ->where('n.stay_date', '2026-12-01')->where('n.status', '<>', 'cancelled')->orderBy('r.id')->limit(2)->pluck('r.id')->all();
        $this->assertCount(2, $pair);
        [$first, $second] = $pair;
        DB::table('pms_reservations')->whereIn('id', $pair)->update(['share_group_id' => $first]);
        DB::table('pms_reservations')->where('id', $second)->update(['room_id' => DB::table('pms_reservations')->where('id', $first)->value('room_id')]);
        $profile = DB::table('pms_reservations')->where('id', $second)->value('profile_id');
        DB::table('pms_profiles')->where('id', $profile)->update(['nationality_code' => 'ZW']);   // ikinci paylaşanın kendi uyruk satırı

        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('n.property_id', $this->property)
            ->where('n.stay_date', '2026-12-01')->where('n.status', 'posted')->whereIn('r.status', ['in_house', 'checked_out'])->where('r.is_day_use', false);
        $posted = (clone $nights)->count();
        $total = $this->rows('total')->first();
        $this->assertSame($posted - 1, (int) $total->rooms_sold, 'paylaşılan oda bir kez');
        $this->assertSame((int) (clone $nights)->sum('n.adults'), (int) $total->adults, 'kişiler ayrı ayrı');
        $this->assertEqualsWithDelta(round(((int) $total->rooms_sold) / (int) $total->rooms_available * 100, 2), (float) $total->occupancy_pct, 0.001);

        foreach (['room_type', ...DimensionStatistics::DIMENSIONS] as $dimension) {
            $rows = $this->rows($dimension);
            foreach (self::SUMMED as $column) {
                $this->assertEqualsWithDelta((float) $total->{$column}, (float) $rows->sum($column), 0.011, "{$dimension}.{$column} toplam satırını vermeli");
            }
        }
        $zw = $this->rows('nationality')->firstWhere('dimension_key', 'ZW');
        $this->assertSame([0, true], [(int) $zw->rooms_sold, (int) $zw->adults > 0], 'ikinci paylaşan: oda yok, kişi var');

        // Raporlar gece kapanışıyla aynı
        $property = \App\Domain\Core\Models\Property::findOrFail($this->property);
        $day = \Carbon\CarbonImmutable::parse('2026-12-01');
        $manager = collect(app(\App\Domain\Reports\ReportBuilder::class)->run('manager', $property, ['from' => $day, 'to' => $day])['rows']);
        $this->assertSame((int) $total->rooms_sold, $manager->firstWhere('metric', __('pms.reports.metric.rooms_sold'))['day']);
        $ba = collect(app(\App\Domain\Reports\ReportBuilder::class)->run('budget_actual', $property, ['from' => $day, 'to' => $day])['rows']);
        $this->assertSame((int) $total->rooms_sold, $ba->firstWhere('metric', __('pms.reports.metric.rooms_sold'))['actual_value']);

        // Geri doldurma (backfill) aynı sayıyı yazar
        $this->artisan('pms:statistics-backfill', ['--from' => '2026-12-01', '--to' => '2026-12-01', '--overwrite' => true, '--totals' => true])->assertSuccessful();
        $this->assertSame((int) $total->rooms_sold, (int) $this->rows('total')->first()->rooms_sold);
        $this->assertSame(0, (int) $this->rows('nationality')->firstWhere('dimension_key', 'ZW')->rooms_sold);
    }

    private function dayUseAndAccountRevenue(): int
    {
        $dayUse = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->value('id');
        DB::table('pms_reservations')->where('id', $dayUse)->update(['is_day_use' => true]);
        $postings = app(PostingService::class);
        $guest = Folio::query()->where('reservation_id', DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')
            ->where('id', '!=', $dayUse)->orderBy('id')->value('id'))->where('window', 1)->firstOrFail();
        $postings->charge($guest, TransactionCode::find($this->code('320')), 250);
        $postings->charge($guest, TransactionCode::find($this->code('100')), 1000, 1, 'Oda düzeltme');   // gecesiz oda geliri
        $account = Folio::create(['property_id' => $this->property, 'folio_number' => '9077', 'name' => 'Kapı Önü', 'type' => 'house_account',
            'window' => 1, 'status' => 'open', 'opened_business_date' => '2026-12-01']);
        $postings->charge($account, TransactionCode::find($this->code('320')), 120);
        $postings->charge($account, TransactionCode::find($this->code('100')), 300);

        return (int) $dayUse;
    }

    /** @return array<string, float> sütun => oda tipi satırları toplamı */
    private function roomTypeSums(): array
    {
        $rows = $this->rows('room_type');

        return array_map(fn ($c) => round((float) $rows->sum($c), 2), array_combine(self::SUMMED, self::SUMMED));
    }

    private const SUMMED = ['rooms_sold', 'rooms_comp', 'rooms_house_use', 'adults', 'children', 'room_revenue', 'room_revenue_gross', 'total_revenue',
        'total_revenue_gross', 'breakfast_revenue', 'fnb_revenue', 'minibar_revenue', 'other_revenue'];

    /**
     * pms:statistics-backfill oda tipi satırlarını da gece kapanışıyla aynı kodla (HATA-131) yazar: --overwrite eski (HATA-131 öncesi) satırları
     * düzeltir, satırı olmayan / envanteri olmayan geçmiş günü (Fidelio) doldurur; toplam satırına dokunmaz. Toplamlar toplam satırına eşit.
     */
    public function test_backfill_rewrites_room_type_rows_to_match_total(): void
    {
        $this->dayUseAndAccountRevenue();
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $total = (array) $this->rows('total')->first();
        $expected = array_map(fn ($c) => round((float) $total[$c], 2), array_combine(self::SUMMED, self::SUMMED));
        $this->assertEquals($expected, $this->roomTypeSums());
        $written = $this->rows('room_type')->map(fn ($r) => [$r->dimension_key, (int) $r->rooms_sold, (float) $r->total_revenue, (int) $r->rooms_available])->sortBy(0)->values()->all();

        // HATA-131 öncesi hâl: günübirlik satılan odada, oda tipi geliri gece tutarı, toplam gelir = oda geliri, FA satırı yok
        DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')->where('dimension_key', '')->delete();
        DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')
            ->update(['rooms_sold' => DB::raw('rooms_sold + 1'), 'room_revenue' => DB::raw('room_revenue + 100'), 'total_revenue' => DB::raw('room_revenue + 100')]);
        $this->assertNotEquals($expected, $this->roomTypeSums());

        $this->artisan('pms:statistics-backfill')->assertSuccessful();   // satırı olan gün --overwrite olmadan değişmez
        $this->assertNotEquals($expected, $this->roomTypeSums());

        $this->artisan('pms:statistics-backfill', ['--overwrite' => true])->assertSuccessful();
        $this->assertEquals($expected, $this->roomTypeSums());
        $this->assertSame($written, $this->rows('room_type')->map(fn ($r) => [$r->dimension_key, (int) $r->rooms_sold, (float) $r->total_revenue, (int) $r->rooms_available])->sortBy(0)->values()->all());
        $this->assertEquals($total, (array) $this->rows('total')->first(), 'toplam satırına dokunulmaz');

        // Fidelio geçmişi gibi: oda tipi satırı ve envanteri olmayan gün --overwrite olmadan doldurulur (envanter 0)
        DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')->delete();
        DB::table('pms_inventory_daily')->where('date', '2026-12-01')->delete();
        $this->artisan('pms:statistics-backfill')->assertSuccessful();
        $this->assertEquals($expected, $this->roomTypeSums());
        $this->assertSame(0, (int) $this->rows('room_type')->sum('rooms_available'));
    }

    /**
     * Düşük f: eski toplam satırı (HATA-116 öncesi günübirlik sayılmış, gelir 6,67 farklı) --overwrite ile değişmez; --overwrite --totals
     * aynı kodla kayıtlardan yeniden yazar, oda tipleri toplamına eşitler. --totals --overwrite'sız reddedilir.
     */
    public function test_backfill_totals_rewrites_total_row_only_when_asked(): void
    {
        $this->dayUseAndAccountRevenue();
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $clean = fn () => collect((array) $this->rows('total')->first())->except(['id', 'created_at', 'updated_at'])->all();
        $good = $clean();
        $expected = array_map(fn ($c) => round((float) $good[$c], 2), array_combine(self::SUMMED, self::SUMMED));
        $this->assertEquals($expected, $this->roomTypeSums());

        DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')
            ->update(['rooms_sold' => DB::raw('rooms_sold + 1'), 'room_revenue' => DB::raw('room_revenue + 6.67'), 'total_revenue' => DB::raw('total_revenue + 6.67')]);
        $old = $clean();

        $this->artisan('pms:statistics-backfill', ['--totals' => true])->assertFailed();
        $this->artisan('pms:statistics-backfill', ['--overwrite' => true])->assertSuccessful();
        $this->assertEquals($old, $clean(), 'varsayılan: toplam satırına dokunulmaz');

        $this->artisan('pms:statistics-backfill', ['--overwrite' => true, '--totals' => true])->assertSuccessful();
        $this->assertEquals($good, $clean(), 'toplam satırı kayıtlardan yeniden yazılır');
        $this->assertEquals($expected, $this->roomTypeSums());
    }

    /**
     * Düşük i: --totals günlük geliri (pms_daily_revenue) de istatistikle aynı kayıt kümesinden yeniden yazar (Manager = Daily Revenue,
     * Suite8); kapanış bitmeden bir saniye önce yazılmış minibar kaydı ikisine de girer. Gece kapanışı tamamlanmamış güne toplam satırı ve
     * günlük gelir yazılmaz, not düşülür.
     */
    public function test_backfill_totals_rebuilds_daily_revenue_and_skips_days_without_audit(): void
    {
        $this->dayUseAndAccountRevenue();
        $folio = Folio::query()->where('reservation_id', DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->value('id'))
            ->where('window', 1)->firstOrFail();
        $late = app(PostingService::class)->charge($folio, TransactionCode::find($this->code('350')), 8);   // minibar
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $revenue = fn () => round((float) DB::table('pms_daily_revenue')->where('property_id', $this->property)->where('business_date', '2026-12-01')->sum('net_amount'), 2);
        $total = fn () => round((float) $this->rows('total')->first()->total_revenue, 2);
        $this->assertSame($total(), $revenue());

        // Kapanış biterken (gelir ve istatistik yazıldıktan sonra) kapanan güne düşmüş minibar kaydı: o günkü satırlarda yok (eski günlerdeki hâl;
        // mali kayıt değiştirilemediği için satırlardan düşülerek kurulur)
        $net = round((float) $late->net_amount, 2);
        DB::table('pms_daily_revenue')->where('business_date', '2026-12-01')->where('transaction_code_id', $late->transaction_code_id)
            ->update(['net_amount' => DB::raw("net_amount - {$net}"), 'postings_count' => DB::raw('postings_count - 1')]);
        DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')
            ->update(['total_revenue' => DB::raw("total_revenue - {$net}"), 'minibar_revenue' => DB::raw("minibar_revenue - {$net}")]);

        $this->artisan('pms:statistics-backfill', ['--overwrite' => true])->assertSuccessful();   // varsayılan: ikisine de dokunmaz
        $this->assertSame([$total(), $total()], [$revenue(), $total()]);

        $before = $total();
        $this->artisan('pms:statistics-backfill', ['--overwrite' => true, '--totals' => true, '--from' => '2026-11-25'])
            ->expectsOutputToContain('gece kapanışı tamamlanmamış günlerde toplam satırı ve günlük gelir yazılmadı')->assertSuccessful();
        $this->assertEqualsWithDelta($before + $net, $total(), 0.011);
        $this->assertSame($total(), $revenue(), 'Manager ile Daily Revenue aynı');
        $this->assertGreaterThan(0, (int) DB::table('pms_daily_statistics')->where('business_date', '<', '2026-12-01')->where('dimension', 'room_type')->count(), 'önceki günler veri içeriyor');
        $this->assertSame(0, DB::table('pms_daily_statistics')->where('business_date', '<', '2026-12-01')->where('dimension', 'total')->count(), 'kapanışsız güne toplam satırı yok');
        $this->assertSame(0, DB::table('pms_daily_revenue')->where('business_date', '<', '2026-12-01')->count(), 'kapanışsız güne günlük gelir yok');
    }

    public function test_backfill_fills_past_days_with_data_only_and_is_idempotent(): void
    {
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $before = $this->rows('market_segment')->map(fn ($r) => [$r->dimension_key, (int) $r->rooms_sold, (float) $r->room_revenue])->all();
        DB::table('pms_daily_statistics')->whereIn('dimension', DimensionStatistics::DIMENSIONS)->delete();

        $this->artisan('pms:statistics-backfill')->assertSuccessful();
        $this->assertSame($before, $this->rows('market_segment')->map(fn ($r) => [$r->dimension_key, (int) $r->rooms_sold, (float) $r->room_revenue])->all());
        $count = DB::table('pms_daily_statistics')->whereIn('dimension', DimensionStatistics::DIMENSIONS)->count();
        $this->artisan('pms:statistics-backfill', ['--overwrite' => true])->assertSuccessful();
        $this->assertSame($count, DB::table('pms_daily_statistics')->whereIn('dimension', DimensionStatistics::DIMENSIONS)->count());
        $this->assertSame(0, DB::table('pms_daily_statistics')->where('business_date', '2026-11-01')->count());   // verisiz gün yazılmaz
    }
}
