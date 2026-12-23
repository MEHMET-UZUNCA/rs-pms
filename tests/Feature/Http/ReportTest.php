<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\Audit\Audit;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ReportTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_every_report_renders_on_screen_print_and_csv(): void
    {
        $this->actingAs($this->user)->get('/reports')->assertOk()->assertSee('data-report-tree', false)->assertSee('Department Code Totals');
        foreach (array_keys(ReportCatalog::REPORTS) as $key) {
            $filters = ['r' => $key, 'show' => 1, 'from' => '01.11.2026', 'to' => '15.12.2026'];
            $this->assertTrue(\Illuminate\Support\Facades\Lang::has('pms.reports.r.'.$key, 'tr') && \Illuminate\Support\Facades\Lang::has('pms.reports.r.'.$key, 'en'), $key.': rapor adı iki dilde');
            $this->actingAs($this->user)->get('/reports?'.http_build_query($filters))->assertOk()->assertSee('data-report-table', false);
            $this->actingAs($this->user)->get('/reports?'.http_build_query(['format' => 'print'] + $filters))->assertOk()->assertSee(__('pms.reports.r.'.$key));
            $csv = $this->actingAs($this->user)->get('/reports?'.http_build_query(['format' => 'csv'] + $filters));
            $csv->assertOk();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->streamedContent());
        }
    }

    /**
     * Suite8 gibi rapor numarası (otelin Fidelio ekranından; uydurulmaz): ağaçta ve başlıkta numara önde, numarayla aranır; basılı
     * raporda numara, parametre satırı ve sayfa n / m; CSV adında numara.
     */
    public function test_fidelio_report_numbers_in_tree_print_and_csv(): void
    {
        $numbers = array_merge(...array_values(ReportCatalog::FIDELIO));
        $this->assertSame($numbers, array_values(array_unique($numbers)), 'numara tekil');
        foreach (ReportCatalog::FIDELIO as $key => $list) {
            $this->assertTrue(isset(ReportCatalog::REPORTS[$key]) || isset(ReportCatalog::SCREEN_PRINTS[$key]), $key);
            foreach ($list as $no) {
                $this->assertMatchesRegularExpression('/^[CP]?\d{4}$/', $no);   // C / P: otelin ekranı; harfsiz: Suite8 kılavuzu
            }
        }
        $this->assertSame('C8900 / P4706 '.__('pms.reports.r.manager'), ReportCatalog::label('manager'));
        $this->assertSame(__('pms.reports.r.departures'), ReportCatalog::label('departures'), 'numarası bilinmeyen raporda numara yok');

        $tree = $this->actingAs($this->user)->get('/reports?r=in_house')->assertOk()->assertSee(ReportCatalog::label('in_house'))->getContent();
        $this->assertMatchesRegularExpression('/<span class="font-mono text-\[12px\] text-muted" data-report-number>P4001<\/span> '.preg_quote(e(__('pms.reports.r.in_house')), '/').'<\/a>/', $tree);
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->orderBy('id')->first();
        $print = $this->actingAs($this->user)->get('/reports?r=in_house&format=print&from=t&room_type='.$type->id)->assertOk()
            ->assertSee('<span data-report-number>P4001</span> · '.e(__('pms.reports.r.in_house')), false)
            ->assertSee('data-report-params', false)->assertSee(__('pms.reports.col.room_type').' '.$type->code)
            ->assertSee('content: "'.__('pms.reports.page').' " counter(page) " / " counter(pages)', false)->getContent();
        $this->assertStringContainsString(__('pms.reports.params'), $print);
        $this->actingAs($this->user)->get('/reports?r=departures&format=print')->assertOk()->assertDontSee('data-report-number', false);
        $csv = $this->actingAs($this->user)->get('/reports?r=in_house&format=csv');
        $this->assertStringStartsWith('attachment; filename=rapor-P4001-in_house-', (string) $csv->headers->get('content-disposition'));
    }

    /**
     * Gruplu düzen (Suite8 Crystal: grup başlığı, ayrıntı, grup toplamı, genel toplam): departman toplamları türe, kasa raporu kullanıcıya,
     * fiyat kodu raporu para birimine göre. Ara toplam grubun satırlarının toplamı; grup kolonu ayrıntıdan çıkar, CSV düz kalır.
     */
    public function test_grouped_reports_show_header_subtotal_and_grand_total(): void
    {
        $property = Property::query()->findOrFail($this->property);
        $filters = ['from' => \Carbon\CarbonImmutable::parse('2026-11-01'), 'to' => \Carbon\CarbonImmutable::parse('2026-12-15')];
        foreach (['department_totals' => 'type', 'cashier' => 'user', 'by_rate_code' => 'currency'] as $key => $by) {
            $result = app(ReportBuilder::class)->run($key, $property, $filters);
            $this->assertSame($by, $result['group']['by'], $key);
            $this->assertNotEmpty($result['rows'], $key.': demo verisinde satır var');
            $groups = collect($result['rows'])->groupBy(fn ($r) => (string) $r[$by]);
            // Satırlar grup sırasıyla: aynı grup bir kez ve art arda
            $this->assertSame($groups->keys()->all(), collect($result['rows'])->pluck($by)->map(fn ($v) => (string) $v)->unique()->values()->all(), $key);
            $html = $this->actingAs($this->user)->get('/reports?'.http_build_query(['r' => $key, 'show' => 1, 'from' => '01.11.2026', 'to' => '15.12.2026']))->assertOk()
                ->assertSee('data-report-grouped="'.$by.'"', false)->getContent();
            $this->assertSame($groups->count(), substr_count($html, 'data-report-group='), $key);
            $this->assertSame($groups->count(), substr_count($html, 'data-report-subtotal='), $key);
            $this->assertStringNotContainsString('<th>'.e(__('pms.reports.col.'.$by)).'</th>', $html, $key.': grup kolonu başlıkta yok');
            $sumKey = $result['group']['sum'][count($result['group']['sum']) - 1];
            foreach ($groups as $name => $rows) {
                preg_match('/<tr class="report-subtotal" data-report-subtotal="'.preg_quote(e($name), '/').'">(.*?)<\/tr>/s', $html, $m);
                $this->assertNotEmpty($m, $key.' '.$name);
                $this->assertStringContainsString(number_format(round($rows->sum($sumKey), 2), 2, ',', '.'), $m[1], $key.' '.$name.' ara toplam');
            }
            $this->assertStringContainsString('report-total', $html);
            $print = $this->actingAs($this->user)->get('/reports?'.http_build_query(['r' => $key, 'format' => 'print', 'from' => '01.11.2026', 'to' => '15.12.2026']))->assertOk()->getContent();
            $this->assertSame($groups->count(), substr_count($print, 'data-report-subtotal='), $key.' baskı');
            $csv = $this->actingAs($this->user)->get('/reports?'.http_build_query(['r' => $key, 'format' => 'csv', 'from' => '01.11.2026', 'to' => '15.12.2026']))->streamedContent();
            $this->assertStringContainsString(__('pms.reports.col.'.$by), $csv, $key.': CSV düz, grup kolonu yerinde');
            $this->assertStringNotContainsString(__('pms.reports.subtotal'), $csv);
        }
    }

    /** Ara toplam: gruptaki bütün değerleri boş kolon (ör. fiyat kodu o gece fiyat vermiyor) 0 değil boş yazılır. */
    public function test_subtotal_leaves_columns_without_values_empty(): void
    {
        $html = view('reports._table', ['result' => ['columns' => [['date', 'text'], ['code_price', 'money'], ['rate', 'money']],
            'rows' => [['g' => 'A', 'date' => 'x', 'code_price' => null, 'rate' => 5.0], ['g' => 'A', 'date' => 'y', 'code_price' => null, 'rate' => 7.5]],
            'totals' => null, 'group' => ['by' => 'g', 'sum' => ['code_price', 'rate']]]])->render();
        preg_match('/data-report-subtotal="A">(.*?)<\/tr>/s', $html, $m);
        $this->assertStringContainsString('12,50', $m[1]);
        $this->assertStringNotContainsString('0,00', $m[1]);
    }

    /** P4329 Rate Discrepancy Detailed: elle fiyatlı geceler rezervasyona göre gruplu; fiyat kodunun o gece fiyatı, yazılan fiyat, fark, ara toplam. */
    public function test_rate_discrepancy_detailed_compares_with_rate_code_price(): void
    {
        $property = Property::query()->findOrFail($this->property);
        $quote = fn ($n) => app(\App\Domain\Rates\Services\RateCalculator::class)->quote(\App\Domain\Rates\Models\RateCode::findOrFail($n->rate_code_id),
            (int) $n->charge_room_type_id, \Carbon\CarbonImmutable::parse($n->stay_date), (int) $n->adults, [1 => (int) $n->child_band_1, 2 => (int) $n->child_band_2, 3 => (int) $n->child_band_3, 4 => (int) $n->child_other])->amount;
        $res = Reservation::query()->where('property_id', $this->property)->where('status', 'in_house')->where('nights', '>=', 2)->orderBy('id')->firstOrFail();
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $res->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')->limit(2)->get();
        $this->assertCount(2, $nights);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $nights[0]->rate_code_id, 'room_type_id' => $nights[0]->charge_room_type_id, 'date_from' => '2026-01-01',
            'date_to' => '2027-12-31', 'price_1' => 5000, 'price_2' => 5000, 'price_3' => 5500, 'price_4' => 6000]);   // fiyat kodunun o geceki fiyatı
        $codePrices = $nights->map(fn ($n) => round((float) $quote($n), 2));
        $this->assertGreaterThan(0, $codePrices[0]);
        foreach ($nights as $i => $n) {
            DB::table('pms_reservation_nights')->where('id', $n->id)->update(['is_overridden' => true, 'override_source' => 'night', 'amount' => $codePrices[$i] - 10 * ($i + 1)]);
        }
        $from = substr((string) $nights[0]->stay_date, 0, 10);
        $to = substr((string) $nights[1]->stay_date, 0, 10);
        $result = app(ReportBuilder::class)->run('rate_discrepancy_detailed', $property, ['from' => \Carbon\CarbonImmutable::parse($from), 'to' => \Carbon\CarbonImmutable::parse($to)]);
        $mine = collect($result['rows'])->filter(fn ($r) => str_contains($r['reservation'], $res->confirmation_number))->values();
        $this->assertCount(2, $mine);
        $this->assertSame([$codePrices[0], $codePrices[1]], $mine->pluck('rate_code_amount')->all());
        $this->assertSame([-10.0, -20.0], $mine->pluck('difference')->all());
        $this->assertSame(__('pms.reports.override_sources.night'), $mine[0]['source']);
        // Genel toplam: tek para biriminde fiyat / fark toplanır; karışıkta boş, para birimi başına not
        $rows = collect($result['rows'])->filter(fn ($r) => $r['rate_code_amount'] !== null);   // toplamlar yalnız kod fiyatı olan gecelerden
        if ($rows->pluck('currency')->unique()->count() === 1) {
            $this->assertSame(round($rows->sum('rate'), 2), $result['totals']['rate']);
            $this->assertSame(round($rows->sum(fn ($r) => (float) $r['difference']), 2), $result['totals']['difference']);
            $this->assertSame($result['totals']['difference'], round($result['totals']['rate'] - $result['totals']['rate_code_amount'], 2), 'Fiyat − Kod fiyatı = Fark');
        } else {
            $this->assertArrayNotHasKey('rate', $result['totals']);
        }
        DB::table('pms_reservation_nights')->where('id', $nights[1]->id)->update(['currency_code' => 'EUR']);
        $mixed = app(ReportBuilder::class)->run('rate_discrepancy_detailed', $property, ['from' => \Carbon\CarbonImmutable::parse($from), 'to' => \Carbon\CarbonImmutable::parse($to)]);
        $this->assertArrayNotHasKey('rate', $mixed['totals'], 'karışık para biriminde toplam yok');
        $this->assertStringContainsString('EUR: ', $mixed['note']);
        $this->assertStringContainsString(__('pms.reports.col.difference').' -20,00', $mixed['note']);
        $html = view('reports._table', ['result' => $mixed])->render();
        preg_match('/data-report-subtotal="[^"]*'.preg_quote($res->confirmation_number, '/').'">(.*?)<\/tr>/s', $html, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString(',00', $m[1], 'iki para birimli rezervasyonun ara toplamı boş');
        DB::table('pms_reservation_nights')->where('id', $nights[1]->id)->update(['currency_code' => $nights[1]->currency_code]);

        // Kod fiyatı olmayan gece (fiyatsız kod) üç toplama da girmez; not sayısını verir; ara toplam da aynı gecelerden
        $priceless = DB::table('pms_rate_codes')->where('property_id', $this->property)->where('id', '<>', $nights[0]->rate_code_id)->value('id');
        DB::table('pms_reservation_nights')->where('id', $nights[1]->id)->update(['rate_code_id' => $priceless]);
        $part = app(ReportBuilder::class)->run('rate_discrepancy_detailed', $property, ['from' => \Carbon\CarbonImmutable::parse($from), 'to' => \Carbon\CarbonImmutable::parse($to)]);
        $uncoded = collect($part['rows'])->whereNull('rate_code_amount');
        $this->assertGreaterThanOrEqual(1, $uncoded->count());
        $coded = collect($part['rows'])->whereNotNull('rate_code_amount');
        $this->assertSame(round($coded->sum('rate'), 2), $part['totals']['rate']);
        $this->assertSame($part['totals']['difference'], round($part['totals']['rate'] - $part['totals']['rate_code_amount'], 2));
        $this->assertStringContainsString(__('pms.reports.uncoded_nights', ['n' => $uncoded->count()]), $part['note']);
        $html = view('reports._table', ['result' => $part])->render();
        preg_match('/data-report-subtotal="[^"]*'.preg_quote($res->confirmation_number, '/').'">(.*?)<\/tr>/s', $html, $m);
        $this->assertStringContainsString('-10,00', $m[1] ?? '', 'ara toplam yalnız kod fiyatlı gece');
        $this->assertStringContainsString(number_format($codePrices[0] - 10, 2, ',', '.'), $m[1] ?? '', 'ara toplam fiyatı da yalnız o gece');
        DB::table('pms_reservation_nights')->where('id', $nights[1]->id)->update(['rate_code_id' => $nights[1]->rate_code_id]);

        $html = $this->actingAs($this->user)->get('/reports?'.http_build_query(['r' => 'rate_discrepancy_detailed', 'show' => 1, 'from' => Carbon::parse($from)->format('d.m.Y'), 'to' => Carbon::parse($to)->format('d.m.Y')]))
            ->assertOk()->assertSee('P4329 '.__('pms.reports.r.rate_discrepancy_detailed'))->getContent();
        preg_match('/data-report-subtotal="'.preg_quote(e($mine[0]['reservation']), '/').'">(.*?)<\/tr>/s', $html, $m);
        $this->assertStringContainsString('-30,00', $m[1] ?? '', 'rezervasyon ara toplamı: fark −10 −20');
    }

    /**
     * HATA-156: gruplama ve toplama kaydın kimliğine göre — aynı adlı iki acenta 4589'da iki grup, P4333'te iki satır; başlıkta / adda profil no
     * ayırt eder. Gizli grup anahtarı CSV'ye girmez; anahtarsız eski arşiv paketi görünen ada göre gruplanır.
     */
    public function test_same_named_agents_stay_apart_in_grouped_and_summed_reports(): void
    {
        $code = DB::table('pms_commission_codes')->insertGetId(['property_id' => $this->property, 'code' => 'TA10', 'name' => 'Acenta %10', 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        $agent = fn () => DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'company_name' => 'Aynı Tur', 'display_name' => 'Aynı Tur',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        [$a1, $a2] = [$agent(), $agent()];
        $res = Reservation::query()->where('property_id', $this->property)->whereIn('status', ['confirmed', 'in_house', 'checked_out'])->orderBy('id')->limit(2)->get();
        foreach ([$a1, $a2] as $i => $id) {
            $res[$i]->forceFill(['agent_profile_id' => $id, 'departure_date' => '2026-12-1'.($i + 5)])->saveQuietly();
            DB::table('pms_commissions')->insert(['property_id' => $this->property, 'reservation_id' => $res[$i]->id, 'agent_profile_id' => $id, 'commission_code_id' => $code,
                'basis' => 'room_net', 'percent' => 10, 'nights' => 2, 'base_amount' => 1000 * ($i + 1), 'commission_amount' => 100 * ($i + 1), 'calculated_amount' => 100 * ($i + 1),
                'currency_code' => 'TRY', 'status' => 'calculated', 'created_at' => now(), 'updated_at' => now()]);
        }
        $q = ['r' => 'commission', 'show' => 1, 'from' => '01.12.2026', 'to' => '31.12.2026'];
        $html = $this->actingAs($this->user)->get('/reports?'.http_build_query($q))->assertOk()->getContent();
        foreach ([$a1, $a2] as $i => $id) {
            $label = 'Aynı Tur · '.__('pms.reports.profile_no', ['id' => $id]);
            $this->assertStringContainsString('data-report-group="'.e($label).'" data-report-group-key="'.$id.'"', $html);
            preg_match('/data-report-subtotal="'.preg_quote(e($label), '/').'">(.*?)<\/tr>/s', $html, $m);
            $this->assertStringContainsString(number_format(100 * ($i + 1), 2, ',', '.'), $m[1] ?? '', 'her acentanın kendi ara toplamı');
        }
        $csv = $this->actingAs($this->user)->get('/reports?'.http_build_query(['format' => 'csv'] + $q))->streamedContent();
        $this->assertStringNotContainsString('_group', $csv);
        $this->assertStringNotContainsString(__('pms.reports.profile_no', ['id' => $a1]), $csv, 'CSV düz: ad olduğu gibi');

        // P4333 acenta / şirket özeti: profil başına satır
        $acg = collect(app(ReportBuilder::class)->run('acg_summary', Property::query()->findOrFail($this->property),
            ['from' => \Carbon\CarbonImmutable::parse('2026-01-01'), 'to' => \Carbon\CarbonImmutable::parse('2027-12-31')])['rows'])->pluck('agent_company');
        $this->assertContains('Aynı Tur · '.__('pms.reports.profile_no', ['id' => $a1]), $acg);
        $this->assertContains('Aynı Tur · '.__('pms.reports.profile_no', ['id' => $a2]), $acg);

        // Anahtarsız eski paket (HATA-156 öncesi arşiv): görünen ada göre, bozulmadan
        $old = ['columns' => [['agent', 'text'], ['commission', 'money']], 'rows' => [['agent' => 'X', 'commission' => 1.0], ['agent' => 'X', 'commission' => 2.0], ['agent' => 'Y', 'commission' => 4.0]],
            'totals' => null, 'group' => ['by' => 'agent', 'sum' => ['commission']]];
        $old = view('reports._table', ['result' => $old])->render();
        $this->assertSame(2, substr_count($old, 'data-report-subtotal='));
        $this->assertMatchesRegularExpression('/data-report-subtotal="X">.*?3,00/s', $old);
    }

    /** Suite8 4589 Simple Commission: acentaya göre gruplu; rezervasyon satırı, acenta başına esas, komisyon ve gece toplamı; iptal edilen satır yok. */
    public function test_simple_commission_report_groups_by_agent(): void
    {
        $code = DB::table('pms_commission_codes')->insertGetId(['property_id' => $this->property, 'code' => 'TA10', 'name' => 'Acenta %10', 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        $agent = fn (string $name) => DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'company_name' => $name, 'display_name' => $name,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        [$alfa, $zeta] = [$agent('Alfa Travel'), $agent('Zeta Tours')];
        $res = Reservation::query()->where('property_id', $this->property)->orderBy('id')->limit(4)->get();
        $this->assertCount(4, $res);
        $add = function (Reservation $r, int $agentId, string $departure, float $base, float $amount, string $status = 'calculated') use ($code) {
            $r->forceFill(['agent_profile_id' => $agentId, 'departure_date' => $departure])->saveQuietly();
            DB::table('pms_commissions')->insert(['property_id' => $this->property, 'reservation_id' => $r->id, 'agent_profile_id' => $agentId, 'commission_code_id' => $code,
                'basis' => 'room_net', 'percent' => 10, 'nights' => 2, 'base_amount' => $base, 'commission_amount' => $amount, 'calculated_amount' => $amount,
                'currency_code' => 'TRY', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        };
        $add($res[0], $zeta, '2026-12-05', 1000, 100);
        $add($res[1], $alfa, '2026-12-06', 2000, 200, 'paid');
        $add($res[2], $alfa, '2026-12-07', 3000, 300);
        $add($res[3], $alfa, '2026-12-08', 9000, 900, 'cancelled');   // iptal: rapora girmez

        $property = Property::query()->findOrFail($this->property);
        $result = app(ReportBuilder::class)->run('commission', $property, ['from' => \Carbon\CarbonImmutable::parse('2026-12-01'), 'to' => \Carbon\CarbonImmutable::parse('2026-12-31')]);
        $this->assertSame(['Alfa Travel', 'Alfa Travel', 'Zeta Tours'], collect($result['rows'])->pluck('agent')->all());
        $this->assertSame([10.0, 2, 6000.0, 600.0], [$result['rows'][0]['commission_pct'], $result['rows'][0]['nights'], $result['totals']['commission_base'], $result['totals']['commission']]);
        $this->assertSame(6, $result['totals']['nights']);

        $html = $this->actingAs($this->user)->get('/reports?r=commission&show=1&from=01.12.2026&to=31.12.2026')->assertOk()
            ->assertSee('4589 '.__('pms.reports.r.commission'))->assertSee('data-report-group="Alfa Travel"', false)->getContent();
        preg_match('/data-report-subtotal="Alfa Travel">(.*?)<\/tr>/s', $html, $m);
        $this->assertStringContainsString('5.000,00', $m[1] ?? '', 'Alfa esas toplamı');
        $this->assertStringContainsString('500,00', $m[1] ?? '', 'Alfa komisyon toplamı');
        $this->assertStringNotContainsString('9.000,00', $html);
        $this->actingAs($this->user)->get('/reports?r=commission&format=print&from=01.12.2026&to=31.12.2026')->assertOk()->assertSee('<span data-report-number>4589</span>', false);
    }

    /**
     * HATA-157: iş gününden sonraki tarih "beklenen": içeridekiler o gece konaklaması beklenenler (gece satırları, doluluk tahmini kuralı),
     * kalan geliş / çıkış yalnız o günün; başlık ve parametre satırı "beklenen" der. İş günü davranışı değişmez.
     */
    public function test_future_in_house_and_pending_movements_are_expected_for_that_day(): void
    {
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $day = Carbon::parse($bd)->addDays(2)->toDateString();
        $expected = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property)
            ->where('n.stay_date', $day)->where('n.status', '<>', 'cancelled')->where('r.is_day_use', false)
            ->whereIn('r.status', ['confirmed', 'in_house', 'checked_out', 'tentative'])->pluck('r.confirmation_number')->sort()->values();
        $this->assertNotEmpty($expected);
        $property = Property::query()->findOrFail($this->property);
        $f = ['from' => \Carbon\CarbonImmutable::parse($day), 'to' => \Carbon\CarbonImmutable::parse($day)];
        $res = app(ReportBuilder::class)->run('in_house', $property, $f);
        $this->assertSame(__('pms.reports.expected_subtitle'), $res['subtitle']);
        $names = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->whereIn('r.confirmation_number', $expected)->pluck('p.display_name');
        $this->assertCount($expected->count(), $res['rows']);
        foreach ($names as $name) {
            $this->assertTrue(collect($res['rows'])->contains(fn ($r) => str_starts_with($r['guest'], $name)), $name);
        }
        $html = $this->actingAs($this->user)->get('/reports?r=in_house&show=1&from='.Carbon::parse($day)->format('d.m.Y'))->assertOk()->assertSee('data-report-subtitle', false)->getContent();
        $this->assertStringContainsString(e(__('pms.reports.expected_subtitle')), $html);
        $this->actingAs($this->user)->get('/reports?r=in_house&format=print&from='.Carbon::parse($day)->format('d.m.Y'))->assertOk()
            ->assertSee('data-report-subtitle', false)->assertSee(__('pms.reports.params').':');
        // Bugün: eskisi gibi şu an içeridekiler, "beklenen" yok
        $today = app(ReportBuilder::class)->run('in_house', $property, ['from' => \Carbon\CarbonImmutable::parse($bd), 'to' => \Carbon\CarbonImmutable::parse($bd)]);
        $this->assertArrayNotHasKey('subtitle', $today);
        $this->assertCount(DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->count(), $today['rows']);

        // Kalan geliş / çıkış: gelecek tarihte yalnız o günün; bugün çıkması gereken içerideki misafir oraya yazılmaz
        $dueToday = Reservation::query()->where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->firstOrFail();
        $dueToday->forceFill(['departure_date' => $bd])->saveQuietly();
        $pending = app(ReportBuilder::class)->run('pending_movements', $property, $f);
        $this->assertSame(__('pms.reports.expected_subtitle'), $pending['subtitle']);
        foreach ($pending['rows'] as $r) {
            $this->assertSame($day, substr((string) ($r['kind'] === __('pms.reports.pending_kind.arrival') ? $r['arrival'] : $r['departure']), 0, 10), $r['guest']);
        }
        $expDep = DB::table('pms_reservations')->where('property_id', $this->property)->whereIn('status', ['in_house', 'confirmed', 'tentative'])->where('departure_date', $day)->count();
        $this->assertSame($expDep, collect($pending['rows'])->where('kind', __('pms.reports.pending_kind.departure'))->count());
        $now = app(ReportBuilder::class)->run('pending_movements', $property, ['from' => \Carbon\CarbonImmutable::parse($bd), 'to' => \Carbon\CarbonImmutable::parse($bd)]);
        $this->assertArrayNotHasKey('subtitle', $now);
        $this->assertTrue(collect($now['rows'])->contains(fn ($r) => $r['room'] === $dueToday->room?->number && $r['kind'] === __('pms.reports.pending_kind.departure')));
    }

    /** Ayarlar ve rapor ağacı araması iki dilde: ekran başına eş sözcükler; rapor adı her iki dilde ve numarayla; 4415 ağaçta ekrana götürür. */
    public function test_setup_and_report_tree_search_text_in_both_languages(): void
    {
        $rates = \App\Support\SetupMenu::searchText('pms.setup.rate_management', 'pms.rates.title');
        foreach (['Fiyat kodları', 'Rates', 'rate code', 'fiyat kodu'] as $w) {
            $this->assertStringContainsString($w, $rates);
        }
        $this->assertStringContainsString('permission', \App\Support\SetupMenu::searchText('pms.setup.system', 'pms.roles.title'));
        $this->assertStringContainsString('night audit', \App\Support\SetupMenu::searchText('pms.setup.system', 'pms.global.title'));
        $this->assertStringContainsString('parola', \App\Support\SetupMenu::searchText('pms.setup.system', 'pms.users.title'));
        $this->assertStringContainsString('source', \App\Support\SetupMenu::searchText('pms.setup.reservation', 'pms.codes.title'));
        $this->assertStringContainsString('user rights', \App\Support\SetupMenu::searchText('pms.setup.system', 'pms.roles.title'));
        $this->assertStringContainsString('neden kodu', \App\Support\SetupMenu::searchText('pms.setup.reservation', 'pms.codes.title'));
        foreach (['bekleme', 'waitlist'] as $w) {
            $this->assertStringContainsString($w, \App\Support\SetupMenu::searchText('pms.setup.system', 'pms.global.title'));
        }
        $tree = $this->actingAs($this->user)->get('/reports')->assertOk();
        preg_match('/data-search="(P4001 [^"]*)"/', $tree->getContent(), $m);
        $this->assertStringContainsString(e(__('pms.reports.r.in_house', [], 'tr')), $m[1] ?? '');
        $this->assertStringContainsString(e(__('pms.reports.r.in_house', [], 'en')), $m[1] ?? '');
        $tree->assertSee('<a href="'.route('housekeeping.index').'" data-report-item data-screen-print="housekeeping_search" data-search="4415', false);
        // Yazdırma yetkisi olmayan rol satırı görmez
        $role = DB::table('pms_roles')->insertGetId(['code' => 'RPTX', 'name' => 'Rapor X', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['reports.housekeeping'] as $perm) {
            DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', $perm)->value('id')]);
        }
        $u = \App\Models\User::create(['username' => 'RPT', 'name' => 'Rapor', 'email' => 'rpt@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->actingAs($u)->get('/reports')->assertOk()->assertDontSee('data-screen-print', false);
    }

    public function test_in_house_and_forecast_match_reservations(): void
    {
        $inHouse = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->count();
        $this->assertGreaterThan(0, $inHouse);
        $html = $this->actingAs($this->user)->get('/reports?r=in_house&show=1')->assertOk()->getContent();
        $this->assertSame($inHouse, substr_count(explode('<tbody>', $html)[1] ?? '', '<tr>'));

        $date = '2026-12-01';
        $sold = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('n.stay_date', $date)
            ->where('n.status', '<>', 'cancelled')->where('r.is_day_use', false)->whereIn('r.status', ['confirmed', 'in_house', 'checked_out'])->count();
        $csv = $this->actingAs($this->user)->get('/reports?r=forecast&format=csv&from=01.12.2026&to=01.12.2026')->streamedContent();
        $line = explode("\n", trim($csv))[1];
        $this->assertSame((string) $sold, explode(';', $line)[3]);
    }

    /** HATA-71: geçmiş tarihte içeridekiler o gecenin kaydından (çıkmış misafir dahil, bugün gelen hariç) */
    public function test_in_house_for_a_past_date_uses_that_night(): void
    {
        $bd = Carbon::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $past = $bd->copy()->subDay()->toDateString();
        $expected = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property)
            ->where('n.stay_date', $past)->where('n.status', '<>', 'cancelled')->whereIn('r.status', ['in_house', 'checked_out'])->get(['r.id', 'n.amount']);
        $this->assertGreaterThan(0, $expected->count());
        // Dün gecesi olan bir misafir bugün çıkmış olsun: geçmiş raporda yine görünür
        DB::table('pms_reservations')->where('id', $expected->first()->id)->update(['status' => 'checked_out']);
        $csv = $this->actingAs($this->user)->get('/reports?r=in_house&format=csv&from='.Carbon::parse($past)->format('d.m.Y'))->streamedContent();
        $lines = array_slice(explode("\n", trim($csv)), 1, -1);   // başlık ve toplam satırı hariç
        $this->assertCount($expected->count(), $lines);
        // Bugün: yalnız şu an içeridekiler
        $now = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->count();
        $html = $this->actingAs($this->user)->get('/reports?r=in_house&show=1&from='.$bd->format('d.m.Y'))->assertOk()->getContent();
        $this->assertSame($now, substr_count(explode('<tbody>', $html)[1] ?? '', '<tr>'));
    }

    /** SORU-5: ADR ücretli odalardan; "ücretsiz / HU dahil" ayrı satır; doluluk comp / HU odaları sayar */
    public function test_manager_adr_excludes_comp_and_house_use(): void
    {
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $answers = NightAuditAnswers::class;
        $answers::save($this->property, array_fill_keys(array_keys($answers::get($this->property)), 'continue'), null);
        app(NightAuditService::class)->run($this->property, $this->user->id, array_fill_keys(array_keys($answers::get($this->property)), 'test'));
        $property = \App\Domain\Core\Models\Property::findOrFail($this->property);
        $day = \Carbon\CarbonImmutable::parse($bd);
        $metric = function (string $m) use ($property, $day) {
            $rows = app(\App\Domain\Reports\ReportBuilder::class)->run('manager', $property, ['from' => $day, 'to' => $day])['rows'];

            return collect($rows)->firstWhere('metric', __('pms.reports.metric.'.$m))['day'];
        };
        $sold = (int) $metric('rooms_sold');
        $room = (float) $metric('room_revenue');
        $this->assertGreaterThan(1, $sold);
        $this->assertGreaterThan(0, $room);
        $occupancy = $metric('occupancy');

        // Bir gece ücretsiz, bir gece fiyat kodu "house use" olan
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('n.stay_date', $bd)
            ->whereNull('r.share_group_id')->where('n.status', '<>', 'cancelled')->whereIn('r.status', ['confirmed', 'in_house', 'checked_out'])->where('r.is_day_use', false)
            ->orderBy('n.id')->limit(2)->get(['n.id', 'n.rate_code_id']);
        DB::table('pms_reservation_nights')->where('id', $nights[0]->id)->update(['is_complimentary' => true]);
        $hu = DB::table('pms_rate_codes')->insertGetId(['property_id' => $this->property, 'code' => 'HU5', 'name' => 'House use'] + collect((array) DB::table('pms_rate_codes')
            ->where('id', $nights[1]->rate_code_id)->first())->except(['id', 'code', 'name', 'property_id', 'legacy_id', 'created_at', 'updated_at', 'complimentary_type'])->all()
            + ['complimentary_type' => 'house_use']);
        DB::table('pms_reservation_nights')->where('id', $nights[1]->id)->update(['rate_code_id' => $hu]);

        $this->assertSame(2, (int) $metric('comp_rooms'));
        $this->assertSame($sold, (int) $metric('rooms_sold'));
        $this->assertSame($occupancy, $metric('occupancy'));
        $this->assertEqualsWithDelta(round($room / ($sold - 2), 2), (float) $metric('adr'), 0.001);
        $this->assertEqualsWithDelta(round($room / $sold, 2), (float) $metric('adr_incl_comp'), 0.001);
    }

    /** Low f: yevmiye "Kaynak" sütunu dil dosyasından (ham anahtar değil). */
    public function test_journal_source_is_translated(): void
    {
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        app(NightAuditService::class)->run($this->property, $this->user->id, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        app()->setLocale('tr');
        $rows = app(\App\Domain\Reports\ReportBuilder::class)->run('journal', \App\Domain\Core\Models\Property::findOrFail($this->property),
            ['from' => \Carbon\CarbonImmutable::parse($bd), 'to' => \Carbon\CarbonImmutable::parse($bd)])['rows'];
        $sources = collect($rows)->pluck('source')->unique()->values()->all();
        $this->assertContains('Gece kapanışı', $sources);
        $this->assertNotContains('night_audit', $sources);
        $this->assertSame('İptal cezası', \App\Domain\Reports\ReportBuilder::postingSource('cancellation_penalty'));
        $this->assertSame('bilinmeyen', \App\Domain\Reports\ReportBuilder::postingSource('bilinmeyen'));
        // Düşük b: çıkışta yazılan ve paket harcama hakkı kayıtları
        $this->assertSame(['Çıkış', 'Paket harcama hakkı'], [\App\Domain\Reports\ReportBuilder::postingSource('check_out'), \App\Domain\Reports\ReportBuilder::postingSource('allowance')]);
    }

    /** Low e: günübirlik oda ayrı satır; geliri oda gelirinde kalır ama ADR'ye girmez (Suite8). */
    public function test_manager_day_use_line_and_adr_without_day_use(): void
    {
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $answers = NightAuditAnswers::class;
        app(NightAuditService::class)->run($this->property, $this->user->id, array_fill_keys(array_keys($answers::get($this->property)), 'test'));
        $property = \App\Domain\Core\Models\Property::findOrFail($this->property);
        $day = \Carbon\CarbonImmutable::parse($bd);
        $metric = fn (string $m) => collect(app(\App\Domain\Reports\ReportBuilder::class)->run('manager', $property, ['from' => $day, 'to' => $day])['rows'])
            ->firstWhere('metric', __('pms.reports.metric.'.$m))['day'];
        [$sold, $room, $adr] = [(int) $metric('rooms_sold'), (float) $metric('room_revenue'), (float) $metric('adr')];
        $this->assertSame(0, (int) $metric('day_use_rooms'));

        // Bir rezervasyon günübirlik olur ve o gün oda gelirine 2.500 yazılır (res 1622 gibi)
        $r = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'checked_out')->where('is_day_use', false)->orderBy('id')->first()
            ?? DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'confirmed')->orderBy('id')->first();
        DB::table('pms_reservations')->where('id', $r->id)->update(['is_day_use' => true, 'arrival_date' => $bd, 'departure_date' => $bd, 'status' => 'checked_out']);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['status' => 'cancelled']);
        $folio = DB::table('pms_folios')->where('reservation_id', $r->id)->first() ?? (object) ['id' => DB::table('pms_folios')->insertGetId(['property_id' => $this->property,
            'reservation_id' => $r->id, 'folio_number' => 'DU'.$r->id, 'window' => 1, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()])];
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->where('revenue_bucket', 'room')->value('id');
        DB::table('pms_postings')->insert(['property_id' => $this->property, 'folio_id' => $folio->id, 'reservation_id' => $r->id, 'transaction_code_id' => $code,
            'business_date' => $bd, 'kind' => 'charge', 'description' => 'Day use', 'amount' => 2500, 'net_amount' => 2500, 'tax_amount' => 0, 'quantity' => 1, 'created_at' => now()]);

        $this->assertSame(1, (int) $metric('day_use_rooms'));
        $this->assertSame($sold, (int) $metric('rooms_sold'));
        $this->assertEqualsWithDelta($room + 2500, (float) $metric('room_revenue'), 0.001);
        $this->assertEqualsWithDelta(2500.0, (float) $metric('day_use_revenue'), 0.001);
        $this->assertEqualsWithDelta($adr, (float) $metric('adr'), 0.001);   // ADR değişmez
    }

    /** SORU-34, Varsayılan (Suite8): oda görevlisi (HKA) ve kat amiri (HKT) yalnız kat hizmetleri rapor grubunu görür; finans raporu 403. */
    public function test_housekeeping_attendant_sees_only_housekeeping_reports(): void
    {
        foreach (['HKA', 'HKT'] as $role) {
            $user = User::create(['username' => $role.'1', 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);
            $html = $this->actingAs($user)->get('/reports')->assertOk()->getContent();
            preg_match_all('/<a href="[^"]*[?&]amp;?r=([a-z_]+)[^"]*"[^>]*data-report-item/', $html, $m);
            preg_match_all('/\?r=([a-z_]+)"[^>]*data-report-item/', $html, $m2);
            $listed = array_values(array_unique(array_merge($m[1], $m2[1])));
            $hk = array_keys(array_filter(ReportCatalog::REPORTS, fn ($r) => $r['group'] === 'housekeeping'));
            sort($listed);
            sort($hk);
            $this->assertSame($hk, $listed, $role.': yalnız kat hizmetleri raporları');
            $this->actingAs($user)->get('/reports?r=room_status&show=1')->assertOk()->assertSee('data-report-table', false);
            $this->actingAs($user)->get('/reports?r=discrepant_rooms&show=1')->assertOk();
            foreach (['journal', 'daily_revenue', 'manager', 'arrivals'] as $closed) {
                $this->actingAs($user)->get('/reports?r='.$closed.'&show=1')->assertForbidden();
            }
        }
    }

    public function test_reports_need_group_permission(): void
    {
        $agent = User::create(['username' => 'HK1', 'name' => 'HK', 'email' => 'hk@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $agent->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKS')->value('id')]);
        $page = $this->actingAs($agent)->get('/reports')->assertOk();
        $page->assertSee('Free Rooms')->assertDontSee('Department Code Totals');
        $this->actingAs($agent)->get('/reports?r=tax&show=1')->assertForbidden();   // yetkisiz rapor açılmaz (SORU-34: 403)

        $none = User::create(['username' => 'IFC', 'name' => 'IFC', 'email' => 'ifc@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $none->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'IFC')->value('id')]);
        $this->actingAs($none)->get('/reports')->assertForbidden();
    }

    public function test_night_audit_saves_reports_that_reopen_unchanged(): void
    {
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $answers = NightAuditAnswers::class;
        $answers::save($this->property, array_fill_keys(array_keys($answers::get($this->property)), 'continue'), null);
        app(NightAuditService::class)->run($this->property, $this->user->id, array_fill_keys(array_keys($answers::get($this->property)), 'test'));
        $pack = json_decode(DB::table('pms_night_audit_runs')->where('business_date', $bd)->value('report_pack'), true);
        $this->assertSame(ReportCatalog::NIGHT_AUDIT_PACK, array_keys($pack['reports']));
        $roomNet = collect($pack['reports']['department_totals']['rows'])->firstWhere('code', '100')['net'] ?? 0;
        $this->assertGreaterThan(0, $roomNet);   // gece kapanışında oda ücretleri yazıldı

        $date = Carbon::parse($bd)->format('d.m.Y');
        $page = $this->actingAs($this->user)->get('/reports?r=department_totals&archive='.$date)->assertOk();
        $page->assertSee('data-archive-banner', false)->assertSee('data-report-table', false)->assertDontSee('In House by Nationality');   // ağaçta yalnız saklananlar

        // Sonradan yapılan düzeltme arşivi değiştirmez
        $any = DB::table('pms_postings')->where('business_date', $bd)->where('transaction_code_id', $this->code('100'))->first();
        DB::table('pms_postings')->insert(['property_id' => $this->property, 'business_date' => $bd, 'folio_id' => $any->folio_id, 'transaction_code_id' => $any->transaction_code_id,
            'ledger' => 'guest', 'kind' => 'adjustment', 'description' => 'Düzeltme', 'quantity' => 1, 'unit_price' => -1000, 'amount' => -1000, 'net_amount' => -1000, 'tax_amount' => 0,
            'source' => 'manual', 'created_at' => now()]);
        $this->assertStringNotContainsString(number_format($roomNet, 2, ',', ''), $this->actingAs($this->user)->get('/reports?r=department_totals&format=csv&from='.Carbon::parse($bd)->format('d.m.Y').'&to='.Carbon::parse($bd)->format('d.m.Y'))->streamedContent());
        $csv = $this->actingAs($this->user)->get('/reports?r=department_totals&format=csv&archive='.$date)->streamedContent();
        $this->assertStringContainsString(number_format($roomNet, 2, ',', ''), $csv);
        $this->actingAs($this->user)->get('/reports?r=department_totals&archive=01.01.2020')->assertSee('No completed night audit');
    }

    public function test_rate_change_report_lists_rate_code_changes_with_user(): void
    {
        $r = Reservation::where('status', 'confirmed')->firstOrFail();
        $other = DB::table('pms_rate_codes')->where('property_id', $this->property)->where('id', '<>', $r->rate_code_id)->value('id');
        Audit::record('reservation', $r->id, 'updated', ['rate_code_id' => $r->rate_code_id], ['rate_code_id' => $other], null, $this->property);
        $csv = $this->actingAs($this->user)->get('/reports?r=rate_changes&format=csv&from='.now()->format('d.m.Y').'&to='.now()->format('d.m.Y'))->streamedContent();
        $this->assertStringContainsString($r->confirmation_number, $csv);
        $this->assertStringContainsString((string) DB::table('pms_rate_codes')->where('id', $other)->value('code'), $csv);
    }

    /** Suite8 Trial Balance: misafir / depozito / cari defterinde açılış + günün hareketleri = kapanış; folyo bakiyeleriyle fark yok. */
    public function test_trial_balance_rolls_ledgers_and_matches_folios(): void
    {
        $property = Property::findOrFail($this->property);
        $day = $property->current_business_date->toImmutable();
        $run = fn () => collect(app(ReportBuilder::class)->run('trial_balance', $property, ['from' => $day, 'to' => $day])['rows']);
        $value = fn ($rows, string $ledger, string $line) => $rows->first(fn ($r) => $r['ledger'] === __('pms.reports.tb.ledgers.'.$ledger)
            && trim($r['line']) === __('pms.reports.tb.lines.'.$line))['amount'] ?? null;

        $before = $run();
        $res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $res->id, 'window' => 1, 'code' => '510', 'amount' => '50'])->assertSessionHas('status');
        $cash = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $res->id, 'window' => 1, 'payment_code_id' => $cash, 'amount' => '30'])->assertSessionHas('status');
        $after = $run();

        $opening = $value($after, 'guest', 'opening');
        $this->assertEqualsWithDelta($opening + ($value($after, 'guest', 'revenue') ?? 0) + ($value($after, 'guest', 'other') ?? 0) + ($value($after, 'guest', 'payments') ?? 0)
            + ($value($after, 'guest', 'paid_out') ?? 0) + ($value($after, 'guest', 'city_ledger') ?? 0) + ($value($after, 'guest', 'deposit_transfer') ?? 0)
            + ($value($after, 'guest', 'deposits') ?? 0), $value($after, 'guest', 'closing'), 0.001);
        $this->assertEqualsWithDelta(($value($before, 'guest', 'closing') ?? 0) + 20, $value($after, 'guest', 'closing'), 0.001);
        $this->assertEqualsWithDelta(-30.0 + ($value($before, 'guest', 'payments') ?? 0), $value($after, 'guest', 'payments'), 0.001);
        $this->assertEqualsWithDelta(0.0, $value($after, 'control', 'difference'), 0.001);
        $this->assertNotNull($value($after, 'ar', 'closing'));
    }

    /** Suite8 Statistics by Market / Source: segment ve kaynak bölümlerinin oda gecesi toplamı fiyat koduna göre raporla aynı. */
    public function test_segment_statistics_match_rate_code_totals(): void
    {
        $property = Property::findOrFail($this->property);
        $filters = ['from' => Carbon::parse('2026-11-01'), 'to' => Carbon::parse('2026-12-15')];
        $rows = collect(app(ReportBuilder::class)->run('segment_statistics', $property, $filters)['rows']);
        $nights = (int) collect(app(ReportBuilder::class)->run('by_rate_code', $property, $filters)['rows'])->sum('room_nights');
        $this->assertGreaterThan(0, $nights);
        $this->assertSame($nights, (int) $rows->where('kind', __('pms.reports.seg.segment'))->sum('room_nights'));
        $this->assertSame($nights, (int) $rows->where('kind', __('pms.reports.seg.source'))->sum('room_nights'));
    }
}
