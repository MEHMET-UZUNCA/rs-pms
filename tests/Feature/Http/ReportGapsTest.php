<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Core\Models\Property;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Rapor eksikleri: P4556 (faturası basılmamış, vergi grubuyla) ve süzgeç kipleri (P4039 tarih aralığı, P4333 geliş / çıkış, P4324 / P4329 kipleri). Toplamlar bağımsız SQL ile karşılaştırılır;
 * varsayılan kip eski davranışla aynı.
 */
class ReportGapsTest extends DomainTestCase
{
    private User $user;

    private Property $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->p = Property::query()->findOrFail($this->property);
    }

    private function report(string $key, string $from, ?string $to = null, ?string $mode = null, array $more = []): array
    {
        return app(ReportBuilder::class)->run($key, $this->p, ['from' => CarbonImmutable::parse($from), 'to' => CarbonImmutable::parse($to ?? $from), 'mode' => $mode] + $more);
    }

    public function test_p4556_unbilled_department_totals_by_tax_group(): void
    {
        $day = '2026-12-01';
        $result = $this->report('department_totals_tax', $day);
        $this->assertSame('unbilled', ReportCatalog::mode(ReportCatalog::REPORTS['department_totals_tax'], null));
        $sql = fn (bool $unbilled) => DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.property_id', $this->property)
            ->where('p.business_date', $day)->where('t.type', 'revenue')->when($unbilled, fn ($q) => $q->whereNull('p.invoice_id'));
        $this->assertGreaterThan(0, $sql(true)->count(), 'demo verisinde günün gelir kaydı var');
        $this->assertSame(round((float) $sql(true)->sum('p.net_amount'), 2), $result['totals']['net']);
        $this->assertSame(round((float) $sql(true)->sum('p.amount'), 2), $result['totals']['gross']);
        $this->assertSame($sql(true)->count(), $result['totals']['count']);
        // Vergi grubu ara toplamı = o gruptaki kodların kayıtları (bağımsız)
        foreach (collect($result['rows'])->groupBy('tax_group') as $group => $rows) {
            $codes = $rows->pluck('code')->all();
            $this->assertSame(round((float) $sql(true)->whereIn('t.code', $codes)->sum('p.net_amount'), 2), round($rows->sum('net'), 2), $group);
        }
        // Fatura kesilince kayıtları "basılmamış"tan çıkar; "tümü" kipinde kalır
        $folio = Folio::query()->whereIn('id', DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.business_date', $day)->where('t.type', 'revenue')->whereNull('p.invoice_id')->select('p.folio_id'))->orderBy('id')->firstOrFail();
        app(InvoiceService::class)->issue($folio, ['name' => 'Fatura'], null, true);
        $this->assertTrue(DB::table('pms_postings')->where('folio_id', $folio->id)->whereNotNull('invoice_id')->exists());
        $after = $this->report('department_totals_tax', $day);
        $this->assertSame(round((float) $sql(true)->sum('p.net_amount'), 2), $after['totals']['net']);
        $this->assertLessThan($result['totals']['net'], $after['totals']['net']);
        $all = $this->report('department_totals_tax', $day, null, 'all');
        $this->assertSame(round((float) $sql(false)->sum('p.net_amount'), 2), $all['totals']['net']);
        // Ekran, yazdır (kip parametre satırında), CSV; P4556 numarası
        $this->actingAs($this->user)->get('/reports?r=department_totals_tax&show=1&from=01.12.2026')->assertOk()->assertSee('data-report-mode', false)
            ->assertSee('P4556 '.__('pms.reports.r.department_totals_tax'));
        $this->actingAs($this->user)->get('/reports?r=department_totals_tax&format=print&from=01.12.2026&mode=all')->assertOk()
            ->assertSee(__('pms.reports.mode').' '.__('pms.reports.modes.all'));
        $csv = $this->actingAs($this->user)->get('/reports?r=department_totals_tax&format=csv&from=01.12.2026');
        $this->assertStringStartsWith('attachment; filename=rapor-P4556-department_totals_tax-', (string) $csv->headers->get('content-disposition'));
        $this->assertStringContainsString(__('pms.reports.col.tax_group'), $csv->streamedContent());
    }

    public function test_filter_modes_keep_the_default_and_match_sql(): void
    {
        // P4039: varsayılan iş günü içeridekiler (eski davranış); aralıkta her gecenin kuralı
        $old = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property)
            ->where('r.status', 'in_house')->where('n.stay_date', '2026-12-01')->where('n.status', '<>', 'cancelled');
        $default = $this->report('rate_distribution', '2026-12-01');
        $this->assertSame((clone $old)->count(), $default['totals']['rooms']);
        $range = $this->report('rate_distribution', '2026-11-28', '2026-12-04');
        $expected = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property)
            ->whereBetween('n.stay_date', ['2026-11-28', '2026-12-04'])->where('n.status', '<>', 'cancelled')
            ->whereRaw("((n.stay_date < '2026-12-01' AND r.status IN ('in_house','checked_out')) OR (n.stay_date = '2026-12-01' AND r.status = 'in_house')
                OR (n.stay_date > '2026-12-01' AND r.status IN ('confirmed','in_house','tentative') AND r.is_day_use = 0))")->count();
        $this->assertSame($expected, $range['totals']['room_nights']);
        $this->assertSame(__('pms.reports.expected_part'), $range['subtitle']);

        // P4333: geliş (varsayılan) / çıkış tarihi
        foreach (['arrival' => 'arrival_date', 'departure' => 'departure_date'] as $mode => $col) {
            $r = $this->report('acg_summary', '2026-11-25', '2026-12-10', $mode === 'arrival' ? null : $mode);
            $this->assertSame(DB::table('pms_reservations')->where('property_id', $this->property)->whereBetween($col, ['2026-11-25', '2026-12-10'])
                ->whereIn('status', ['confirmed', 'in_house', 'checked_out', 'tentative'])->count(), $r['totals']['reservations'], $mode);
        }

        // P4324 / P4329: elle fiyatlı geceler; kipler
        $inHouse = Reservation::query()->where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->firstOrFail();
        $future = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-03')->orderBy('id')->firstOrFail();
        DB::table('pms_reservation_nights')->whereIn('reservation_id', [$inHouse->id, $future->id])->update(['is_overridden' => true, 'override_source' => 'night']);
        DB::table('pms_reservations')->where('id', $future->id)->update(['created_at' => '2026-11-15 09:00:00']);
        $overridden = fn () => DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property)
            ->where('n.is_overridden', true)->where('n.status', '<>', 'cancelled')->whereIn('r.status', ['confirmed', 'in_house', 'checked_out', 'tentative']);
        $this->assertSame((clone $overridden())->whereBetween('n.stay_date', ['2026-12-01', '2026-12-01'])->count(), $this->report('rate_discrepancy', '2026-12-01')['totals']['guest'], 'varsayılan: gece aralığı');
        $this->assertSame((clone $overridden())->where('r.status', 'in_house')->where('n.stay_date', '2026-12-01')->count(),
            $this->report('rate_discrepancy', '2026-11-01', '2026-11-02', 'in_house')['totals']['guest'], 'In House today');
        $this->assertSame((clone $overridden())->whereBetween('r.created_at', ['2026-11-15 00:00:00', '2026-11-15 23:59:59'])->count(),
            $this->report('rate_discrepancy', '2026-11-15', null, 'created')['totals']['guest'], 'oluşturma tarihi');
        $this->assertGreaterThan(0, $this->report('rate_discrepancy', '2026-11-15', null, 'created')['totals']['guest']);
        $arrival = $future->arrival_date->toDateString();
        $detail = $this->report('rate_discrepancy_detailed', $arrival, null, 'arrival');
        $this->assertSame((clone $overridden())->where('r.arrival_date', $arrival)->count(), $detail['totals']['rate_code']);
        $this->assertSame((clone $overridden())->where('r.status', 'in_house')->count(), $this->report('rate_discrepancy_detailed', '2026-01-01', null, 'in_house')['totals']['rate_code']);
        $dep = $inHouse->departure_date->toDateString();
        $this->assertSame((clone $overridden())->where('r.departure_date', $dep)->count(), $this->report('rate_discrepancy_detailed', $dep, null, 'departure')['totals']['rate_code']);
        // Bilinmeyen kip varsayılana düşer; ekranda seçim, favoride saklanır
        $this->assertSame($this->report('rate_discrepancy_detailed', '2026-12-01')['totals'], $this->report('rate_discrepancy_detailed', '2026-12-01', null, 'xx')['totals']);
        $this->actingAs($this->user)->get('/reports?r=rate_discrepancy_detailed&show=1&mode=arrival&from='.CarbonImmutable::parse($arrival)->format('d.m.Y'))->assertOk()
            ->assertSee('<option value="arrival" selected>', false)->assertSee('name="mode" value="arrival"', false);
        $this->actingAs($this->user)->post(route('reports.saved.store'), ['r' => 'acg_summary', 'title' => 'Çıkışa göre', 'from' => '01.12.2026', 'to' => '05.12.2026', 'mode' => 'departure'])
            ->assertRedirect();
        $saved = DB::table('pms_saved_reports')->where('title', 'Çıkışa göre')->first();
        $this->assertSame('departure', json_decode($saved->filters, true)['mode']);
        $this->actingAs($this->user)->get(route('reports.saved.run', $saved->id))->assertRedirectContains('mode=departure');
    }

    /** P4375 (blok pick-up: ayrılan / alınan / bırakılan / kalan) cut-off tarihiyle. */
    public function test_block_report_has_cutoff(): void
    {
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'code' => 'CUT1', 'name' => 'Cut-off', 'type' => 'allotment', 'status' => 'definite', 'profile_id' => DB::table('pms_profiles')->value('id'),
            'start_date' => '2026-12-05', 'end_date' => '2026-12-07', 'cutoff_date' => '2026-12-02', 'created_at' => now(), 'updated_at' => now()]);
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->orderBy('id')->value('id');
        foreach (['2026-12-05' => [5, 2], '2026-12-06' => [5, 3]] as $date => [$a, $p]) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block, 'room_type_id' => $type, 'date' => $date, 'allotted' => $a, 'picked_up' => $p, 'released' => 0]);
        }
        $r = $this->report('blocks_by_type', '2026-12-01', '2026-12-14');
        $this->assertContains(['cutoff', 'date'], $r['columns']);
        $row = collect($r['rows'])->firstWhere('block', 'CUT1');
        $this->assertSame(['2026-12-02', 10, 5, 5], [substr((string) $row['cutoff'], 0, 10), $row['allotted'], $row['picked_up'], $row['remaining']]);
        $this->actingAs($this->user)->get('/reports?r=blocks_by_type&format=print&from=01.12.2026&to=14.12.2026')->assertOk()->assertSee('02.12.2026');
    }

    /** Yetki: finans raporu (P4556) ön büro rolüne kapalı; fiyat raporları açık. */
    public function test_permissions_follow_the_report_group(): void
    {
        $u = User::create(['username' => 'FOA1', 'name' => 'Ön', 'email' => 'foa1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($u)->get('/reports?r=department_totals_tax')->assertForbidden();
        $this->actingAs($u)->get('/reports?r=rate_discrepancy_detailed&show=1&mode=in_house')->assertOk();
    }
}
