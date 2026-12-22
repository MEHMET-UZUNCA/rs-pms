<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Services\ExchangeRateService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Domain\DomainTestCase;

class ExchangeRateTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        ExchangeRateService::setSource($this->property, 'tcmb', null);   // örnek dosya TCMB'nin
    }

    private function xml(): string
    {
        return file_get_contents(base_path('tests/Fixtures/tcmb-today.xml'));
    }

    public function test_tcmb_xml_is_parsed_per_unit(): void
    {
        $rates = ExchangeRateService::parse($this->xml());
        $this->assertSame(50.6441, $rates['USD']['forex_sell']);
        $this->assertSame(50.5177, $rates['USD']['cash_buy']);
        $this->assertEqualsWithDelta(0.318607, $rates['JPY']['forex_sell'], 0.000001);   // TCMB: 100 JPY
    }

    public function test_kktc_style_xml_with_turkish_tags_is_parsed(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><KURLAR><Resmi_Kur><Sembol>EUR</Sembol><Birim>1</Birim><Doviz_Alis>55,1000</Doviz_Alis>'
            .'<Doviz_Satis>55,4000</Doviz_Satis><Efektif_Alis>55,0000</Efektif_Alis><Efektif_Satis>55,6000</Efektif_Satis></Resmi_Kur></KURLAR>';
        $this->assertSame(['forex_buy' => 55.1, 'forex_sell' => 55.4, 'cash_buy' => 55.0, 'cash_sell' => 55.6], ExchangeRateService::parse($xml)['EUR']);
    }

    public function test_fetch_applies_rocks_rules_like_fidelio(): void
    {
        $count = app(ExchangeRateService::class)->fetch($this->property, $this->xml());
        $this->assertSame(DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)->count(), $count);
        $usd = app(ExchangeRateService::class)->current($this->property, 'USD');
        $this->assertSame('2026-12-01', $usd->business_date->toDateString());
        $this->assertEqualsWithDelta(50.6441, (float) $usd->posting_rate, 0.0001);       // Fidelio Rate 50,64
        $this->assertEqualsWithDelta(48.1119, (float) $usd->cash_rate, 0.0001);          // Fidelio Cash Rate 48,11 (−%5)
        $this->assertEqualsWithDelta(50.6441, (float) $usd->ratecode_rate, 0.0001);
        $this->assertSame('tcmb', $usd->source);

        // Kâr payı ve dayanak değişince yeni kur
        DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUR')->update(['base' => 'forex_buy', 'rate_margin_pct' => 2]);
        app(ExchangeRateService::class)->fetch($this->property, $this->xml());
        $this->assertEqualsWithDelta(55.2971 * 1.02, (float) app(ExchangeRateService::class)->current($this->property, 'EUR')->posting_rate, 0.0001);
    }

    /** Canlı ölçüm (KKTC Merkez Bankası döviz satış = Fidelio günlük kuru): EUP / USP bankanın EUR / USD satış kurunun 2 ondalığa yuvarlanmışı. */
    public function test_eup_and_usp_are_the_bank_selling_rate_rounded_to_two_decimals(): void
    {
        $svc = app(ExchangeRateService::class);
        foreach (['EUP', 'USP'] as $code) {
            DB::table('pms_currencies')->insertOrIgnore(['code' => $code, 'name' => $code, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUR')->update(['rate_margin_pct' => 1]);
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->assertSame(1.0, (float) DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUR')->value('rate_margin_pct'), 'var olan kural ezilmez');
        DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUR')->update(['rate_margin_pct' => 0]);
        $this->assertSame(['EUR', 'forex_sell', 2], array_values((array) DB::table('pms_exchange_rate_rules')->where('currency_code', 'EUP')->first(['source_currency_code', 'base', 'round_decimals'])));

        $xml = fn (string $eur, string $usd) => "<KURLAR><Kur><Sembol>EUR</Sembol><Birim>1</Birim><Doviz_Alis>50,1</Doviz_Alis><Doviz_Satis>{$eur}</Doviz_Satis></Kur>"
            ."<Kur><Sembol>USD</Sembol><Birim>1</Birim><Doviz_Alis>50,1</Doviz_Alis><Doviz_Satis>{$usd}</Doviz_Satis></Kur></KURLAR>";
        foreach (['2026-12-21' => ['55,0322', '51,3241', 55.0322, 55.03, 51.3241, 51.32], '2026-12-22' => ['54,9999', '51,4406', 54.9999, 55.00, 51.4406, 51.44]] as $day => [$eur, $usd, $eurRate, $eup, $usdRate, $usp]) {
            DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $day]);
            $svc->fetch($this->property, $xml($eur, $usd));
            foreach (['EUR' => $eurRate, 'EUP' => $eup, 'USD' => $usdRate, 'USP' => $usp] as $code => $expected) {
                $this->assertSame($expected, (float) $svc->current($this->property, $code, $day)->posting_rate, $code.' '.$day);
            }
            $this->assertSame([$eup, $eup], [(float) $svc->current($this->property, 'EUP', $day)->cash_rate, (float) $svc->current($this->property, 'EUP', $day)->ratecode_rate]);
        }

        // Sıra: kur → oran → yuvarlama, üç kurda; ekranda seçilir. Doğrudan girilen kur yuvarlanmaz
        $this->actingAs($this->user)->put('/settings/exchange-rates/EUP', ['base' => 'forex_sell', 'source_currency_code' => 'EUR', 'rate_margin_pct' => '1', 'cash_margin_pct' => '-5',
            'ratecode_margin_pct' => '2', 'round_decimals' => '1', 'is_auto' => '1'])->assertSessionHasNoErrors();
        $r = $svc->current($this->property, 'EUP');
        $this->assertSame([55.5, 52.2, 56.1], [(float) $r->posting_rate, (float) $r->cash_rate, (float) $r->ratecode_rate]);
        $svc->manual($this->property, 'EUP', ['posting_rate' => 55.1234], $this->user->id);
        $this->assertSame(55.1234, (float) $svc->current($this->property, 'EUP')->posting_rate);
        $this->actingAs($this->user)->get('/settings/exchange-rates/EUP/edit')->assertOk()->assertSee('Rounding (decimals)');
        $this->put('/settings/exchange-rates/EUP', ['base' => 'forex_sell', 'round_decimals' => '9'])->assertSessionHasErrors('round_decimals');
    }

    public function test_default_source_is_the_north_cyprus_central_bank_unless_chosen_on_screen(): void
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->assertSame('tcmb', ExchangeRateService::source($this->property), 'ekrandaki seçim kalır');
        DB::table('pms_settings')->where('key', ExchangeRateService::SETTING)->delete();
        $this->assertSame('kktcmb', ExchangeRateService::source($this->property));
        Http::fake(['mb.gov.ct.tr/*' => Http::response('<KURLAR><Kur><Sembol>USD</Sembol><Birim>1</Birim><Doviz_Satis>51,4406</Doviz_Satis></Kur></KURLAR>')]);
        $this->artisan('pms:fetch-exchange-rates')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->url() === 'https://mb.gov.ct.tr/kur/gunluk.xml');
        $this->assertSame(['51.44060000', 'kktcmb'], [(string) ($r = app(ExchangeRateService::class)->current($this->property, 'USD'))->posting_rate, $r->source]);
    }

    /** Banka cevap vermezse başka kaynağa geçilmez: son kur geçerli kalır, ekran ve pms:health uyarır, elle giriş çalışır. */
    public function test_unreachable_bank_keeps_the_last_rate_warns_and_never_switches_source(): void
    {
        DB::table('pms_settings')->where('key', ExchangeRateService::SETTING)->delete();   // varsayılan: KKTC Merkez Bankası
        $svc = app(ExchangeRateService::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:10:00', 'Europe/Istanbul'));
        $svc->fetch($this->property, $this->xml());
        $before = DB::table('pms_exchange_rates')->orderBy('id')->get()->all();
        $usd = (string) $svc->current($this->property, 'USD')->posting_rate;
        $this->actingAs($this->user)->get('/settings/exchange-rates')->assertOk()->assertDontSee('data-rates-overdue', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'Europe/Istanbul'));
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);
        foreach ([fn () => Http::response('', 503), fn () => throw new ConnectionException('cURL error 28: timed out'), fn () => Http::response('<html>bakım</html>')] as $answer) {
            Http::swap(new Factory);
            \Illuminate\Support\Sleep::fake();
            Http::fake(['mb.gov.ct.tr/*' => $answer, '*' => Http::response($this->xml())]);
            $this->artisan('pms:fetch-exchange-rates')->assertFailed();
            $this->post('/settings/exchange-rates/fetch')->assertSessionHas('error');
            Http::assertNotSent(fn ($r) => ! str_starts_with($r->url(), 'https://mb.gov.ct.tr/'));
        }
        $this->assertEquals($before, DB::table('pms_exchange_rates')->orderBy('id')->get()->all());
        $this->assertSame('kktcmb', ExchangeRateService::source($this->property));
        $this->assertSame($usd, (string) $svc->current($this->property, 'USD')->posting_rate);

        $this->get('/settings/exchange-rates')->assertOk()->assertSee('data-rates-overdue', false)->assertSee('KKTC Central Bank')->assertSee('01.12.2026');
        $health = collect((new \App\Support\Health\SystemHealth)->run())->firstWhere('check', 'Döviz kurları (RCK)');
        $this->assertSame('fail', $health['status']);
        $this->assertStringContainsString('kktcmb', $health['detail']);

        $this->put('/settings/exchange-rates/USD', ['base' => 'forex_sell', 'is_auto' => '1', 'posting_rate' => '52,5'])->assertSessionHasNoErrors();
        $this->assertSame(['52.50000000', 'manual'], [(string) ($r = $svc->current($this->property, 'USD'))->posting_rate, $r->source]);
        ExchangeRateService::setSource($this->property, 'manual', $this->user->id);
        $this->get('/settings/exchange-rates')->assertDontSee('data-rates-overdue', false);
    }

    public function test_new_rule_starts_from_the_selling_rate(): void
    {
        DB::table('pms_exchange_rate_rules')->where('currency_code', 'SAR')->delete();
        DB::table('pms_exchange_rate_rules')->insert(['property_id' => $this->property, 'currency_code' => 'SAR']);
        $this->assertSame(['forex_sell', null], array_values((array) DB::table('pms_exchange_rate_rules')->where('currency_code', 'SAR')->first(['base', 'round_decimals'])));
    }

    public function test_command_uses_source_url_and_screen_shows_rates(): void
    {
        Http::fake(['www.tcmb.gov.tr/*' => Http::response($this->xml())]);
        $this->artisan('pms:fetch-exchange-rates')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->url() === 'https://www.tcmb.gov.tr/kurlar/today.xml');

        // Okunamayan dosya: bankaya gitmeden hata
        $this->artisan('pms:fetch-exchange-rates --file=/yok/kur.xml')->expectsOutputToContain('/yok/kur.xml')->assertFailed();
        Http::assertSentCount(1);

        $this->actingAs($this->user)->get('/settings/exchange-rates')->assertOk()
            ->assertSee('Exchange Rates')->assertSee('USD')->assertSee('50,6441')->assertSee('48,1119')->assertSee('TCMB (Central Bank of Turkey)');

        $this->actingAs($this->user)->put('/settings/exchange-rates/source', ['source' => 'kktcmb'])->assertSessionHas('status');
        $this->assertSame('kktcmb', ExchangeRateService::source($this->property));
        Http::fake(['mb.gov.ct.tr/*' => Http::response('', 503)]);
        $this->actingAs($this->user)->post('/settings/exchange-rates/fetch')->assertSessionHas('error');
    }

    public function test_rule_and_manual_rate_from_screen(): void
    {
        app(ExchangeRateService::class)->fetch($this->property, $this->xml());
        $this->actingAs($this->user)->get('/settings/exchange-rates/GBP/edit')->assertOk()->assertSee('Hotel rate rule');

        $this->actingAs($this->user)->put('/settings/exchange-rates/GBP', ['base' => 'forex_sell', 'rate_margin_pct' => '1', 'cash_margin_pct' => '-4', 'ratecode_margin_pct' => '0', 'is_auto' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $gbp = app(ExchangeRateService::class)->current($this->property, 'GBP');
        $this->assertEqualsWithDelta(66.3018 * 1.01, (float) $gbp->posting_rate, 0.0001);   // kural değişince bugünün kuru yeniden hesaplanır
        $this->assertEqualsWithDelta(66.3018 * 0.96, (float) $gbp->cash_rate, 0.0001);

        $this->actingAs($this->user)->put('/settings/exchange-rates/GBP', ['base' => 'forex_sell', 'rate_margin_pct' => '1', 'cash_margin_pct' => '-4', 'ratecode_margin_pct' => '0', 'is_auto' => '0',
            'posting_rate' => '67,00', 'cash_rate' => '64'])->assertSessionHasNoErrors();
        $gbp = app(ExchangeRateService::class)->current($this->property, 'GBP');
        $this->assertSame(['67.00000000', '64.00000000', 'manual'], [(string) $gbp->posting_rate, (string) $gbp->cash_rate, $gbp->source]);

        app(ExchangeRateService::class)->fetch($this->property, $this->xml());   // otomatik kapalı: elle kur korunur
        $this->assertSame('67.00000000', (string) app(ExchangeRateService::class)->current($this->property, 'GBP')->posting_rate);

        $this->actingAs($this->user)->put('/settings/exchange-rates/GBP', ['base' => 'x'])->assertSessionHasErrors('base');
    }

    /** Denetim 20: otomatik çekim açıkken de günün elle girilen kuru öğleden sonraki (15:40) çekimde ezilmez; ertesi gün yine bankadan. */
    public function test_scheduled_fetch_keeps_a_manual_rate_of_the_day(): void
    {
        $svc = app(ExchangeRateService::class);
        $svc->fetch($this->property, $this->xml());
        $svc->manual($this->property, 'GBP', ['posting_rate' => 67.0, 'cash_rate' => 64.0], $this->user->id);
        $this->assertTrue((bool) DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)->where('currency_code', 'GBP')->value('is_auto'));

        $svc->fetch($this->property, $this->xml());   // 15:40 çekimi
        $gbp = $svc->current($this->property, 'GBP');
        $this->assertSame(['67.00000000', 'manual'], [(string) $gbp->posting_rate, $gbp->source]);
        $this->assertNotSame('manual', $svc->current($this->property, 'EUR')->source);   // diğer dövizler güncellenir

        $next = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'))->addDay()->toDateString();
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $next]);
        $svc->fetch($this->property, $this->xml());   // ertesi gün: banka kuru
        $this->assertNotSame('manual', $svc->current($this->property, 'GBP', $next)->source);
    }
}
