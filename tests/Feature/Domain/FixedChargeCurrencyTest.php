<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\StayAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Dövizli sabit ücret (Reservations.txt 2811; kur: Cashier.txt 6075 Ratecode Rate, kapsam Setup.txt 17278). EUR kurları: 01.12 = 40, 02.12 = 50,
 * 03.12 = 60. Otopark 2 × 10 EUR: giriş 01.12 → gecede 800,00 TRY (günün kuruyla 1.000 / 1.200 olurdu). Oda 1.000 TRY.
 */
class FixedChargeCurrencyTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['EUR', 'USD'] as $currency) {
            DB::table('pms_currencies')->insertOrIgnore(['code' => $currency, 'name' => $currency, 'is_active' => true]);
        }
        foreach (['2026-12-01' => 40, '2026-12-02' => 50, '2026-12-03' => 60] as $date => $fx) {
            $this->fx('EUR', $date, $fx);
        }
    }

    private function fx(string $currency, string $date, float $rate): void
    {
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => $currency, 'business_date' => $date, 'rate_type' => 'day', 'ratecode_rate' => $rate, 'posting_rate' => $rate + 1]);
    }

    private function charge(Reservation $r, string $from, string $to, ?string $currency = 'EUR', array $x = []): int
    {
        return app(FixedChargeService::class)->add($r->fresh(), $x + ['transaction_code_id' => $this->code('110'), 'description' => 'Otopark', 'quantity' => 2, 'amount' => 10, 'frequency' => 'daily',
            'date_from' => $from, 'date_to' => $to, 'currency_code' => $currency]);
    }

    private function closeDay(string $bd): void
    {
        $this->travelTo(CarbonImmutable::parse($bd, 'Europe/Nicosia')->addDay()->setTime(3, 0));
        app(NightAuditService::class)->run($this->property);
    }

    /** @return list<array{0: float, 1: ?float, 2: ?float}> [TRY, döviz, kur] */
    private function posted(Reservation $r, string $night): array
    {
        return DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r->id)->where('p.source', 'fixed_charge')->whereDate('p.stay_date', $night)
            ->orderBy('p.id')->get(['p.amount', 'p.foreign_amount', 'p.exchange_rate'])
            ->map(fn ($p) => [round((float) $p->amount, 2), $p->foreign_amount === null ? null : (float) $p->foreign_amount, $p->exchange_rate === null ? null : (float) $p->exchange_rate])->all();
    }

    /** @return list<array{0: ?float, 1: ?float}> proformanın o günkü sabit ücretleri [TRY, döviz] */
    private function expected(Reservation $r, string $night): array
    {
        return collect(app(ProformaService::class)->build($r->fresh())['expected'])->where('description', 'Otopark')->where('date', $night)
            ->map(fn ($e) => [$e['amount'], $e['foreign']['amount'] ?? null])->values()->all();
    }

    public function test_charge_keeps_the_check_in_rate_through_the_stay_and_an_extension(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        $this->charge($r, '2026-12-01', '2026-12-02');
        $r = $this->checkIn($r, 'DBL1');
        $this->assertSame([[800.0, 20.0]], $this->expected($r, '2026-12-02'));
        $this->closeDay('2026-12-01');
        $this->svc->changeDates($r->fresh(), '2026-12-01', '2026-12-04');
        $this->charge($r, '2026-12-03', '2026-12-03');   // uzatılan geceye yeni ücret
        $this->assertSame([[800.0, 20.0]], $this->expected($r, '2026-12-03'));
        $this->assertSame([800.0, 800.0, 800.0], array_values(app(StayAmounts::class)->for($r->fresh())['extras']));
        $this->closeDay('2026-12-02');
        $this->closeDay('2026-12-03');
        $this->assertSame([[[800.0, 20.0, 40.0]], [[800.0, 20.0, 40.0]], [[800.0, 20.0, 40.0]]], array_map(fn ($d) => $this->posted($r, $d), ['2026-12-01', '2026-12-02', '2026-12-03']));
        $this->assertSame(5400.0, round((float) $r->folios()->sum('balance'), 2));   // 3 × (1.000 + 800)

        $this->actingAs($this->user());
        $folio = $r->folios()->where('window', 1)->sole();
        $this->get("/folios/{$folio->id}/print")->assertOk()->assertSee('(EUR 20,00)');
    }

    public function test_charge_without_currency_is_unchanged(): void
    {
        $r = $this->book('2026-12-01', '2026-12-02');
        $id = $this->charge($r, '2026-12-01', '2026-12-01', 'TRY');   // otel parası boş saklanır
        $this->assertNull(DB::table('pms_fixed_charges')->where('id', $id)->value('currency_code'));
        $r = $this->checkIn($r, 'DBL1');
        $this->closeDay('2026-12-01');
        $this->assertSame([[20.0, null, null]], $this->posted($r, '2026-12-01'));
    }

    public function test_refresh_reaches_a_base_currency_stay_and_posted_nights_stay(): void
    {
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['fx_refresh_method' => 'x_days_after_arrival', 'fx_refresh_value' => 2]);
        $r = $this->book('2026-12-01', '2026-12-04');
        $this->charge($r, '2026-12-01', '2026-12-03');
        $r = $this->checkIn($r, 'DBL1');
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
            $this->closeDay($d);
        }
        $this->assertSame([[[800.0, 20.0, 40.0]], [[800.0, 20.0, 40.0]], [[1200.0, 20.0, 60.0]]], array_map(fn ($d) => $this->posted($r, $d), ['2026-12-01', '2026-12-02', '2026-12-03']));
        $this->assertSame([800.0, 800.0, 1200.0], array_values(app(StayAmounts::class)->for($r->fresh())['extras']));   // yazılmış gece kaydın kuruyla
    }

    public function test_night_audit_stops_before_posting_anything_when_the_rate_is_missing(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        $this->charge($r, '2026-12-01', '2026-12-02', 'USD');
        $r = $this->checkIn($r, 'DBL1');
        $pro = app(ProformaService::class)->build($r);
        $this->assertSame([['USD'], 2000.0], [$pro['no_rate'], $pro['expected_total']]);
        $this->assertNull(app(StayAmounts::class)->for($r)['extras_total']);
        try {
            $this->closeDay('2026-12-01');
            $this->fail('kur yokken kapanmamalıydı');
        } catch (NightAuditException $e) {
            $this->assertSame(__('pms.fixed.err_no_rate', ['currency' => 'USD']), $e->getMessage());
        }
        $this->assertSame(0, DB::table('pms_postings')->count());
        $this->fx('USD', '2026-12-01', 35);
        $this->closeDay('2026-12-01');
        $this->assertSame([[700.0, 20.0, 35.0]], $this->posted($r, '2026-12-01'));
        $this->assertSame(1700.0, round((float) $r->folios()->sum('balance'), 2));
    }

    public function test_deposit_share_copy_and_authorization_use_the_currency(): void
    {
        $policy = DB::table('pms_deposit_policies')->insertGetId(['property_id' => $this->property, 'code' => 'YZD', 'name' => 'x']);
        DB::table('pms_deposit_policy_rules')->insert(['policy_id' => $policy, 'due_type' => 'on_booking', 'due_days' => 0, 'amount_type' => 'percent', 'amount_value' => 50]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['deposit_policy_id' => $policy]);
        $r = $this->book('2026-12-01', '2026-12-03');
        $this->charge($r, '2026-12-01', '2026-12-02');
        $pending = fn (Reservation $x) => (float) DB::table('pms_deposit_requests')->where('reservation_id', $x->id)->where('status', 'pending')->sum('amount');
        $this->assertSame(1800.0, $pending($r));   // %50 × (2.000 + 2 × 800)
        $this->assertSame(2400.0, app(ReservationOptionsService::class)->suggestedAuthorization($r->fresh()));   // 2.000 + 10 EUR × 40
        $this->charge($r, '2026-12-01', '2026-12-01', 'USD');   // kuru yok: talep olduğu gibi kalır
        $this->assertSame([1800.0, 1800.0], [$pending($r), app(DepositPolicyService::class)->required($r->fresh())[0]['amount']]);

        $b = $this->svc->shareWithNew($r->fresh(), (int) DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Yeni', 'display_name' => 'Yeni']), 0);
        $this->assertSame(['EUR', 'USD'], DB::table('pms_fixed_charges')->where('reservation_id', $b->id)->orderBy('id')->pluck('currency_code')->all());
    }

    public function test_card_saves_and_shows_the_currency(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-01', '2026-12-03');
        $form = ['transaction_code_id' => $this->code('110'), 'quantity' => '2', 'amount' => '10,50', 'frequency' => 'daily', 'date_from' => '01.12.2026', 'date_to' => '02.12.2026'];
        $url = "/reservations/{$r->id}/fixed-charges";
        $this->post($url, $form + ['currency_code' => 'XXX'])->assertSessionHasErrors('currency_code');
        $this->post($url, $form + ['currency_code' => 'EUR'])->assertSessionHasNoErrors()->assertSessionHas('status')->assertSessionMissing('warning');
        $this->post($url, $form + ['currency_code' => 'USD'])->assertSessionHas('warning', [__('pms.fixed.err_no_rate', ['currency' => 'USD'])]);
        $this->post($url, $form)->assertSessionHasNoErrors();
        $this->assertSame(['EUR', 'USD', null], DB::table('pms_fixed_charges')->where('reservation_id', $r->id)->orderBy('id')->pluck('currency_code')->all());
        $this->get("/reservations/{$r->id}")->assertOk()->assertSee('name="currency_code" form="fixed-charge-form"', false)->assertSeeInOrder(['21,00', 'EUR']);
        $this->get("/reservations/{$r->id}/proforma")->assertOk()->assertSee('EUR 21,00');
    }

    /** 3 × 3,33 EUR = 9,99 EUR × 41,2345 = 411,932655 → 411,93; %5 vergi hariç kodda proforma ve kayıt aynı: 432,53 TRY (10,49 EUR). */
    public function test_uneven_rate_and_tax_exclusive_code_match_the_proforma(): void
    {
        DB::table('pms_exchange_rates')->where('business_date', '2026-12-01')->update(['ratecode_rate' => 41.2345]);
        $r = $this->book('2026-12-01', '2026-12-02');
        $this->charge($r, '2026-12-01', '2026-12-01', 'EUR', ['quantity' => 3, 'amount' => 3.33]);
        $r = $this->checkIn($r, 'DBL1');
        $this->assertSame([[411.93, 9.99]], $this->expected($r, '2026-12-01'));
        DB::table('pms_transaction_codes')->where('id', $this->code('110'))->update(['is_tax_inclusive' => false]);
        $this->assertSame([[432.53, 9.99]], $this->expected($r, '2026-12-01'));
        $this->closeDay('2026-12-01');
        $this->assertSame([[432.53, 10.49, 41.2345]], $this->posted($r, '2026-12-01'));
    }
}
