<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * SORU-35, Varsayılan (Suite8): misafir defterine iade (eksi ödeme, depozito değil) penceredeki o dövizin alacak bakiyesini aşamaz;
 * aşan iade cashiering.refund_override hakkı (SUP, admin) ve nedenle yazılır, denetim kaydı. Ayar kapatılabilir.
 */
class RefundCapTest extends DomainTestCase
{
    private Reservation $res;

    private int $visa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride, bakiye 13.450
        $this->visa = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '910')->value('id');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function pay(User $u, string $amount, array $extra = [])
    {
        return $this->actingAs($u)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->visa, 'amount' => $amount] + $extra);
    }

    private function balance(): float
    {
        return (float) DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->value('balance');
    }

    public function test_refund_is_capped_at_the_credit_balance_unless_a_supervisor_approves(): void
    {
        $roles = DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', 'cashiering.refund_override')->pluck('r.code')->sort()->values()->all();
        $this->assertSame(['SUP', 'admin'], $roles);
        $foa = $this->user('KATIP', 'FOA');

        // Alacak yokken iade yazılamaz
        $this->pay($foa, '-100')->assertSessionHas('error', __('pms.refund_cap.over', ['amount' => '100,00', 'credit' => '0,00', 'currency' => 'TRY']))->assertSessionHas('refund_cap', true);
        $this->assertSame(13450.0, $this->balance());

        // 15.000 ödeme → 1.550 alacak; 1.000 iade olur, kalan 550'yi aşan 600 olmaz
        $this->pay($foa, '15000')->assertSessionHas('status');
        $this->pay($foa, '-1000')->assertSessionHas('status');
        $this->assertSame(-550.0, $this->balance());
        $this->pay($foa, '-600')->assertSessionHas('error', __('pms.refund_cap.over', ['amount' => '600,00', 'credit' => '550,00', 'currency' => 'TRY']));
        $this->actingAs($foa)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-refund-blocked', false);   // amir onayı gerekir
        // Haksızın onay işareti yok sayılır
        $this->pay($foa, '-600', ['refund_override' => 1, 'refund_reason' => 'Fazla çekim'])->assertSessionHas('error');
        $this->assertSame(-550.0, $this->balance());

        // Amir: neden zorunlu, sonra yazılır ve denetim kaydı
        $sup = $this->user('AMIR', 'SUP');
        $this->pay($sup, '-600', ['refund_override' => 1, 'refund_reason' => ''])->assertSessionHasErrors('refund_reason');
        $this->pay($sup, '-600', ['refund_override' => 1, 'refund_reason' => 'Kart fazla çekim iadesi'])->assertSessionHas('status');
        $this->assertSame(50.0, $this->balance());
        $log = DB::table('pms_audit_logs')->where('action', 'refund_cap_override')->sole();
        $this->assertSame(['Kart fazla çekim iadesi', 600.0], [$log->note, (float) json_decode($log->new_values, true)['refund']]);

        // Ayar kapalı: sınır yok
        GlobalSettings::save($this->property, 'billing', ['refund_cap_credit_balance' => false], null);
        $this->pay($foa, '-100')->assertSessionHas('status');
        $this->assertSame(150.0, $this->balance());
    }

    /** HATA-137 (Suite8): iade pencereyi sıfırın altına indirmez; döviz iadesi o dövizde alınanı geçemez, otel para biriminde iade döviz ödemesinden de yapılabilir. */
    public function test_cap_uses_overall_window_credit_and_currency_received_in_both_directions(): void
    {
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => $bd, 'rate_type' => 'day',
            'buy_rate' => 47, 'sell_rate' => 47, 'posting_rate' => 47, 'cash_rate' => 47, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $foa = $this->user('KATIP', 'FOA');
        $w2 = fn (string $url, array $data) => $this->actingAs($foa)->post($url, ['reservation_id' => $this->res->id, 'window' => 2] + $data);
        $refund = fn (string $amount, ?string $cur = null) => $w2('/folios/payments', ['payment_code_id' => $this->visa, 'amount' => $amount] + ($cur ? ['currency_code' => $cur] : []));
        $balance = fn () => (float) DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 2)->value('balance');

        // 2.000 TRY harcama, 100 EUR ödeme (kur 47 = 4.700 TRY): pencere alacağı 2.700 TRY
        $w2('/folios/postings', ['code' => '510', 'amount' => '2000'])->assertSessionHas('status');
        $refund('100', 'EUR')->assertSessionHas('status');
        $this->assertSame(-2700.0, $balance());

        // Otel para biriminde iade: döviz ödemesinden yapılabilir (alacak 2.700)
        $refund('-100')->assertSessionHas('status');
        $this->assertSame(-2600.0, $balance());
        // 100 EUR (4.700 TRY) iade pencereyi borca düşürür: sınır 2.600 / 47 = 55,31 EUR
        $refund('-100', 'EUR')->assertSessionHas('error', __('pms.refund_cap.over', ['amount' => '100,00', 'credit' => '55,31', 'currency' => 'EUR']));
        $this->assertSame(-2600.0, $balance());
        $refund('-55,31', 'EUR')->assertSessionHas('status');
        $this->assertEqualsWithDelta(-0.43, $balance(), 0.001);
        $this->assertGreaterThanOrEqual(-0.5, $balance());   // pencere sıfırın altına (misafir borçlu) inmedi: bakiye hâlâ alacak
        $this->assertLessThan(0.0, $balance());
        $refund('-1')->assertSessionHas('error', __('pms.refund_cap.over', ['amount' => '1,00', 'credit' => '0,43', 'currency' => 'TRY']));

        // Alınmayan döviz verilemez: USD alınmadı
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'USD', 'business_date' => $bd, 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 40, 'posting_rate' => 40, 'cash_rate' => 40, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        if (DB::table('pms_currencies')->where('code', 'USD')->exists()) {
            $w2('/folios/payments', ['payment_code_id' => $this->visa, 'amount' => '-0,01', 'currency_code' => 'USD'])
                ->assertSessionHas('error', __('pms.refund_cap.over', ['amount' => '0,01', 'credit' => '0,00', 'currency' => 'USD']));
        }
    }
}
