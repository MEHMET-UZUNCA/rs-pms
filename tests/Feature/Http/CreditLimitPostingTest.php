<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19 / 2: kasada kredi limiti — aşan kayıt reddedilir, amir onayı (yetki + neden) ile geçer, aşım listesi. */
class CreditLimitPostingTest extends DomainTestCase
{
    private User $clerk;

    private User $manager;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->clerk = $this->user('KATIP', 'FOA');
        $this->manager = $this->user('MUDUR', 'FOM');
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $balance = (float) DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('status', 'open')->sum('balance');
        $this->res->update(['credit_limit' => round($balance + 100, 2)]);
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function postCharge(User $user, string $amount, array $extra = [])
    {
        return $this->actingAs($user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => $amount] + $extra);
    }

    private function postings(): int
    {
        return DB::table('pms_postings')->where('reservation_id', $this->res->id)->count();
    }

    public function test_posting_over_limit_needs_supervisor_with_reason(): void
    {
        $before = $this->postings();
        $this->postCharge($this->clerk, '50')->assertSessionHas('status');   // limit içinde
        $this->assertSame($before + 1, $this->postings());
        $before = $this->postings();

        // Aşım: reddedilir; yetkisizin onay işareti yok sayılır
        $this->postCharge($this->clerk, '80')->assertSessionHas('credit_limit', true)->assertSessionHas('error');
        $this->postCharge($this->clerk, '80', ['credit_override' => 1, 'credit_reason' => 'deneme'])->assertSessionHas('credit_limit', true);
        $this->assertSame($before, $this->postings());
        $this->actingAs($this->clerk)->withSession(['credit_limit' => true])->get("/folios/reservations/{$this->res->id}")
            ->assertSee('data-credit-blocked', false)->assertDontSee('name="credit_override"', false);

        // Amir: neden zorunlu; nedenle geçer ve denetim kaydı yazılır
        $this->actingAs($this->manager)->withSession(['credit_limit' => true])->get("/folios/reservations/{$this->res->id}")->assertSee('name="credit_override"', false);
        $this->postCharge($this->manager, '80', ['credit_override' => 1])->assertSessionHasErrors('credit_reason');
        $this->postCharge($this->manager, '80', ['credit_override' => 1, 'credit_reason' => 'Ön ödeme alınacak'])->assertSessionHas('status');
        $this->assertSame($before + 1, $this->postings());
        $log = DB::table('pms_audit_logs')->where('action', 'credit_limit_override')->sole();
        $this->assertSame(['Ön ödeme alınacak', $this->manager->id, 30.0], [$log->note, (int) $log->user_id, (float) json_decode($log->new_values, true)['over']]);

        // İndirim / iade (eksi tutar) limitle denetlenmez (SORU-33: eksi kayıt ayrı hak ister; burada yalnız limit denetleniyor)
        GlobalSettings::save($this->property, 'billing', ['negative_post_requires_permission' => false], null);
        $this->postCharge($this->clerk, '-10')->assertSessionHas('status');

        // Aşım listesi
        $this->actingAs($this->clerk)->get('/cashier/credit-limits')->assertOk()->assertSee('data-credit-row', false)->assertSee('Yılmaz')->assertSee('20,00');
    }

    /** Pencere 2'ye yönlendirilmiş kayıt limit yüzünden reddedilince boş pencere açılmaz; amir onayı rezervasyona yazılır, kayıt pencereyi açar. */
    public function test_rejected_routed_posting_does_not_open_window_two(): void
    {
        DB::table('pms_routing_rules')->insert(['property_id' => $this->property, 'source_reservation_id' => $this->res->id, 'target_type' => 'window',
            'target_window' => 2, 'transaction_code_id' => $this->code('510'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 2)->delete();
        $window2 = fn () => DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 2)->count();

        $this->postCharge($this->clerk, '150')->assertSessionHas('credit_limit', true);
        $this->assertSame(0, $window2());
        $this->postCharge($this->manager, '150', ['credit_override' => 1, 'credit_reason' => 'Ön ödeme alınacak'])->assertSessionHas('status');
        $this->assertSame(1, $window2());
        $log = DB::table('pms_audit_logs')->where('action', 'credit_limit_override')->sole();
        $this->assertSame(['reservation', $this->res->id, 2], [$log->auditable_type, (int) $log->auditable_id, json_decode($log->new_values, true)['window']]);
    }

    public function test_quick_posting_counts_lines_together(): void
    {
        $room = DB::table('pms_rooms')->where('id', $this->res->room_id)->value('number');
        $before = $this->postings();
        $lines = ['lines' => [['target' => $room, 'code' => '510', 'amount' => '60'], ['target' => $room, 'code' => '510', 'amount' => '60']]];
        $this->actingAs($this->clerk)->post('/cashier/postings', $lines)->assertSessionHas('credit_limit', true);
        $this->assertSame($before, $this->postings());   // tek işlem: hiçbiri yazılmaz
        $this->actingAs($this->manager)->post('/cashier/postings', $lines + ['credit_override' => 1, 'credit_reason' => 'Grup lideri onayı'])->assertSessionHas('status');
        $this->assertSame($before + 2, $this->postings());
        $this->actingAs($this->clerk)->get('/cashier/postings')->assertOk();
    }

    /** Folyolar arası aktarım limiti aşan hesaba engellenmez, yalnız uyarı gösterilir. */
    public function test_transfer_to_account_over_limit_only_warns(): void
    {
        $this->postCharge($this->manager, '80')->assertSessionHas('status');
        $charge = DB::table('pms_postings')->where('reservation_id', $this->res->id)->orderByDesc('id')->first();
        $w2 = app(FolioService::class)->window($this->res, 2);
        $w2->update(['credit_limit' => 50]);

        $this->actingAs($this->manager)->post("/folios/postings/{$charge->id}/transfer", ['window' => 2])
            ->assertSessionHas('status')->assertSessionHas('alerts', fn ($a) => count($a) === 1 && str_contains($a[0], $w2->folio_number) && str_contains($a[0], '30,00'));
        $this->assertSame(80.0, (float) $w2->fresh()->balance);

        // Limitsiz hesaba aktarımda uyarı yok
        $moved = DB::table('pms_postings')->where('folio_id', $w2->id)->where('transfer_from_id', $charge->id)->value('id');
        $this->actingAs($this->manager)->post("/folios/postings/{$moved}/transfer", ['window' => 3])->assertSessionHas('status')->assertSessionMissing('alerts');
    }
}
