<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Rapor eksikleri: oluşturma tarihine göre rezervasyonlar, bekleme listesi, vadesi gelen depozitolar, P4556 (faturası basılmamış, vergi
 * grubuyla) ve süzgeç kipleri (P4039 tarih aralığı, P4333 geliş / çıkış, P4324 / P4329 kipleri). Toplamlar bağımsız SQL ile karşılaştırılır;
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

    public function test_reservations_by_creation_date(): void
    {
        $res = Reservation::query()->where('property_id', $this->property)->orderBy('id')->limit(5)->get();
        $stamps = ['2026-11-20 00:00:00', '2026-11-20 10:00:00', '2026-11-21 23:59:59', '2026-11-22 00:00:00', '2026-11-19 23:59:59'];
        foreach ($res as $i => $r) {
            DB::table('pms_reservations')->where('id', $r->id)->update(['created_at' => $stamps[$i]]);
        }
        $result = $this->report('reservations_created', '2026-11-20', '2026-11-21');
        $sql = DB::table('pms_reservations')->where('property_id', $this->property)->whereBetween('created_at', ['2026-11-20 00:00:00', '2026-11-21 23:59:59']);
        $this->assertSame(3, (clone $sql)->count());
        $this->assertCount(3, $result['rows']);
        $this->assertSame((clone $sql)->count(), $result['totals']['confirmation']);
        $this->assertSame((int) (clone $sql)->whereNotIn('status', ['cancelled', 'no_show'])->sum('nights'), $result['totals']['nights']);
        $this->assertSame(['20.11.2026 00:00', '20.11.2026 10:00', '21.11.2026 23:59'], array_column($result['rows'], 'created'), 'oluşturma sırası');
        $base = (clone $sql)->where(fn ($q) => $q->whereNull('currency_code')->orWhere('currency_code', $this->p->base_currency))->sum('total_room_amount');
        if ((clone $sql)->whereNotNull('currency_code')->where('currency_code', '<>', $this->p->base_currency)->doesntExist()) {
            $this->assertSame(round((float) $base, 2), $result['totals']['revenue']);
        }
        // Test bulgusu bk: iptal / no-show kaydın tutarı gelire ve gece toplamına girmez; ayrı sütunda açıkça yazar
        DB::table('pms_reservations')->where('id', $res[0]->id)->update(['status' => 'cancelled', 'total_room_amount' => 7000, 'currency_code' => $this->p->base_currency]);
        DB::table('pms_reservations')->where('id', $res[1]->id)->update(['status' => 'no_show', 'total_room_amount' => 1500, 'currency_code' => $this->p->base_currency]);
        DB::table('pms_reservations')->where('id', $res[2]->id)->update(['status' => 'checked_out', 'total_room_amount' => 800, 'currency_code' => $this->p->base_currency]);
        $lost = $this->report('reservations_created', '2026-11-20', '2026-11-21');
        $this->assertSame([null, null, 800.0], array_column($lost['rows'], 'revenue'));
        $this->assertSame([7000.0, 1500.0, null], array_column($lost['rows'], 'cancelled_value'));
        $this->assertSame(round((float) (clone $sql)->whereNotIn('status', ['cancelled', 'no_show'])->sum('total_room_amount'), 2), $lost['totals']['revenue']);
        $this->assertSame(8500.0, $lost['totals']['cancelled_value']);
        $this->assertSame((int) DB::table('pms_reservations')->where('id', $res[2]->id)->value('nights'), $lost['totals']['nights']);
        $this->actingAs($this->user)->get('/reports?r=reservations_created&show=1&from=20.11.2026&to=21.11.2026')->assertOk()->assertSee(__('pms.reports.col.cancelled_value'));

        // Varsayılan: tek gün (iş günü)
        $this->actingAs($this->user)->get('/reports?r=reservations_created')->assertOk()->assertSee('name="to" value="01.12.2026"', false);
    }

    public function test_waitlist_report_matches_the_waitlist_screen_order_and_free_rooms(): void
    {
        $future = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-01')->orderBy('id')->limit(3)->get();
        $this->assertCount(3, $future);
        $reason = DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'waitlist', 'code' => 'WLF', 'name' => 'Dolu', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($future as $i => $r) {
            DB::table('pms_reservations')->where('id', $r->id)->update(['status' => 'waitlist', 'room_id' => null, 'arrival_date' => '2026-12-05', 'departure_date' => '2026-12-07', 'nights' => 2,
                'waitlist_priority' => [null, 2, 1][$i] ?? null, 'waitlist_reason_code_id' => $i === 1 ? $reason : null]);
        }
        app(AvailabilityService::class)->rebuild($this->property, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-10'));
        $result = $this->report('waitlist', '2026-12-01', '2026-12-14');
        $sql = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'waitlist')->whereBetween('arrival_date', ['2026-12-01', '2026-12-14']);
        $this->assertCount((clone $sql)->count(), $result['rows']);
        $this->assertSame((int) (clone $sql)->whereNotIn('status', ['cancelled', 'no_show'])->sum('nights'), $result['totals']['nights']);
        $this->assertSame([1, 2, null], array_slice(array_column($result['rows'], 'priority'), 0, 3), 'öncelik 1 önce, boş en sonda');
        $this->assertSame('WLF Dolu', $result['rows'][1]['reason']);
        $free = DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $future[1]->room_type_id)->whereBetween('date', ['2026-12-05', '2026-12-06'])->min('available');
        $row = collect($result['rows'])->firstWhere('confirmation', $future[1]->confirmation_number);
        $this->assertSame((int) $free, $row['free'], 'kalıştaki en az boş oda (müsaitlik tablosu)');
        // Ekranla aynı sıra
        $this->actingAs($this->user)->get('/waitlist?from=01.12.2026&to=14.12.2026')->assertOk()
            ->assertSeeInOrder(array_slice(array_column($result['rows'], 'confirmation'), 0, 3));
    }

    public function test_deposits_due_with_currency_totals(): void
    {
        $open = Reservation::query()->where('property_id', $this->property)->whereIn('status', ['confirmed', 'in_house'])->orderBy('id')->limit(3)->get();
        $closed = Reservation::query()->where('property_id', $this->property)->where('status', 'checked_out')->first()
            ?? tap($open[2])->update(['status' => 'cancelled']);
        $add = fn ($res, $due, $amount, $paid, $cur = 'TRY', $status = 'pending') => DB::table('pms_deposit_requests')->insert(['reservation_id' => $res->id, 'due_date' => $due,
            'amount' => $amount, 'paid_amount' => $paid, 'currency_code' => $cur, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $add($open[0], '2026-11-28', 1000, 200);
        $add($open[1], '2026-12-01', 500, 0);
        $add($open[1], '2026-12-05', 700, 0);           // vadesi gelmedi
        $add($open[0], '2026-11-25', 300, 300, 'TRY', 'paid');
        $add($closed, '2026-11-25', 900, 0);            // kapanmış rezervasyon
        $result = $this->report('deposits_due', '2026-12-01');
        $sql = DB::table('pms_deposit_requests as d')->join('pms_reservations as r', 'r.id', '=', 'd.reservation_id')->where('r.property_id', $this->property)
            ->whereIn('r.status', ['confirmed', 'tentative', 'waitlist', 'in_house'])->where('d.status', 'pending')->where('d.due_date', '<=', '2026-12-01')->whereColumn('d.paid_amount', '<', 'd.amount');
        $this->assertSame((clone $sql)->count(), $result['totals']['confirmation']);
        $this->assertSame(round((float) (clone $sql)->sum('d.amount'), 2), $result['totals']['requested']);
        $this->assertSame(round((float) (clone $sql)->sum(DB::raw('d.amount - d.paid_amount')), 2), $result['totals']['open']);
        $this->assertSame(1300.0, $result['totals']['open']);
        $this->assertSame(3, collect($result['rows'])->firstWhere('due_date', '2026-11-28')['overdue']);
        // İki para birimi: genel toplam boş, para birimi başına not; ara toplam para birimi içinde
        $add($open[1], '2026-11-30', 100, 0, 'EUR');
        $mixed = $this->report('deposits_due', '2026-12-01');
        $this->assertArrayNotHasKey('requested', $mixed['totals']);
        $this->assertStringContainsString('EUR: ', $mixed['note']);
        $html = view('reports._table', ['result' => $mixed])->render();
        $this->assertMatchesRegularExpression('/data-report-subtotal="TRY">.*1\.300,00/s', $html);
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

    /** Yetki: finans raporları (P4556, vadesi gelen depozitolar) ön büro rolüne kapalı; ön büro raporları açık. */
    public function test_permissions_follow_the_report_group(): void
    {
        $u = User::create(['username' => 'FOA1', 'name' => 'Ön', 'email' => 'foa1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($u)->get('/reports?r=department_totals_tax')->assertForbidden();
        $this->actingAs($u)->get('/reports?r=deposits_due')->assertForbidden();
        $this->actingAs($u)->get('/reports?r=reservations_created&show=1')->assertOk();
        $this->actingAs($u)->get('/reports?r=waitlist&show=1')->assertOk();
    }
}
