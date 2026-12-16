<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** QA (tester): batch 2 edge cases — cash transfer left in limbo, max exchange amount. */
class CashMovementScenarioTest extends DomainTestCase
{
    private User $a;

    private User $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->a = $this->user('KASA1', 'FOA');
        $this->b = $this->user('KASA2', 'FOA');
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => $bd, 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'exchange_fee_pct' => 1, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function shiftId(User $u): int
    {
        return (int) DB::table('pms_cashier_shifts as s')->join('pms_cashiers as c', 'c.id', '=', 's.cashier_id')->where('c.user_id', $u->id)->where('s.status', 'open')->value('s.id');
    }

    /** Money must never disappear: a pending transfer has to be either received (into some shift) or returnable to the sender. */
    public function test_receiver_closing_shift_does_not_strand_pending_transfer(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1000']);
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '100']);
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300', 'to_shift_id' => $this->shiftId($this->b)]);
        $t = DB::table('pms_cash_transfers')->where('kind', 'transfer')->sole();

        // A closes the shift (300 already deducted), then B closes without receiving
        $this->actingAs($this->a)->post('/cashier/close', ['counted' => []]);
        $this->actingAs($this->b)->post('/cashier/close', ['counted' => []]);
        $bClosed = DB::table('pms_cashier_shifts')->where('id', $t->to_shift_id)->value('status') === 'closed';

        if ($bClosed) {
            // B's close was accepted: B must still be able to receive into a new shift, or A must get the money back
            $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1']);
            $this->actingAs($this->b)->post("/cashier/transfers/{$t->id}/receive");
            $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1']);
            $this->actingAs($this->a)->post("/cashier/transfers/{$t->id}/cancel");
            $this->assertNotSame('requested', DB::table('pms_cash_transfers')->where('id', $t->id)->value('status'),
                '300 TRY are deducted from A, B closed without receiving, and now neither B (new shift) can receive nor A can cancel — the money is gone from every drawer');
        } else {
            $this->assertTrue(true);   // the close was refused while a transfer was pending: acceptable
        }
    }

    private function system(int $shiftId, string $currency = 'TRY'): float
    {
        $shift = DB::table('pms_cashier_shifts')->where('id', $shiftId)->first();

        return (float) app(\App\Domain\Cashiering\Services\CashierService::class)->totals($shift)->where('currency_code', $currency)->sum('system_amount');
    }

    /** HATA-22 (1): alıcı teslim almadan vardiyasını kapatamaz (TR / EN ileti). */
    public function test_close_refused_while_transfer_pending(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1000']);
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '100']);
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300', 'to_shift_id' => $this->shiftId($this->b)]);
        $this->actingAs($this->b)->post('/cashier/close', ['counted' => []])->assertSessionHas('error', 'There are 1 cash transfers not received yet; receive them before closing the shift.');
        $this->assertSame('open', DB::table('pms_cashier_shifts')->where('id', $this->shiftId($this->b))->value('status'));
        app()->setLocale('tr');
        $this->assertSame('Teslim alınmamış 1 kasa devri var; vardiyayı kapatmadan önce teslim alın.', __('pms.cash.err_pending_close', ['count' => 1]));
    }

    /** HATA-22 (2): devir alıcının o an açık vardiyasına girer (eski kayıt: alıcının vardiyası kapanmış). */
    public function test_receive_goes_into_current_open_shift(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1000']);
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '100']);
        $old = $this->shiftId($this->b);
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300', 'to_shift_id' => $old]);
        DB::table('pms_cashier_shifts')->where('id', $old)->update(['status' => 'closed']);   // düzeltmeden önce kapanmış vardiya
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1']);
        $new = $this->shiftId($this->b);
        $this->assertNotSame($old, $new);
        $t = DB::table('pms_cash_transfers')->where('kind', 'transfer')->sole();
        $this->actingAs($this->b)->get('/cashier')->assertSee('data-incoming-transfers', false);
        $this->actingAs($this->b)->post("/cashier/transfers/{$t->id}/receive")->assertSessionHas('status');
        $this->assertSame([$new, 'received'], [(int) DB::table('pms_cash_transfers')->where('id', $t->id)->value('to_shift_id'), DB::table('pms_cash_transfers')->where('id', $t->id)->value('status')]);
        $this->assertEqualsWithDelta(301.0, $this->system($new), 0.01);
    }

    /** HATA-22 (3): gönderenin vardiyası kapandıktan sonra geri alma — para gönderenin yeni vardiyasına; açık vardiya yoksa açınca teslim alır; amir de geri alabilir. */
    public function test_take_back_after_sender_closed(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1000']);
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '100']);
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300', 'to_shift_id' => $this->shiftId($this->b)]);
        $aOld = $this->shiftId($this->a);
        $this->actingAs($this->a)->post('/cashier/close', ['counted' => []])->assertSessionMissing('error');
        $t = DB::table('pms_cash_transfers')->where('kind', 'transfer')->sole();

        // A'nın açık vardiyası yok: amir geri alır → iade bekler
        $sup = $this->user('AMIR', 'FOM');
        $this->actingAs($sup)->get('/cashier')->assertSee('data-outstanding-transfers', false);
        $this->actingAs($this->b)->post("/cashier/transfers/{$t->id}/cancel")->assertSessionHas('error');   // alıcı geri alamaz
        $this->actingAs($sup)->post("/cashier/transfers/{$t->id}/cancel")->assertSessionHas('status');
        $this->assertSame(['returned', null], [DB::table('pms_cash_transfers')->where('id', $t->id)->value('status'), DB::table('pms_cash_transfers')->where('id', $t->id)->value('return_shift_id')]);
        $this->assertEqualsWithDelta(700.0, (float) DB::table('pms_cashier_shift_totals')->where('shift_id', $aOld)->sum('system_amount'), 0.01, 'kapanmış vardiyanın kaydı değişmez');

        // B artık kapatabilir; A yeni vardiyada iadeyi teslim alır
        $this->actingAs($this->b)->post('/cashier/close', ['counted' => []])->assertSessionMissing('error');
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1']);
        $aNew = $this->shiftId($this->a);
        $this->actingAs($this->a)->post('/cashier/close', ['counted' => []])->assertSessionHas('error');   // iade bekliyor
        $this->actingAs($this->a)->post("/cashier/transfers/{$t->id}/receive")->assertSessionHas('status');
        $this->assertSame($aNew, (int) DB::table('pms_cash_transfers')->where('id', $t->id)->value('return_shift_id'));
        $this->assertEqualsWithDelta(301.0, $this->system($aNew), 0.01);
    }

    /** HATA-23: bozdurma üst sınırı yok (SORU-3 bekliyor); HATA-24: makbuz başlığı Türkçe büyük harf. */
    public function test_exchange_without_max_and_turkish_title(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '1000']);
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '100000'])->assertSessionHas('status');
        $x = DB::table('pms_currency_exchanges')->sole();
        $this->assertSame('DÖVİZ ALIM MAKBUZU', \App\Support\Text::upper('Döviz alım makbuzu', 'tr'));
        $this->assertSame('CURRENCY EXCHANGE', \App\Support\Text::upper('Currency exchange', 'en'));
        $this->actingAs($this->a)->get("/cashier/exchange/{$x->id}/receipt")->assertOk()->assertSee('CURRENCY EXCHANGE RECEIPT');
    }
}
