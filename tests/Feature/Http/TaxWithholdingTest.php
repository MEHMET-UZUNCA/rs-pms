<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 5: stopaj (vergi kesintisi) — cari tahsilatla birlikte kesilen tutar, belge takibi, iptal. */
class TaxWithholdingTest extends DomainTestCase
{
    private User $user;

    private object $account;

    private int $arInvoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Belediye',
            'display_name' => 'Belediye', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user)->post('/accounts-receivable', ['account_number' => 'BEL1', 'profile_id' => $profile, 'name' => 'Belediye', 'status' => 'active',
            'payment_terms_days' => 30, 'currency_code' => 'TRY', 'withholding_rate' => '5,00', 'withholding_basis' => 'net'])->assertSessionHasNoErrors();
        $this->account = DB::table('pms_ar_accounts')->where('account_number', 'BEL1')->sole();

        // Fatura: net 1.000 + KDV 200 = 1.200, cari hesaba düşmüş
        $folio = (int) DB::table('pms_folios')->value('id');
        $invoice = DB::table('pms_invoices')->insertGetId(['property_id' => $this->property, 'invoice_number' => 'WH-1', 'folio_id' => $folio, 'bill_to_name' => 'Belediye',
            'business_date' => '2026-12-01', 'currency_code' => 'TRY', 'total_net' => 1000, 'total_tax' => 200, 'total_gross' => 1200, 'created_at' => now(), 'updated_at' => now()]);
        $this->arInvoice = DB::table('pms_ar_invoices')->insertGetId(['property_id' => $this->property, 'ar_account_id' => $this->account->id, 'invoice_id' => $invoice,
            'business_date' => '2026-12-01', 'document_date' => '2026-12-01', 'due_date' => '2026-12-31', 'amount' => 1200, 'open_amount' => 1200,
            'currency_code' => 'TRY', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function cash(): int
    {
        return (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
    }

    private function pay(array $extra = []): void
    {
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments", ['transaction_code_id' => $this->cash(), 'amount' => '1.150,00',
            'invoices' => [$this->arInvoice]] + $extra)->assertSessionHas('status');
    }

    public function test_account_rate_suggests_withholding_and_payment_closes_invoice(): void
    {
        $this->assertSame([5.0, 'net'], [(float) $this->account->withholding_rate, $this->account->withholding_basis]);
        $this->assertSame(1000.0, app(ArService::class)->withholdingBase($this->account->id, 'net'));
        $this->assertSame(200.0, app(ArService::class)->withholdingBase($this->account->id, 'tax'));
        $this->actingAs($this->user)->get("/accounts-receivable/{$this->account->id}")->assertOk()
            ->assertSee('value="50,00"', false)->assertDontSee('>'.ArService::WITHHOLDING_CODE.' Tax withholding<', false);

        $this->pay(['withholding_amount' => '50,00']);

        $this->assertSame(['paid', 0.0], [DB::table('pms_ar_invoices')->where('id', $this->arInvoice)->value('status'), (float) DB::table('pms_ar_invoices')->where('id', $this->arInvoice)->value('open_amount')]);
        $wh = DB::table('pms_tax_withholdings')->sole();
        $this->assertSame(['pending', 50.0, 1000.0, 5.0, 'net'], [$wh->status, (float) $wh->amount, (float) $wh->base_amount, (float) $wh->rate, $wh->basis]);
        $whPayment = DB::table('pms_ar_payments')->find($wh->ar_payment_id);
        $this->assertNull($whPayment->cashier_shift_id);   // kasaya girmez
        $this->assertSame(ArService::WITHHOLDING_CODE, DB::table('pms_transaction_codes')->where('id', $whPayment->transaction_code_id)->value('code'));
        $shift = app(CashierService::class)->shiftFor($this->property, $this->user);
        $this->assertNull(app(CashierService::class)->totals($shift)->firstWhere('code', ArService::WITHHOLDING_CODE));
        $this->assertSame(0.0, app(ArService::class)->balance($this->account->id));

        // Belge gelince
        $this->actingAs($this->user)->get("/accounts-receivable/{$this->account->id}")->assertSee('data-withholding="pending"', false);
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/withholdings/{$wh->id}/certificate", ['certificate_number' => 'SB-2026-77', 'certificate_date' => '15.12.2026'])
            ->assertSessionHas('status');
        $wh = DB::table('pms_tax_withholdings')->sole();
        $this->assertSame(['received', 'SB-2026-77', '2026-12-15', $this->user->id], [$wh->status, $wh->certificate_number, (string) $wh->certificate_date, (int) $wh->received_by]);
    }

    public function test_reversing_the_payment_cancels_the_withholding(): void
    {
        $this->pay(['withholding_amount' => '50', 'certificate_number' => 'SB-1', 'certificate_date' => '01.12.2026']);
        $wh = DB::table('pms_tax_withholdings')->sole();
        $this->assertSame(['received', '2026-12-01'], [$wh->status, (string) $wh->certificate_date]);

        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments/{$wh->cash_payment_id}/cancel")->assertSessionHas('status');

        $this->assertSame('cancelled', DB::table('pms_tax_withholdings')->value('status'));
        $this->assertTrue(DB::table('pms_ar_payments')->where('reversal_of_id', $wh->ar_payment_id)->exists());
        $this->assertSame(['open', 1200.0], [DB::table('pms_ar_invoices')->where('id', $this->arInvoice)->value('status'), (float) DB::table('pms_ar_invoices')->where('id', $this->arInvoice)->value('open_amount')]);
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/withholdings/{$wh->id}/certificate", ['certificate_number' => 'X'])
            ->assertSessionHas('error', __('pms.arwh.err_cancelled'));
    }

    public function test_validation(): void
    {
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments", ['transaction_code_id' => $this->cash(), 'amount' => '100', 'withholding_amount' => '-5'])
            ->assertSessionHasErrors('withholding_amount');
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments", ['transaction_code_id' => $this->cash(), 'amount' => '100', 'withholding_amount' => '5',
            'certificate_number' => 'A', 'certificate_date' => '31.02.2026'])->assertSessionHasErrors('certificate_date');
        $this->actingAs($this->user)->put("/accounts-receivable/{$this->account->id}", ['profile_id' => $this->account->profile_id, 'name' => 'Belediye', 'status' => 'active',
            'payment_terms_days' => 30, 'currency_code' => 'TRY', 'withholding_rate' => '150', 'withholding_basis' => 'net'])->assertSessionHasErrors('withholding_rate');
        $this->assertSame(0, DB::table('pms_ar_payments')->count());
    }

    /** HATA-83: 903 ile şehir carisine aktarılan folyo (fatura Logo'da, invoice_id boş) — esas folyonun net / KDV tutarlarından. */
    public function test_city_ledger_without_pms_invoice_uses_folio_net_and_tax(): void
    {
        DB::table('pms_ar_invoices')->where('id', $this->arInvoice)->delete();
        $r = Reservation::where('status', 'in_house')->firstOrFail();
        $folio = app(FolioService::class)->window($r, 2);
        $code = TransactionCode::where('property_id', $this->property)->where('code', '100')->firstOrFail();
        $charge = app(PostingService::class)->charge($folio, $code, 5000);
        $this->assertGreaterThan(0, (float) $charge->tax_amount);
        $cl = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('payment_kind', 'city_ledger')->value('id');
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 2, 'payment_code_id' => $cl, 'amount' => '5.000,00',
            'ar_account_id' => $this->account->id])->assertSessionHas('status');
        $ar = DB::table('pms_ar_invoices')->where('ar_account_id', $this->account->id)->sole();
        $this->assertNull($ar->invoice_id);
        $this->assertSame((int) $folio->id, (int) $ar->folio_id);

        $svc = app(ArService::class);
        $this->assertSame(round((float) $charge->net_amount, 2), $svc->withholdingBase($this->account->id, 'net'));
        $this->assertSame(round((float) $charge->tax_amount, 2), $svc->withholdingBase($this->account->id, 'tax'));
        $this->assertSame(5000.0, $svc->withholdingBase($this->account->id, 'gross'));
        $this->assertSame(round((float) $charge->net_amount * 0.05, 2), $svc->withholdingSuggestion($this->account));
        $this->assertSame(round((float) $charge->tax_amount * 0.05, 2), $svc->withholdingSuggestion((object) (['withholding_basis' => 'tax'] + (array) $this->account)));
    }

    /** HATA-84: yalnız stopaj (906) satırı çevrilince ters kayıt aslı gibi vardiyasız; nakit tahsilatın tersi vardiyada. */
    public function test_reversing_only_the_withholding_line_stays_off_the_cashier_shift(): void
    {
        $this->pay(['withholding_amount' => '50']);
        $wh = DB::table('pms_tax_withholdings')->sole();
        $this->assertNull(DB::table('pms_ar_payments')->where('id', $wh->ar_payment_id)->value('cashier_shift_id'));
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments/{$wh->ar_payment_id}/cancel")->assertSessionHas('status');
        $rev = DB::table('pms_ar_payments')->where('reversal_of_id', $wh->ar_payment_id)->sole();
        $this->assertNull($rev->cashier_shift_id);
        $this->assertSame(-50.0, (float) $rev->amount);
        $this->assertSame('cancelled', DB::table('pms_tax_withholdings')->value('status'));

        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments/{$wh->cash_payment_id}/cancel")->assertSessionHas('status');
        $this->assertNotNull(DB::table('pms_ar_payments')->where('reversal_of_id', $wh->cash_payment_id)->value('cashier_shift_id'));
    }

    /** HATA-85: hediye çeki (voucher) ödeme türü cari tahsilat listesinde yok ve sunucu da reddeder. */
    public function test_voucher_payment_code_is_not_an_ar_payment(): void
    {
        $cash = (array) DB::table('pms_transaction_codes')->find($this->cash());
        $id = DB::table('pms_transaction_codes')->insertGetId(['code' => '930', 'name' => 'Hediye çeki', 'payment_kind' => 'voucher'] + array_diff_key($cash, ['id' => 1, 'code' => 1, 'name' => 1, 'payment_kind' => 1]));
        $voucher = DB::table('pms_transaction_codes')->find($id);
        $html = $this->actingAs($this->user)->get("/accounts-receivable/{$this->account->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('value="'.$voucher->id.'"', $html);
        $this->assertStringContainsString('value="'.$this->cash().'"', $html);
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments", ['transaction_code_id' => $voucher->id, 'amount' => '100',
            'invoices' => [$this->arInvoice]])->assertSessionHasErrors('transaction_code_id');
        $this->assertSame(0, DB::table('pms_ar_payments')->where('ar_account_id', $this->account->id)->count());
    }

    /** 905 güvence depozitosundan mahsup (payment_kind boş olsa da kodla) cari tahsilat listesinde yok, sunucu reddeder. */
    public function test_security_deposit_applied_code_is_not_an_ar_payment(): void
    {
        $cash = (array) DB::table('pms_transaction_codes')->find($this->cash());
        DB::table('pms_transaction_codes')->where('property_id', $cash['property_id'])->where('code', '905')->delete();
        $id = DB::table('pms_transaction_codes')->insertGetId(['code' => '905', 'name' => 'Security deposit', 'payment_kind' => null] + array_diff_key($cash, ['id' => 1, 'code' => 1, 'name' => 1, 'payment_kind' => 1]));
        $html = $this->actingAs($this->user)->get("/accounts-receivable/{$this->account->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('value="'.$id.'"', $html);
        $this->actingAs($this->user)->post("/accounts-receivable/{$this->account->id}/payments", ['transaction_code_id' => $id, 'amount' => '100',
            'invoices' => [$this->arInvoice]])->assertSessionHasErrors('transaction_code_id');
        $this->assertSame(0, DB::table('pms_ar_payments')->where('ar_account_id', $this->account->id)->count());
    }
}
