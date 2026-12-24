<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Services\TaxRateService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-159: paket elemanının para birimi (Suite8 Packages → Currency): dövizli fiyatta departman dağılımı, vergi, proforma, uyarılar. */
class PackageCurrencyTest extends DomainTestCase
{
    private int $type;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(TaxRateService::class)->importFidelioRates($this->property, ['100' => 16, '110' => 10, '130' => 10], CarbonImmutable::parse('2026-01-01'));
        $this->type = $this->roomType('DBL', 2);
        $this->rate('EUR', 37);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function rate(string $currency, float $rate): void
    {
        DB::table('pms_currencies')->insertOrIgnore(['code' => $currency, 'name' => $currency, 'is_active' => true]);
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => $currency, 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'ratecode_rate' => $rate, 'posting_rate' => $rate]);
    }

    private function package(?string $currency, float $adult = 500, bool $included = true, string $type = 'board', string $tc = '110', string $code = 'BBX'): int
    {
        $id = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code, 'type' => $type, 'posting_rhythm' => 'every_night', 'is_included_in_rate' => $included]);
        DB::table('pms_package_elements')->insert(['package_id' => $id, 'transaction_code_id' => $this->code($tc), 'calc' => 'per_person', 'amount_adult' => $adult, 'amount_child' => 0, 'currency_code' => $currency]);

        return $id;
    }

    private function stay(?int $package, float $price = 100, string $currency = 'EUR', int $nights = 2): Reservation
    {
        $rate = $this->rateCode('X'.$currency, ['package_id' => $package, 'currency_code' => $currency]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_default' => $price]);
        $service = app(ReservationService::class);
        $r = $service->create([
            'property_id' => $this->property, 'room_type_id' => $this->type, 'rate_code_id' => $rate, 'adults' => 1,
            'profile_id' => DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Kahvaltı, Misafir', 'nationality_code' => 'TR']),
            'arrival_date' => '2026-12-01', 'departure_date' => CarbonImmutable::parse('2026-12-01')->addDays($nights)->toDateString(),
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'PC', 'name' => 'Paket']),
            'source_code_id' => DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'PC', 'name' => 'Paket']),
        ]);
        $service->assignRoom($r, Room::query()->where('number', 'DBL1')->firstOrFail());

        return $service->checkIn($r->fresh());
    }

    /** @return array<string, float> */
    private function posted(string $date = '2026-12-01', string $column = 'amount'): array
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.stay_date', $date)
            ->groupBy('t.code')->selectRaw("t.code, SUM(p.{$column}) as total")->orderBy('t.code')->pluck('total', 'code')->map(fn ($a) => round((float) $a, 2))->all();
    }

    private function audit(): void
    {
        app(NightAuditService::class)->run($this->property);
        $this->travel(1)->days();
    }

    public function test_base_currency_element_splits_a_foreign_rate(): void
    {
        $r = $this->stay($this->package('TRY'));
        $this->assertSame([13.51, 13.51], $r->nightRows->map(fn ($n) => (float) $n->package_included_amount)->all());   // 500 / 37 EUR
        $expected = app(ProformaService::class)->nightTotals($r);
        $this->assertSame([3700.0, 'EUR', 100.0], array_values($expected['2026-12-01']));

        $this->audit();
        $this->assertSame(['100' => 3200.0, '110' => 500.0], $this->posted());
        $this->assertSame(['100' => 86.49, '110' => 13.51], $this->posted(column: 'foreign_amount'));   // döviz toplamı 100 EUR
        // Vergi departmanının oranıyla, kesin tutardan
        $tax = DB::table('pms_posting_taxes as x')->join('pms_postings as p', 'p.id', '=', 'x.posting_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->groupBy('t.code')->selectRaw('t.code, SUM(x.tax_amount) AS a')->pluck('a', 'code')->map(fn ($a) => round((float) $a, 2));
        $this->assertSame([441.38, 45.45], [$tax['100'], $tax['110']]);
        // Günlük gelir (raporlar, Logo): aynı dağılım
        $daily = DB::table('pms_daily_revenue as d')->join('pms_transaction_codes as t', 't.id', '=', 'd.transaction_code_id')->where('d.business_date', '2026-12-01')
            ->groupBy('t.code')->selectRaw('t.code, SUM(d.gross_amount) AS a')->pluck('a', 'code')->map(fn ($a) => round((float) $a, 2));
        $this->assertSame([3200.0, 500.0], [$daily['100'], $daily['110']]);
    }

    public function test_existing_element_keeps_its_meaning_and_total(): void
    {
        $this->stay($this->package(null, 20));
        $this->audit();
        $this->assertSame(['100' => 2960.0, '110' => 740.0], $this->posted());   // 20 EUR kahvaltı: eskisi gibi
    }

    public function test_foreign_element_on_base_rate_and_add_on_with_manual_amount(): void
    {
        $r = $this->stay($this->package('EUR', 10), 4000, 'TRY');
        $spa = $this->package('TRY', 300, false, 'addon', '130', 'SPA');
        $id = PackagePosting::attach($r, ['package_id' => $spa, 'date_from' => '2026-12-01', 'date_to' => '2026-12-01', 'amount_override' => '250']);
        $this->assertSame('TRY', DB::table('pms_reservation_packages')->where('id', $id)->value('currency_code'));
        DB::table('pms_package_elements')->where('package_id', $spa)->update(['currency_code' => 'EUR']);   // girilmiş elle tutarın anlamı değişmez
        $this->audit();
        $this->assertSame(['100' => 3630.0, '110' => 370.0, '130' => 250.0], $this->posted());
    }

    public function test_missing_rate_stops_the_audit_before_any_posting(): void
    {
        $r = $this->stay($this->package('USD', 10));
        DB::table('pms_currencies')->insertOrIgnore(['code' => 'USD', 'name' => 'USD', 'is_active' => true]);
        $this->assertSame([__('pms.catalog.err_no_rate', ['currency' => 'USD'])], PackagePosting::warnings($r));
        $this->assertNull(app(ProformaService::class)->nightTotals($r)['2026-12-01']['amount']);
        try {
            app(NightAuditService::class)->run($this->property);
        } catch (\Throwable) {
        }
        $this->assertSame([], $this->posted());
    }

    public function test_currency_chosen_later_applies_only_to_unposted_nights(): void
    {
        $package = $this->package(null);   // 500 "EUR": gece fiyatının tamamı kahvaltıya gidiyor (HATA-159)
        $r = $this->stay($package);
        $this->audit();
        $this->assertSame(['110' => 3700.0], $this->posted());
        $element = (int) DB::table('pms_package_elements')->where('package_id', $package)->value('id');

        // Kurulum ekranı etkilenen paketi ve fiyat kodunu gösterir; kart uyarır
        $this->actingAs($this->user)->get('/settings/packages?package='.$package)->assertOk()->assertSee('data-package-currency-affected', false)
            ->assertSee('XEUR (EUR)')->assertSee('data-rate-over', false)->assertSee(__('pms.catalog.currency_of_rate'));
        $this->get(route('reservations.edit', $r->id))->assertOk()->assertSee('data-package-warning', false);

        $form = ['transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => '500', 'amount_child' => '0'];
        $this->put("/settings/packages/{$package}/elements/{$element}", $form + ['currency_code' => ''])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertNull(DB::table('pms_package_elements')->where('id', $element)->value('currency_code'));   // seçilmeden kaydedilirse değişmez
        $this->put("/settings/packages/{$package}/elements/{$element}", $form + ['currency_code' => 'TRY'])->assertSessionHasNoErrors();
        $this->get('/settings/packages?package='.$package)->assertDontSee('data-package-currency-affected', false)->assertDontSee('data-rate-over', false);
        $card = $this->get(route('reservations.edit', $r->id))->assertOk()->assertDontSee('data-package-warning', false)->assertSee(__('pms.card.net_hint'));
        // bm: Paket sütunu gecenin dövizinde — yazılmış gece kayıtlı tutar, yazılmamış gece kapanışın yazacağı tutar (eski pay 500 değil)
        preg_match_all('/data-night-package>([^<]*)</', $card->getContent(), $shown);
        $this->assertSame(['100,00', '13,51'], $shown[1]);

        // Eski pay (500) elle fiyatı engellemez; pay güncel kurla
        app(NightPriceService::class)->change($r->fresh(), ['2026-12-02' => 90.0], $this->rateReason(), null);
        $this->audit();
        $this->assertSame(['110' => 3700.0], $this->posted());   // yazılmış gece aynı
        $this->assertSame(['100' => 2830.0, '110' => 500.0], $this->posted('2026-12-02'));
        $this->assertSame('13.51', (string) $r->nightRows()->where('stay_date', '2026-12-02')->value('package_included_amount'));
    }

    public function test_new_element_defaults_to_hotel_currency(): void
    {
        $package = $this->package('TRY');
        $this->actingAs($this->user)->post("/settings/packages/{$package}/elements", ['transaction_code_id' => $this->code('130'), 'calc' => 'per_person', 'amount_adult' => '10', 'amount_child' => '0'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['TRY', 'TRY'], DB::table('pms_package_elements')->where('package_id', $package)->pluck('currency_code')->all());
        $this->post("/settings/packages/{$package}/elements", ['transaction_code_id' => $this->code('130'), 'calc' => 'per_person', 'amount_adult' => '10', 'amount_child' => '0', 'currency_code' => 'ZZZ'])
            ->assertSessionHasErrors('currency_code');
    }

    public function test_migration_is_rerunnable(): void
    {
        $migration = require database_path('migrations/2026_12_31_120000_package_element_currency.php');
        $migration->up();
        $migration->down();
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('pms_package_elements', 'currency_code'));
    }
}
