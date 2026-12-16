<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Parti 2: döviz bozdurma ve kasa devri (docs/19-kasa-hareketleri.md) — kasa kapanışına bağlı.
 */
class CashMovementTest extends DomainTestCase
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

    private function cash(): int
    {
        return (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
    }

    /** Vardiyanın kasa satırları: "kod döviz" => sistem tutarı */
    private function drawer(User $u): array
    {
        $shift = DB::table('pms_cashier_shifts as s')->join('pms_cashiers as c', 'c.id', '=', 's.cashier_id')->where('c.user_id', $u->id)
            ->where('s.status', 'open')->first(['s.*']);

        return $shift ? app(\App\Domain\Cashiering\Services\CashierService::class)->totals($shift)
            ->mapWithKeys(fn ($t) => [$t->code.' '.$t->currency_code => $t->system_amount])->all() : [];
    }

    private function shiftId(User $u): int
    {
        return (int) DB::table('pms_cashier_shifts as s')->join('pms_cashiers as c', 'c.id', '=', 's.cashier_id')->where('c.user_id', $u->id)->where('s.status', 'open')->value('s.id');
    }

    public function test_currency_exchange_uses_cash_rate_fee_and_enters_cashier_closing(): void
    {
        $this->actingAs($this->a)->get('/cashier')->assertOk()->assertSee('data-exchange-form', false)->assertSee('EUR 39,0000');
        $postings = DB::table('pms_postings')->count();

        // 100 EUR × Cash Rate 39 = 3.900; komisyon %1 = 39 → misafire 3.861 TL
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '100'])->assertSessionHas('status')->assertSessionHas('receipt');
        $x = DB::table('pms_currency_exchanges')->sole();
        $this->assertSame(['buy', 100.0, 39.0, 39.0, 3861.0, 'EX'.str_pad((string) $x->id, 6, '0', STR_PAD_LEFT)],
            [$x->direction, (float) $x->foreign_amount, (float) $x->exchange_rate, (float) $x->fee_amount, (float) $x->local_amount, $x->document_no]);
        $this->assertSame(['900 EUR' => 100.0, '900 TRY' => -3861.0], $this->drawer($this->a));
        $this->assertSame($postings, DB::table('pms_postings')->count());   // folyoya yazılmaz

        $this->actingAs($this->a)->get("/cashier/exchange/{$x->id}/receipt")->assertOk()->assertSee('3.861,00')->assertSee('39,0000');

        // Döviz olarak "1.000" (bin) — tutar girişi tek kural
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '1.000'])->assertSessionHas('status');
        $this->assertSame(1100.0, $this->drawer($this->a)['900 EUR']);

        // Kapanış: sayılan tutar girilmezse sistem tutarı; satırlar kapanış kaydına yazılır
        $shift = $this->shiftId($this->a);
        $this->actingAs($this->a)->post('/cashier/close', ['counted' => [$this->cash().'|EUR' => '1100', $this->cash().'|TRY' => '-42470']])->assertRedirect("/cashier/shifts/{$shift}");
        $rows = DB::table('pms_cashier_shift_totals')->where('shift_id', $shift)->get()->keyBy('currency_code');
        $this->assertSame([1100.0, 0.0], [(float) $rows['EUR']->system_amount, (float) $rows['EUR']->difference]);
        $this->assertSame([-42471.0, 1.0], [(float) $rows['TRY']->system_amount, (float) $rows['TRY']->difference]);   // 3.861 + 38.610
        $this->actingAs($this->a)->get("/cashier/shifts/{$shift}")->assertOk()->assertSee('data-shift-movements', false);

        // Kur yoksa ya da TL bozdurulamaz
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'GBP', 'foreign_amount' => '10'])->assertSessionHas('error');
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'TRY', 'foreign_amount' => '10'])->assertSessionHasErrors('currency');
        $this->assertSame(2, DB::table('pms_currency_exchanges')->count());

        // SORU-3 / HATA-76: otel döviz satmaz — satış isteği doğrulama hatası alır, kayıt yazılmaz; "buy" ya da boş yön alış; ekranda satış seçeneği yok
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '10', 'direction' => 'sell'])->assertSessionHasErrors('direction');
        $this->assertSame(2, DB::table('pms_currency_exchanges')->count());
        $this->actingAs($this->a)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '10', 'direction' => 'buy'])->assertSessionHas('status');
        $this->assertSame(['buy'], DB::table('pms_currency_exchanges')->distinct()->pluck('direction')->all());
        $this->assertSame(10.0, $this->drawer($this->a)['900 EUR']);   // yeni vardiya: alış olarak +10
        $this->actingAs($this->a)->get('/cashier')->assertDontSee('name="direction"', false);
    }

    public function test_drop_float_and_transfer_between_cashiers(): void
    {
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '2.000'])->assertSessionHas('status');
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'drop', 'currency' => 'TRY', 'amount' => '500'])->assertSessionHas('status');
        $this->assertSame(['900 TRY' => 1500.0], $this->drawer($this->a));

        // B'nin açık vardiyası olmalı: önce o da kasasına avans alır
        $this->actingAs($this->b)->post('/cashier/transfers', ['kind' => 'float', 'currency' => 'TRY', 'amount' => '100'])->assertSessionHas('status');
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300'])->assertSessionHasErrors('to_shift_id');
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '300', 'to_shift_id' => $this->shiftId($this->b), 'note' => 'Akşam'])
            ->assertSessionHas('status');
        $t = DB::table('pms_cash_transfers')->where('kind', 'transfer')->sole();
        $this->assertSame('requested', $t->status);
        $this->assertSame(1200.0, $this->drawer($this->a)['900 TRY']);   // gönderende hemen düşer
        $this->assertSame(100.0, $this->drawer($this->b)['900 TRY']);    // alıcıya teslimde girer

        // A teslim alamaz; B teslim alır
        $this->actingAs($this->a)->post("/cashier/transfers/{$t->id}/receive")->assertSessionHas('error');
        $this->actingAs($this->b)->get('/cashier')->assertSee('data-incoming-transfers', false);
        $this->actingAs($this->b)->post("/cashier/transfers/{$t->id}/receive")->assertSessionHas('status');
        $this->assertSame(400.0, $this->drawer($this->b)['900 TRY']);
        // Teslim alınmış devir iptal edilemez
        $this->actingAs($this->a)->post("/cashier/transfers/{$t->id}/cancel")->assertSessionHas('error');

        // Teslim alınmamış devir iptal edilir, para geri döner
        $this->actingAs($this->a)->post('/cashier/transfers', ['kind' => 'transfer', 'currency' => 'TRY', 'amount' => '200', 'to_shift_id' => $this->shiftId($this->b)]);
        $this->assertSame(1000.0, $this->drawer($this->a)['900 TRY']);
        $second = (int) DB::table('pms_cash_transfers')->where('kind', 'transfer')->max('id');
        $this->actingAs($this->a)->post("/cashier/transfers/{$second}/cancel")->assertSessionHas('status');
        $this->assertSame(1200.0, $this->drawer($this->a)['900 TRY']);
        $this->assertSame(400.0, $this->drawer($this->b)['900 TRY']);
    }

    public function test_permissions_and_both_languages(): void
    {
        $hk = $this->user('KAT1', 'HKA');
        DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id'),
            'permission_id' => DB::table('pms_permissions')->where('code', 'cashiering.post')->value('id')]);
        $this->actingAs($hk)->get('/cashier')->assertOk()->assertDontSee('data-cash-movements', false);
        $this->actingAs($hk)->post('/cashier/exchange', ['currency' => 'EUR', 'foreign_amount' => '10'])->assertForbidden();
        $this->actingAs($hk)->post('/cashier/transfers', ['kind' => 'drop', 'currency' => 'TRY', 'amount' => '10'])->assertForbidden();

        $this->actingAs($this->a)->withSession(['locale' => 'tr'])->get('/cashier')->assertOk()->assertSee('Döviz bozdurma')->assertSee('Kasa devri / para çekme');
        $this->actingAs($this->a)->withSession(['locale' => 'en'])->get('/cashier')->assertOk()->assertSee('Currency exchange')->assertSee('Cash transfer / drop');
    }
}
