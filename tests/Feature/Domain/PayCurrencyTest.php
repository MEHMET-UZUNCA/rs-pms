<?php

namespace Tests\Feature\Domain;

use App\Domain\Logo\Transport\XmlFileTransport;
use App\Support\CurrencyIso;
use Illuminate\Support\Facades\DB;

/**
 * Otelin ödeme dövizleri EUP ("Pay Euro") ve USP ("Pay US Dollar") ayrı satırdır, EUR / USD'ye çevrilmez. Dış çıktıya (Logo) bankadaki
 * karşılığı gider (kur kuralı source_currency_code). Veriler uydurmadır.
 */
class PayCurrencyTest extends DomainTestCase
{
    public function test_pay_currencies_are_own_rows_and_exports_use_the_iso_code(): void
    {
        $rows = DB::table('pms_currencies')->whereIn('code', ['EUP', 'USP'])->orderBy('code')->get(['code', 'name', 'decimals', 'legacy_id']);
        $this->assertSame([['EUP', 'Pay Euro', 2], ['USP', 'Pay US Dollar', 2]], $rows->map(fn ($r) => [$r->code, $r->name, (int) $r->decimals])->all());
        $this->assertSame(['EUP' => 'EUR', 'USP' => 'USD'], DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)
            ->whereIn('currency_code', ['EUP', 'USP'])->orderBy('currency_code')->pluck('source_currency_code', 'currency_code')->all());
        DB::table('pms_currencies')->where('code', 'EUP')->update(['legacy_id' => '17']);   // Fidelio kimliği yazılabilir
        $this->assertTrue(DB::table('pms_currencies')->where('code', 'EUR')->exists(), 'EUR ayrı kalır');

        $this->assertSame(['EUR', 'USD', 'GBP', null], [CurrencyIso::code($this->property, 'EUP'), CurrencyIso::code($this->property, 'USP'),
            CurrencyIso::code($this->property, 'GBP'), CurrencyIso::code($this->property, null)]);

        // Önbellek yok: kural değişince (başka süreçte kaydedilse de) sonraki çağrı yeni karşılığı görür
        DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)->where('currency_code', 'USP')->update(['source_currency_code' => 'EUR']);
        $this->assertSame('EUR', CurrencyIso::code($this->property, 'USP'));
        DB::table('pms_exchange_rate_rules')->where('property_id', $this->property)->where('currency_code', 'USP')->update(['source_currency_code' => 'USD']);

        $batch = (object) ['id' => 9, 'property_id' => $this->property, 'business_date' => '2026-12-01', 'type' => 'daily_revenue', 'total_debit' => 100, 'total_credit' => 100];
        $line = fn (string $cur) => (object) ['account_code' => '100', 'cost_center' => null, 'debit' => 50, 'credit' => 0, 'line_no' => 1, 'description' => 'x',
            'foreign_amount' => 10, 'currency_code' => $cur, 'exchange_rate' => 5];
        $file = app(XmlFileTransport::class)->export($batch, collect([$line('EUP'), $line('USP')]), ['base_currency' => 'TRY', 'firm_no' => '1']);
        $xml = simplexml_load_string($file['content']);
        $this->assertSame(['EUR', 'USD'], array_map(fn ($t) => (string) $t->CURR_TRANS, iterator_to_array($xml->GL_VOUCHER->TRANSACTIONS->TRANSACTION, false)));
    }
}
