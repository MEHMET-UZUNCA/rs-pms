<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * SORU-33, Varsayılan (Suite8): eksi tutarlı harcama kaydı ayrı hak ister (cashiering.post_negative: SUP, ACC, admin; FOA'da yok).
 * Folyoda elle kayıt ve hızlı kayıt; ayar (Billing) kapatılırsa elle kayıt hakkı yeter.
 */
class NegativePostingTest extends DomainTestCase
{
    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // 1102, içeride
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_negative_charge_needs_the_right_and_the_setting_can_turn_it_off(): void
    {
        $roles = DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', 'cashiering.post_negative')->pluck('r.code')->sort()->values()->all();
        $this->assertSame(['ACC', 'SUP', 'admin'], $roles);
        $this->assertTrue(GlobalSettings::value($this->property, 'billing', 'negative_post_requires_permission'));

        $foa = $this->user('KATIP', 'FOA');
        $post = fn (User $u, string $amount, string $qty = '1') => $this->actingAs($u)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1,
            'code' => '510', 'amount' => $amount, 'quantity' => $qty]);
        $count = fn () => DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('amount', '<', 0)->where('kind', 'charge')->count();

        $post($foa, '-50')->assertSessionHasErrors(['amount' => __('pms.billing.err_negative_right')]);
        $this->assertSame(0, $count());
        $post($foa, '50')->assertSessionHas('status');   // artı tutar etkilenmez

        // Hızlı kayıt da aynı kural
        $this->actingAs($foa)->post('/cashier/postings', ['lines' => [['target' => '1102', 'code' => '510', 'amount' => '-20']]])
            ->assertSessionHas('line_errors', [1 => __('pms.billing.err_negative_right')]);
        $this->assertSame(0, $count());

        // Hakkı olan (muhasebe) yazar
        $post($this->user('MUHASEBE', 'ACC'), '-50')->assertSessionHas('status');
        $this->assertSame(1, $count());

        // Ayar kapalı: elle kayıt hakkı yeter
        GlobalSettings::save($this->property, 'billing', ['negative_post_requires_permission' => false], null);
        $post($foa, '-30')->assertSessionHas('status');
        $this->assertSame(2, $count());
    }
}
