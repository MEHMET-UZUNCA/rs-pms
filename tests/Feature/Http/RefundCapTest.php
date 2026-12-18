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
}
