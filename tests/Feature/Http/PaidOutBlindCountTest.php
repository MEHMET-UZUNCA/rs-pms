<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 küçükleri: paid-out dövizde (nakit kuru), paid-out makbuzu (petty cash receipt), kör kasa kapanışı (varsayılan kapalı). */
class PaidOutBlindCountTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'KASA', 'name' => 'Kasa Bir', 'email' => 'kasa@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '800')->update(['manual_post_allowed' => true, 'disabled_in_billing' => false, 'is_active' => true]);
    }

    private function postLine(array $data)
    {
        return $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1] + $data);
    }

    public function test_foreign_paid_out_with_receipt_and_cash_line(): void
    {
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-paid-out-currency', false);
        // Döviz yalnız paid-out kodunda
        $this->postLine(['code' => '510', 'amount' => '10', 'currency_code' => 'EUR'])->assertSessionHasErrors('currency_code');

        // 50 EUR nakit kuru 39 → 1.950 TL folyoya borç; makbuz bağlantısı (petty cash receipt varsayılan açık)
        $this->postLine(['code' => '800', 'amount' => '50', 'currency_code' => 'EUR'])->assertSessionHas('status')->assertSessionHas('paid_out_receipt');
        $p = DB::table('pms_postings')->where('foreign_currency', 'EUR')->sole();
        $this->assertSame([1950.0, 50.0, 39.0], [(float) $p->amount, (float) $p->foreign_amount, (float) $p->exchange_rate]);
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}")->assertSee('data-paid-out-link', false);
        $this->actingAs($this->user)->get("/folios/postings/{$p->id}/receipt")->assertOk()->assertSee('data-paid-out-receipt', false)
            ->assertSee('50,00 EUR')->assertSee('1.950,00 TRY')->assertSee('39,0000');

        // Kasada o dövizin nakit satırından düşer
        $shift = DB::table('pms_cashier_shifts')->sole();
        $totals = app(CashierService::class)->totals($shift)->keyBy(fn ($t) => $t->code.'|'.$t->currency_code);
        $this->assertSame(-50.0, $totals['900|EUR']->system_amount);

        // Paid-out olmayan kaydın makbuzu yok; ayar kapalıysa makbuz bağlantısı gelmez
        $other = DB::table('pms_postings')->where('folio_id', $p->folio_id)->where('id', '<>', $p->id)->value('id');
        $this->actingAs($this->user)->get("/folios/postings/{$other}/receipt")->assertNotFound();
        GlobalSettings::save($this->property, 'billing', ['petty_cash_receipt' => false], null);
        $this->postLine(['code' => '800', 'amount' => '10'])->assertSessionHas('status')->assertSessionMissing('paid_out_receipt');
    }

    public function test_blind_cashier_closing_hides_system_amounts_and_requires_cash_count(): void
    {
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code('900'), 'amount' => '1000'])->assertSessionHas('status');
        // Varsayılan kapalı: sistem tutarı görünür
        $this->assertFalse((bool) GlobalSettings::value($this->property, 'billing', 'blind_cashier_closing'));
        $this->actingAs($this->user)->get('/cashier')->assertOk()->assertSee('data-system=', false)->assertDontSee('data-blind-count', false);

        GlobalSettings::save($this->property, 'billing', ['blind_cashier_closing' => true], null);
        $html = $this->actingAs($this->user)->get('/cashier')->assertOk()->assertSee('data-blind-count', false)->getContent();
        $this->assertStringNotContainsString('data-system=', $html);
        $this->assertStringNotContainsString('1.000,00', $html);
        $shift = DB::table('pms_cashier_shifts')->sole();
        $this->actingAs($this->user)->get("/cashier/shifts/{$shift->id}")->assertForbidden();   // açık vardiyanın önizlemesi yok

        $key = $this->code('900').'|TRY';
        $this->actingAs($this->user)->post('/cashier/close', ['counted' => [$key => '']])->assertSessionHasErrors('counted.'.$key);
        // ret iletisi ekranda görünür (low a)
        $this->actingAs($this->user)->from('/cashier')->followingRedirects()->post('/cashier/close', ['counted' => [$key => '']])->assertOk()
            ->assertSee('data-close-errors', false)->assertSee(__('pms.cashier.blind_required', ['code' => '900', 'currency' => 'TRY']));
        $this->actingAs($this->user)->post('/cashier/close', ['counted' => [$key => '990']])->assertRedirect("/cashier/shifts/{$shift->id}");
        $this->assertSame(-10.0, (float) DB::table('pms_cashier_shift_totals')->where('shift_id', $shift->id)->value('difference'));
        $this->actingAs($this->user)->get("/cashier/shifts/{$shift->id}")->assertOk();   // kapanıştan sonra rapor

        // Son vardiyalar: fark döviz döviz gösterilir, dövizler toplanmaz (low b)
        DB::table('pms_cashier_shift_totals')->insert(['shift_id' => $shift->id, 'transaction_code_id' => $this->code('900'), 'currency_code' => 'EUR',
            'system_amount' => 50, 'counted_amount' => 55, 'difference' => 5]);
        $this->actingAs($this->user)->get('/cashier')->assertOk()->assertSee('5,00 EUR · -10,00 TRY')->assertDontSee('>15,00<', false);
    }
}
