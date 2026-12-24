<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ShareRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Kılavuzun kur kuralı "rates, packages and fixed charges" içindir (Setup.txt 17278): fiyat kodundan başka dövizdeki paket elemanı da
 * rezervasyonun sözleşme kuruyla yazılır. Kurlar: 01.12 EUR 40 / USD 32, 02.12 EUR 50 / USD 45, 03.12 EUR 60 / USD 48.
 */
class ForeignPackageContractRateTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026-12-01' => [40, 32], '2026-12-02' => [50, 45], '2026-12-03' => [60, 48]] as $date => [$eur, $usd]) {
            foreach (['EUR' => $eur, 'USD' => $usd] as $currency => $fx) {
                DB::table('pms_currencies')->insertOrIgnore(['code' => $currency, 'name' => $currency, 'is_active' => true]);
                DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => $currency, 'business_date' => $date, 'rate_type' => 'day', 'ratecode_rate' => $fx, 'posting_rate' => $fx]);
            }
        }
    }

    private function package(string $code, string $transaction, float $amount, bool $included, string $currency = 'USD', string $calc = 'per_person'): int
    {
        $id = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code, 'type' => $included ? 'board' : 'addon', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => $included]);
        DB::table('pms_package_elements')->insert(['package_id' => $id, 'transaction_code_id' => $this->code($transaction), 'calc' => $calc, 'amount_adult' => $amount, 'amount_child' => 0, 'currency_code' => $currency]);

        return $id;
    }

    private function code2(string $code, string $currency, float $double, ?int $package = null): int
    {
        $id = $this->rateCode($code, ['currency_code' => $currency, 'package_id' => $package]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $id, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => $double, 'price_2' => $double]);

        return $id;
    }

    private function addOn(Reservation $r, int $package): void
    {
        DB::table('pms_reservation_packages')->insert(['reservation_id' => $r->id, 'package_id' => $package, 'quantity' => 1, 'date_from' => $r->arrival_date->toDateString(),
            'date_to' => CarbonImmutable::parse($r->departure_date)->subDay()->toDateString()]);
    }

    private function closeDay(string $bd): void
    {
        $this->travelTo(CarbonImmutable::parse($bd, 'Europe/Nicosia')->addDay()->setTime(3, 0));
        app(NightAuditService::class)->run($this->property);
    }

    /** @return list<float> gecenin satırları (TRY), yazılma sırasından bağımsız, küçükten büyüğe */
    private function posted(Reservation $r, string $night): array
    {
        return DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r->id)->whereDate('p.stay_date', $night)
            ->pluck('p.amount')->map(fn ($a) => round((float) $a, 2))->sort()->values()->all();
    }

    private function total(Reservation $r, string $night): float
    {
        return app(ProformaService::class)->nightTotals($r->fresh())[$night]['amount'];
    }

    public function test_included_and_extra_usd_packages_on_a_eur_rate_keep_the_check_in_rate(): void
    {
        $code = $this->code2('QEUR', 'EUR', 100, $this->package('BBU', '110', 10, true));
        $r = $this->book('2026-12-01', '2026-12-04', ['rate_code_id' => $code]);
        $this->addOn($r, $this->package('SPA', '100', 5, false, calc: 'per_room'));
        $r = $this->checkIn($r, 'DBL1');
        // 100 EUR × 40 = 4.000: kahvaltı 20 USD × 32 = 640 + oda 3.360; ek paket 5 USD × 32 = 160
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $night) {
            $this->assertSame(4160.0, $this->total($r, $night), $night);
            $this->closeDay($night);
            $this->assertSame([160.0, 640.0, 3360.0], $this->posted($r, $night), $night);
        }
        $this->assertSame(12480.0, round((float) $r->folios()->sum('balance'), 2));   // 3 × 4.160
    }

    public function test_included_share_floor_uses_the_contract_rate(): void
    {
        $code = $this->code2('QEUR', 'EUR', 100, $this->package('BBU', '110', 10, true));
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-04', ['rate_code_id' => $code]), 'DBL1');
        $this->closeDay('2026-12-01');
        $night = $r->nightRows()->where('stay_date', '2026-12-02')->sole();
        $this->assertSame(16.0, PackagePosting::includedShare($night, $r->fresh()));   // 640 ÷ 40; günün kuruyla 900 ÷ 50 = 18
    }

    /** Fiyat otel parasında, paket dövizli: aylık yenilemede paketin kuru değişir, oda fiyatı değişmez. */
    public function test_refresh_method_also_reaches_the_foreign_package_of_a_base_currency_rate(): void
    {
        $code = $this->code2('QTRY', 'TRY', 5000, $this->package('BBU', '110', 10, true));
        DB::table('pms_rate_codes')->where('id', $code)->update(['fx_refresh_method' => 'x_days_after_arrival', 'fx_refresh_value' => 2]);
        $r = $this->checkIn($this->book('2026-12-01', '2026-12-04', ['rate_code_id' => $code]), 'DBL1');
        foreach (['2026-12-01' => 640.0, '2026-12-02' => 640.0, '2026-12-03' => 960.0] as $night => $breakfast) {   // 03.12: girişten 2 gün sonra, 20 × 48
            $this->closeDay($night);
            $this->assertSame([$breakfast, 5000.0 - $breakfast], $this->posted($r, $night), $night);
        }
    }

    /**
     * Farklı dövizli paylaşım (elle bölünmüş): girişte yalnız kur yenilenir; payların döviz tutarı değişmez, otel parası her kaydın kendi
     * sözleşme kuruyla yürür. 100 EUR oda: 50 EUR + 62,50 USD (01.12 kuruyla 2.000 + 2.000).
     */
    public function test_check_in_refresh_keeps_the_split_foreign_amounts(): void
    {
        $a = $this->book('2026-12-02', '2026-12-03', ['rate_code_id' => $this->code2('QEUR', 'EUR', 100)]);
        $b = $this->book('2026-12-02', '2026-12-03', ['adults' => 1, 'rate_code_id' => $this->code2('QUSD', 'USD', 100)]);
        $this->svc->share($a, $b);
        $this->svc->update($b->fresh(), ['adults' => 0]);
        $this->svc->changeShareRate($a->fresh(), 'split');
        $amounts = fn () => array_map(fn ($r) => (float) $r->nightRows()->where('stay_date', '2026-12-02')->value('amount'), [$a, $b]);
        $this->assertSame([50.0, 62.5], $amounts());
        $this->assertSame([2000.0, 2000.0], [$this->total($a, '2026-12-02'), $this->total($b, '2026-12-02')]);

        $this->closeDay('2026-12-01');
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());   // Refresh at check in: 02.12 kurları (50 / 45)
        $this->assertSame([50.0, 62.5], $amounts());
        $this->closeDay('2026-12-02');
        $this->assertSame([[2500.0], [2812.5]], [$this->posted($a, '2026-12-02'), $this->posted($b, '2026-12-02')]);   // 50 × 50; 62,5 × 45
    }

    /** Kartın "iki kez yazılıyor" uyarısının toplamı otel parasındadır (Reservations.txt 7711: paylaşım toplamları hep ana para biriminde). */
    public function test_doubled_share_total_is_in_base_currency(): void
    {
        $a = $this->book('2026-12-01', '2026-12-02', ['adults' => 2, 'rate_code_id' => $this->code2('QEUR', 'EUR', 100)]);
        $b = $this->book('2026-12-01', '2026-12-02', ['adults' => 2, 'rate_code_id' => $this->code2('QUSD', 'USD', 100)]);
        $this->svc->share($a, $b);
        $this->assertStringContainsString('7200', json_encode(ShareRate::doubled($a->fresh())));   // 100 × 40 + 100 × 32
    }
}
