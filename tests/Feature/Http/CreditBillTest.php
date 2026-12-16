<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Faturalı kayıt kilidi (HATA-18) ve Credit Bill / iade faturası (EKSIK-19) — Suite8 davranışı. */
class CreditBillTest extends DomainTestCase
{
    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // 1102, içeride, 13.450
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_invoiced_posting_is_locked_until_credit_bill_frees_it(): void
    {
        $fom = $this->user('AMIR', 'FOM');
        $foa = $this->user('KASA', 'FOA');
        $folio = DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->first();
        $charge = DB::table('pms_postings')->where('folio_id', $folio->id)->where('amount', '>', 0)->whereNull('reversed_by_id')->orderBy('id')->first();
        $this->actingAs($foa)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Yılmaz Ltd.'])->assertRedirect();
        $invoice = DB::table('pms_invoices')->sole();

        // HATA-18: faturalı kayıt düzeltilemez, aktarılamaz
        $this->actingAs($fom)->post("/folios/postings/{$charge->id}/correct")->assertSessionHas('error', 'An invoiced posting cannot be changed; cancel the invoice first (Credit Bill).');
        $this->actingAs($fom)->post("/folios/postings/{$charge->id}/transfer", ['window' => 2])->assertSessionHas('error');
        $this->assertNull(DB::table('pms_postings')->where('id', $charge->id)->value('reversed_by_id'));

        // Yetki: ön büro kasiyeri iptal edemez, düğme görünmez
        $this->actingAs($foa)->get("/invoices/{$invoice->id}")->assertOk()->assertDontSee('data-credit-bill', false);
        $this->actingAs($foa)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $this->reason()])->assertForbidden();

        // Credit Bill
        $this->actingAs($fom)->get("/invoices/{$invoice->id}")->assertSee('data-credit-bill', false);
        // Neden zorunlu (SORU-9): nedensiz ya da başka kategoriden neden reddedilir
        $this->actingAs($fom)->post("/invoices/{$invoice->id}/credit")->assertSessionHasErrors('reason_code_id');
        $other = DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'XX', 'name' => 'X', 'is_active' => true]);
        $this->actingAs($fom)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $other])->assertSessionHasErrors('reason_code_id');
        $this->assertSame('issued', DB::table('pms_invoices')->where('id', $invoice->id)->value('status'));
        $this->actingAs($fom)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $this->reason()])->assertRedirect()->assertSessionHas('status', 'Invoice 000001 cancelled with a credit note.');
        $credit = DB::table('pms_invoices')->where('type', 'credit_note')->sole();
        $this->assertSame([(int) $invoice->id, -13450.0, 'IF000001'], [(int) $credit->credit_note_for_id, (float) $credit->total_gross, $credit->invoice_number]);
        $this->assertSame('cancelled', DB::table('pms_invoices')->where('id', $invoice->id)->value('status'));
        $this->assertEqualsWithDelta(-13450.0, (float) DB::table('pms_invoice_lines')->where('invoice_id', $credit->id)->sum('gross_amount'), 0.01);
        $this->assertSame(0, DB::table('pms_postings')->whereNotNull('invoice_id')->count(), 'kayıtlar serbest kalır');
        $this->actingAs($fom)->get("/invoices/{$credit->id}")->assertOk()->assertSee('CREDIT NOTE')->assertSee('Cancels invoice')->assertSee('-13.450,00')->assertDontSee('data-credit-bill', false)->assertDontSee('data-balance-due', false)
            ->assertSee('data-credit-reason-shown', false)->assertSee('Wrong invoice');
        $this->assertSame($this->reason(), (int) DB::table('pms_invoices')->where('id', $invoice->id)->value('cancel_reason_code_id'));
        $this->actingAs($fom)->get("/invoices/{$invoice->id}")->assertSee('Wrong invoice')->assertSee('CANCELLED')->assertSee('Cancelled by credit note');
        $this->actingAs($fom)->get("/folios/reservations/{$this->res->id}")->assertSee('Credit note IF000001');

        // İkinci kez iptal edilemez; kayıt artık düzeltilebilir ve yeniden faturalanabilir
        $this->actingAs($fom)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $this->reason()])->assertSessionHas('error', 'Only an issued invoice can be cancelled.');
        $this->actingAs($fom)->post("/folios/postings/{$charge->id}/correct")->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertNotNull(DB::table('pms_postings')->where('id', $charge->id)->value('reversed_by_id'));
        $this->actingAs($foa)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Yılmaz Ltd.'])->assertRedirect();
        $this->assertSame('000002', DB::table('pms_invoices')->where('type', 'invoice')->where('status', 'issued')->value('invoice_number'));
    }

    public function test_credit_bill_refused_for_ar_invoice_and_turkish_messages(): void
    {
        $fom = $this->user('AMIR', 'FOM');
        $folio = DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->first();
        $this->actingAs($fom)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Yılmaz Ltd.'])->assertRedirect();
        $invoice = DB::table('pms_invoices')->sole();
        $ar = DB::table('pms_ar_accounts')->insertGetId(['property_id' => $this->property, 'account_number' => 'AR1', 'name' => 'Yılmaz Ltd.', 'currency_code' => 'TRY',
            'profile_id' => $this->res->profile_id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_ar_invoices')->insert(['property_id' => $this->property, 'ar_account_id' => $ar, 'invoice_id' => $invoice->id, 'folio_id' => $folio->id,
            'business_date' => $invoice->business_date, 'document_date' => $invoice->business_date, 'due_date' => $invoice->business_date,
            'amount' => 13450, 'open_amount' => 13450, 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($fom)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $this->reason()])->assertSessionHas('error', 'This invoice is in accounts receivable; take it back from A/R first.');
        $this->assertSame('issued', DB::table('pms_invoices')->where('id', $invoice->id)->value('status'));
        $this->assertSame(1, DB::table('pms_invoices')->count());
        app()->setLocale('tr');
        $this->assertSame('Faturalı kayıt değiştirilemez; önce faturayı iptal edin (Credit Bill).', __('pms.err.invoiced'));
        $this->assertSame('Bu fatura cari hesaba aktarılmış; önce cari hesaptan geri alın.', __('pms.invoice.err_credit_ar'));
    }

    /** Credit Bill nedeni (tesiste ModuleDefaultsSeeder / göç açar; test veritabanında yoksa açılır). */
    private function reason(): int
    {
        $id = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'credit_bill')->where('code', 'ERR')->value('id');

        return (int) ($id ?? DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'credit_bill', 'code' => 'ERR',
            'name' => 'Hatalı fatura / Wrong invoice', 'is_active' => true]));
    }

    /** HATA-34: sayfayı açmak (ya da iade sonrası yönlendirme) yazdırma sayılmaz; yalnız gerçek yazdırma. */
    public function test_print_count_only_increases_on_print(): void
    {
        $fom = $this->user('AMIR', 'FOM');
        $folio = DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->first();
        $this->actingAs($fom)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Yılmaz Ltd.'])->assertRedirect();
        $invoice = DB::table('pms_invoices')->sole();
        $this->actingAs($fom)->get("/invoices/{$invoice->id}")->assertOk()->assertSee('afterprint', false);
        $this->actingAs($fom)->get("/invoices/{$invoice->id}")->assertOk();
        $this->assertSame(0, (int) DB::table('pms_invoices')->where('id', $invoice->id)->value('print_count'));
        $this->actingAs($fom)->postJson("/invoices/{$invoice->id}/printed")->assertOk()->assertJson(['print_count' => 1]);
    }
}
