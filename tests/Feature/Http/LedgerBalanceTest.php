<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\LedgerBalanceService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reports\ReportBuilder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 defter bakiyeleri: misafir, depozito ve cari (A/R) gün bakiyesi pms_ledger_balances'e; Trial Balance kayıtlı bakiyeyi kullanır; geçmiş günler backfill. */
class LedgerBalanceTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    private function tc(string $code): TransactionCode
    {
        return TransactionCode::query()->where('property_id', $this->property)->where('code', $code)->firstOrFail();
    }

    public function test_balances_for_all_ledgers_trial_balance_and_backfill(): void
    {
        $property = Property::findOrFail($this->property);
        $day = $property->current_business_date->toDateString();
        $postings = app(PostingService::class);
        $fa = app(FolioService::class)->saveAccount($this->property, ['folio_number' => '98766', 'name' => 'Defter testi', 'valid_from' => null], null, null);
        $postings->charge($fa, $this->tc('510'), 120, 1, null, ['no_routing' => true]);
        $deposit = TransactionCode::query()->where('property_id', $this->property)->where('type', 'deposit')->firstOrFail();
        $postings->payment($fa, $deposit, 70);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Defter Ltd',
            'display_name' => 'Defter Ltd', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $acc = DB::table('pms_ar_accounts')->find(app(ArService::class)->saveAccount($this->property, ['profile_id' => $profile, 'name' => 'Defter Ltd', 'status' => 'active',
            'payment_terms_days' => 30, 'currency_code' => 'TRY'], null, null));
        app(ArService::class)->manualCharge($acc, 400, $day, 'test', null);
        app(ArService::class)->manualCharge($acc, -50, $day, 'düzeltme', null);

        $sum = fn (string $ledger, string $op) => (float) DB::table('pms_postings')->where('property_id', $this->property)->where('ledger', $ledger)->where('business_date', $op, $day)->sum('amount');
        $arSum = fn (string $op) => (float) DB::table('pms_ar_invoices')->where('property_id', $this->property)->where('business_date', $op, $day)->sum('amount')
            - (float) DB::table('pms_ar_payments')->where('property_id', $this->property)->where('business_date', $op, $day)->sum('amount');
        $rows = app(LedgerBalanceService::class)->record($this->property, $day);
        $this->assertEqualsWithDelta($sum('guest', '<'), $rows['guest']['opening'], 0.001);
        $this->assertEqualsWithDelta($sum('guest', '<='), $rows['guest']['closing'], 0.001);
        $this->assertEqualsWithDelta($sum('deposit', '<='), $rows['deposit']['closing'], 0.001);
        $this->assertGreaterThanOrEqual(70.0, $rows['deposit']['credits']);
        $this->assertEqualsWithDelta($arSum('<='), $rows['ar']['closing'], 0.001);
        $this->assertGreaterThanOrEqual(400.0, $rows['ar']['debits']);
        $this->assertGreaterThanOrEqual(50.0, $rows['ar']['credits']);
        $this->assertSame(3, DB::table('pms_ledger_balances')->where('property_id', $this->property)->where('business_date', $day)->count());

        // Trial Balance kayıtlı kapanışı kullanır; kayıtlı bakiye hareketlerle tutmuyorsa fark satırı çıkar
        DB::table('pms_ledger_balances')->where('property_id', $this->property)->where('business_date', $day)->where('ledger', 'deposit')
            ->update(['closing' => DB::raw('closing + 5')]);
        $report = collect(app(ReportBuilder::class)->run('trial_balance', $property, ['from' => $property->current_business_date, 'to' => $property->current_business_date])['rows']);
        $deposit = $report->where('ledger', __('pms.reports.tb.ledgers.deposit'));
        $this->assertEqualsWithDelta($rows['deposit']['closing'] + 5, $deposit->first(fn ($r) => trim($r['line']) === __('pms.reports.tb.lines.closing'))['amount'], 0.001);
        $this->assertEqualsWithDelta(5.0, $deposit->first(fn ($r) => trim($r['line']) === __('pms.reports.tb_snapshot_difference'))['amount'], 0.001);

        // Geçmiş günler: eksikler yazılır, --overwrite yeniden hesaplar; zincir: her gün açılış = önceki günün kapanışı
        DB::table('pms_ledger_balances')->delete();
        $first = collect([DB::table('pms_postings')->where('property_id', $this->property)->min('business_date'),
            DB::table('pms_ar_invoices')->where('property_id', $this->property)->min('business_date')])->filter()->min();
        $this->artisan('pms:ledger-backfill')->assertSuccessful();
        $guest = DB::table('pms_ledger_balances')->where('property_id', $this->property)->where('ledger', 'guest')->orderBy('business_date')->get();
        $this->assertSame($first, (string) $guest->first()->business_date);
        $this->assertSame($property->current_business_date->subDay()->toDateString(), (string) $guest->last()->business_date);
        $this->assertNull(DB::table('pms_ledger_balances')->where('business_date', $day)->first());
        $guest->sliding(2)->each(fn ($pair) => $this->assertEqualsWithDelta((float) $pair->first()->closing, (float) $pair->last()->opening, 0.001));
        $this->assertEqualsWithDelta($sum('guest', '<'), (float) $guest->last()->closing, 0.001);
        $this->assertEqualsWithDelta($arSum('<'), (float) DB::table('pms_ledger_balances')->where('ledger', 'ar')->orderByDesc('business_date')->value('closing'), 0.001);

        DB::table('pms_ledger_balances')->where('ledger', 'guest')->where('business_date', $guest->last()->business_date)->update(['closing' => 1]);
        $this->artisan('pms:ledger-backfill')->assertSuccessful();   // var olana dokunmaz
        $this->assertSame(1.0, (float) DB::table('pms_ledger_balances')->where('ledger', 'guest')->where('business_date', $guest->last()->business_date)->value('closing'));
        $this->artisan('pms:ledger-backfill', ['--overwrite' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($sum('guest', '<'), (float) DB::table('pms_ledger_balances')->where('ledger', 'guest')->where('business_date', $guest->last()->business_date)->value('closing'), 0.001);
    }

    /** Canlıya geçişte bir kez: data migration bakiyeleri --overwrite ile yeniden hesaplar (eski, eksik açılışlı misafir satırı düzelir). */
    public function test_data_migration_recomputes_balances_once(): void
    {
        $property = Property::findOrFail($this->property);
        $last = $property->current_business_date->subDay()->toDateString();
        DB::table('pms_ledger_balances')->insert(['property_id' => $this->property, 'business_date' => $last, 'ledger' => 'guest', 'opening' => 0, 'debits' => 0,
            'credits' => 0, 'closing' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $migration = require database_path('migrations/2026_12_21_190000_ledger_balances_backfill.php');
        $migration->up();
        $expected = (float) DB::table('pms_postings')->where('property_id', $this->property)->where('ledger', 'guest')->where('business_date', '<=', $last)->sum('amount');
        $this->assertEqualsWithDelta($expected, (float) DB::table('pms_ledger_balances')->where('ledger', 'guest')->where('business_date', $last)->value('closing'), 0.001);
        $this->assertTrue(DB::table('pms_ledger_balances')->where('ledger', 'ar')->where('business_date', $last)->exists());
    }
}
