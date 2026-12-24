<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class BillingScreenTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'KASA', 'name' => 'Kasa', 'email' => 'kasa@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // 1102, içeride, 13.450
    }

    private function balance(int $window = 1): float
    {
        return (float) DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', $window)->value('balance');
    }

    public function test_billing_shows_windows_postings_and_balance(): void
    {
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}")->assertOk()
            ->assertSee('Billing — Yılmaz, Ahmet')->assertSee('Window 1')->assertSee('Window 8')->assertSee('data-hotkey="alt+8"', false)
            ->assertSee('Cafe Rocks (örnek)')->assertSee('13.450,00')->assertSee('Check Out');
        $this->actingAs($this->user)->get('/reservations')->assertSee(route('billing.reservation', $this->res), false);
    }

    public function test_manual_posting_with_quantity_and_tax_then_payment(): void
    {
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => '116', 'quantity' => '2', 'description' => 'Ütü'])
            ->assertSessionHas('status');
        $p = DB::table('pms_postings')->where('description', 'Ütü')->first();
        $this->assertSame([232.0, 32.0, 2.0], [(float) $p->amount, (float) $p->tax_amount, (float) $p->quantity]);   // 510 Laundry %16
        $this->assertSame((int) $this->user->id, (int) $p->posted_by);
        $this->assertSame(13450.0 + 232, $this->balance());

        $visa = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '910')->value('id');
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $visa, 'amount' => '682'])->assertSessionHas('status');
        $this->assertSame(13000.0, $this->balance());
    }

    public function test_posting_rules(): void
    {
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'code' => '9999', 'amount' => '10'])->assertSessionHasErrors('code');
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'code' => '900', 'amount' => '10'])->assertSessionHasErrors('code');   // ödeme kodu
        DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '510')->update(['manual_post_allowed' => false]);
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'code' => '510', 'amount' => '10'])
            ->assertSessionHasErrors(['code' => 'Department code 510 is not allowed for manual posting.']);
    }

    /** Sıfır tutar: "not_in:0" metin karşılaştırdığı için "0.00" geçiyor ve 0 tutarlı kayıt yazılıyordu; ödeme, borç (paid-out dahil) ve bölme reddedilir. */
    public function test_zero_amounts_are_rejected_and_nothing_is_posted(): void
    {
        $this->app->setLocale('tr');
        $count = DB::table('pms_postings')->count();
        $visa = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '910')->value('id');
        foreach (['0', '0.00', '-0', '0,00', '0.004'] as $zero) {
            $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $visa, 'amount' => $zero])
                ->assertSessionHasErrors(['amount' => 'Tutar sıfır olamaz.']);
            $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => $zero])
                ->assertSessionHasErrors('amount');
        }
        // birim fiyat × adet kuruşa yuvarlanınca 0
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => '0.01', 'quantity' => '0.4'])
            ->assertSessionHasErrors('amount');
        $paidOut = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'paid_out')->value('code');
        $this->assertNotNull($paidOut);
        DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', $paidOut)->update(['manual_post_allowed' => true, 'disabled_in_billing' => false]);
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => $paidOut, 'amount' => '0.00'])
            ->assertSessionHasErrors('amount');
        $this->assertSame($count, DB::table('pms_postings')->count());
        $this->assertSame(13450.0, $this->balance());

        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => '10', 'description' => 'Bölünecek'])
            ->assertSessionHas('status');
        $p = DB::table('pms_postings')->where('description', 'Bölünecek')->value('id');
        $this->actingAs($this->user)->post("/folios/postings/{$p}/split", ['split_mode' => 'amount', 'split_value' => '0,00'])->assertSessionHasErrors('split_value');
    }

    /** HATA-135: folyo ekranı doğrulama iletisini gösterir; girilen değer gönderilen formda kalır, imleç hatalı alanda (Suite8 ileti kutusu). */
    public function test_validation_message_is_rendered_and_input_kept(): void
    {
        $page = "/folios/reservations/{$this->res->id}";
        $visa = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '910')->value('id');
        $html = $this->actingAs($this->user)->from($page)->followingRedirects()
            ->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $visa, 'amount' => '0,00', '_form' => 'payment'])
            ->assertOk()->assertSee('data-validation-errors', false)->assertSee(__('pms.billing.err_zero_amount', ['attribute' => __('pms.billing.amount')]))->getContent();
        $doc = new \DOMDocument;
        @$doc->loadHTML($html);
        $xp = new \DOMXPath($doc);
        $pay = $xp->query('//form[contains(@action, "/folios/payments")]//input[@name="amount"]')->item(0);
        $this->assertSame('0.00', $pay->getAttribute('value'));   // girilen tutar (normalize) kalır, bakiye ile ezilmez
        $this->assertTrue($pay->hasAttribute('autofocus'));
        $this->assertStringContainsString('input-error', $pay->getAttribute('class'));
        $this->assertSame((string) $visa, $xp->query('//select[@name="payment_code_id"]/option[@selected]')->item(0)?->getAttribute('value'));
        $charge = $xp->query('//form[contains(@action, "/folios/postings")]//input[@name="amount"]')->item(0);
        $this->assertSame('', $charge->getAttribute('value'));   // öteki formun alanı boş, işaretsiz
        $this->assertStringNotContainsString('input-error', $charge->getAttribute('class'));

        // borç: sayısal olmayan tutar ve bilinmeyen kod da iletiyle döner
        $this->actingAs($this->user)->from($page)->followingRedirects()
            ->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => 'abc', '_form' => 'charge'])
            ->assertOk()->assertSee('data-validation-errors', false)->assertSee('value="abc"', false);
        $this->actingAs($this->user)->from($page)->followingRedirects()
            ->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '9999', 'amount' => '10', '_form' => 'charge'])
            ->assertOk()->assertSee(__('pms.billing.unknown_code', ['code' => '9999']))->assertSee('value="9999"', false);
    }

    public function test_correction_and_transfer_to_other_window(): void
    {
        $cafe = DB::table('pms_postings')->where('folio_id', DB::table('pms_folios')->where('reservation_id', $this->res->id)->value('id'))
            ->where('description', 'Cafe Rocks (örnek)')->first();

        $this->actingAs($this->user)->post("/folios/postings/{$cafe->id}/transfer", ['window' => 2])->assertSessionHas('status', 'Posting transferred to window 2.');
        $this->assertSame(13450.0 - 850, $this->balance(1));
        $this->assertSame(850.0, $this->balance(2));
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}?window=2")->assertSee('Cafe Rocks (örnek)')->assertSee('850,00');

        $moved = DB::table('pms_postings')->where('transfer_from_id', $cafe->id)->value('id');
        // bj: iletide numaranın ne olduğu yazar
        $this->post("/folios/postings/{$moved}/transfer", ['target_type' => 'account', 'target' => 'FA-DEMO-1'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('transferred to account no. FA-DEMO-1', session('status'));
        $back = DB::table('pms_postings')->where('transfer_from_id', $moved)->value('id');
        $this->post("/folios/postings/{$back}/transfer", ['target_type' => 'confirmation', 'target' => $this->res->confirmation_number])->assertSessionHasNoErrors();
        $this->assertStringContainsString('transferred to folio no. '.DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->value('folio_number'), session('status'));
        $last = DB::table('pms_postings')->where('transfer_from_id', $back)->value('id');
        $this->post("/folios/postings/{$last}/transfer", ['window' => 2]);
        $moved = DB::table('pms_postings')->where('transfer_from_id', $last)->value('id');
        $this->actingAs($this->user)->post("/folios/postings/{$moved}/correct", ['note' => 'Yanlış oda'])->assertSessionHas('status');
        $this->assertSame(0.0, $this->balance(2));
        $this->actingAs($this->user)->post("/folios/postings/{$moved}/correct")->assertSessionHas('error');   // ikinci kez olmaz

        // Düzeltmeler varsayılan olarak gizli, istenirse görünür
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}?window=2")->assertSee('No postings in this window.');
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}?window=2&corrections=1")->assertSee('(reversed)');
    }

    public function test_check_out_requires_zero_balance(): void
    {
        $this->actingAs($this->user)->post("/folios/reservations/{$this->res->id}/check-out")->assertSessionHas('error');
        $cash = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $this->res->id, 'payment_code_id' => $cash, 'amount' => '13450']);
        $this->actingAs($this->user)->post("/folios/reservations/{$this->res->id}/check-out")->assertRedirect(route('reservations.navigator', ['f' => 'departed']));
        $this->assertSame('checked_out', $this->res->fresh()->status);
        $this->assertSame('dirty', DB::table('pms_rooms')->where('number', '1102')->value('hk_status'));
    }

    public function test_financial_account_billing_and_permissions(): void
    {
        $fa = DB::table('pms_folios')->where('folio_number', 'FA-DEMO-1')->value('id');
        $this->actingAs($this->user)->get("/folios/account/{$fa}")->assertOk()->assertSee('FA-DEMO-1')->assertSee('Otopark (örnek)');
        $this->actingAs($this->user)->post('/folios/postings', ['folio_id' => $fa, 'code' => '630', 'amount' => '150'])->assertSessionHas('status');
        $this->assertSame(450.0, (float) DB::table('pms_folios')->where('id', $fa)->value('balance'));

        $viewer = User::create(['username' => 'GOR', 'name' => 'G', 'email' => 'g@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $role = DB::table('pms_roles')->insertGetId(['code' => 'billing_view', 'name' => 'Folyo görüntüleme']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'cashiering.billing')->value('id')]);
        DB::table('pms_user_properties')->insert(['user_id' => $viewer->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->actingAs($viewer)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertDontSee('data-hotkey="alt+p"', false);
        $this->actingAs($viewer)->post('/folios/postings', ['reservation_id' => $this->res->id, 'code' => '510', 'amount' => '10'])->assertForbidden();
    }
}
