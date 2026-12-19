<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CommissionService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 5: acenta komisyonu (Suite8 Travel Agent Commission). */
class TravelAgentCommissionTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->user('ADMIN', 'admin');
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $this->agent = (int) DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'company_name' => 'Kıbrıs Tur',
            'display_name' => 'Kıbrıs Tur', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->res->update(['agent_profile_id' => $this->agent, 'external_reference' => 'KT-778']);
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** Komisyon kodu (yönetim ekranından) + kural. */
    private function commissionCode(string $basis = 'room_net', string $percent = '10', string $perNight = ''): int
    {
        $this->actingAs($this->admin)->post('/settings/commission-codes', ['code' => 'ta10', 'name' => 'Acenta %10', 'currency_code' => 'TRY', 'is_active' => '1'])
            ->assertSessionHasNoErrors();
        $id = (int) DB::table('pms_commission_codes')->where('code', 'TA10')->value('id');
        $this->actingAs($this->admin)->post("/settings/commission-codes/{$id}/rules", ['basis' => $basis, 'percent' => $percent, 'amount_per_night' => $perNight])
            ->assertSessionHasNoErrors();

        return $id;
    }

    private function settleAndCheckOut(): void
    {
        $folio = Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
        $cash = TransactionCode::query()->where('property_id', $this->property)->where('code', '900')->firstOrFail();
        app(PostingService::class)->payment($folio, $cash, (float) $folio->balance);
        $this->res = app(ReservationService::class)->checkOut($this->res->fresh(), $this->admin->id);   // erken çıkış: çıkış tarihi bugün
    }

    public function test_commission_is_calculated_at_check_out_from_the_agent_code(): void
    {
        $code = $this->commissionCode();
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_code_id' => $code]);
        $roomNet = app(CommissionService::class)->base($this->res->id, 'room_net');
        $this->assertGreaterThan(0, $roomNet);

        $this->settleAndCheckOut();
        $row = DB::table('pms_commissions')->where('reservation_id', $this->res->id)->sole();
        $this->assertSame([$this->agent, $code, 'room_net', $roomNet, round($roomNet * 0.10, 2), 'calculated', 'TRY'],
            [(int) $row->agent_profile_id, (int) $row->commission_code_id, $row->basis, (float) $row->base_amount, (float) $row->commission_amount, $row->status, $row->currency_code]);

        // Fiyat koduna özel kural genel kuraldan önce gelir; yeniden hesapla
        DB::table('pms_commission_rules')->insert(['commission_code_id' => $code, 'basis' => 'room_gross', 'percent' => 5, 'amount_per_night' => 100, 'rate_code_id' => $this->res->rate_code_id]);
        $gross = app(CommissionService::class)->base($this->res->id, 'room_gross');
        $range = ['from' => $this->res->departure_date->format('d.m.Y'), 'to' => $this->res->departure_date->format('d.m.Y')];
        $this->actingAs($this->admin)->post('/commissions/calculate', $range)->assertSessionHas('status');
        $row = DB::table('pms_commissions')->where('reservation_id', $this->res->id)->sole();
        $this->assertSame(round($gross * 0.05 + 100 * (int) $this->res->fresh()->nights, 2), (float) $row->commission_amount);
    }

    /** Çıkıştaki hesap ile dönem hesabı yarışırsa tek satır kalır; ikinci ekleme hata vermez, diğer sürecin satırı güncellenir. */
    public function test_concurrent_calculation_keeps_one_row(): void
    {
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_pct' => 8]);
        $this->settleAndCheckOut();
        $first = DB::table('pms_commissions')->where('reservation_id', $this->res->id)->sole();
        DB::table('pms_commissions')->delete();

        // Diğer süreç: bu sürecin okumasından sonra, eklemesinden önce aynı satırı yazar (manuel tutarla, onaylanmamış)
        $raced = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$raced, $first) {
            if (! $raced && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'pms_commissions')) {
                $raced = true;
                DB::table('pms_commissions')->insert(collect((array) $first)->except('id')->merge(['commission_amount' => 1, 'is_manual' => true])->all());
            }
        });
        $row = app(CommissionService::class)->calculate($this->res->fresh());

        $this->assertTrue($raced);
        $this->assertSame(1, DB::table('pms_commissions')->where('reservation_id', $this->res->id)->count());
        $this->assertSame([1.0, (float) $first->calculated_amount], [(float) $row->commission_amount, (float) $row->calculated_amount]);   // elle tutar korunur
    }

    public function test_manual_change_approve_pay_and_statement(): void
    {
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_pct' => 8]);   // kod yok: profil yüzdesi
        $this->settleAndCheckOut();
        $row = DB::table('pms_commissions')->where('reservation_id', $this->res->id)->sole();
        $this->assertSame([8.0, 'PCT'], [(float) $row->percent, DB::table('pms_commission_codes')->where('id', $row->commission_code_id)->value('code')]);

        $range = ['from' => $this->res->departure_date->format('d.m.Y'), 'to' => $this->res->departure_date->format('d.m.Y')];
        $this->actingAs($this->admin)->get('/commissions?'.http_build_query($range))->assertOk()->assertSee('data-commission="'.$row->id.'"', false)->assertSee('KT-778');

        // Elle tutar: not zorunlu, yeniden hesap korur
        $this->actingAs($this->admin)->post("/commissions/{$row->id}/adjust", ['amount' => '500,00'])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post("/commissions/{$row->id}/adjust", ['amount' => '500,00', 'note' => 'Sözleşme farkı'])->assertSessionHas('status');
        $this->actingAs($this->admin)->post('/commissions/calculate', $range);
        $row = DB::table('pms_commissions')->where('id', $row->id)->first();
        $this->assertSame([500.0, true], [(float) $row->commission_amount, (bool) $row->is_manual]);
        $this->assertGreaterThan(0, (float) $row->calculated_amount);

        // Ödeme onaydan önce olmaz; onay → ödeme (referans zorunlu)
        $this->actingAs($this->admin)->post('/commissions/action', ['action' => 'pay', 'ids' => [$row->id], 'reference' => 'EFT-1'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post('/commissions/action', ['action' => 'approve', 'ids' => [$row->id]])->assertSessionHas('status');
        $this->actingAs($this->admin)->post('/commissions/action', ['action' => 'pay', 'ids' => [$row->id]])->assertSessionHasErrors('reference');
        $this->actingAs($this->admin)->post('/commissions/action', ['action' => 'pay', 'ids' => [$row->id], 'reference' => 'EFT-1'])->assertSessionHas('status');
        $row = DB::table('pms_commissions')->where('id', $row->id)->first();
        $this->assertSame(['paid', 'EFT-1'], [$row->status, $row->paid_reference]);
        // Ödenen satır yeniden hesapta ve elle değişmez
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_pct' => 20]);
        $this->actingAs($this->admin)->post('/commissions/calculate', $range);
        $this->assertSame(500.0, (float) DB::table('pms_commissions')->where('id', $row->id)->value('commission_amount'));
        $this->actingAs($this->admin)->post("/commissions/{$row->id}/adjust", ['amount' => '1', 'note' => 'x'])->assertSessionHasErrors('amount');

        $this->actingAs($this->admin)->get("/commissions/statement/{$this->agent}?".http_build_query($range))->assertOk()
            ->assertSee('data-commission-statement', false)->assertSee('Kıbrıs Tur')->assertSee('500,00')->assertSee('EFT-1');
    }

    public function test_permissions_and_profile_code(): void
    {
        $foa = $this->user('ONBURO', 'FOA');
        $this->actingAs($foa)->get('/commissions')->assertForbidden();
        $this->actingAs($foa)->get('/settings/commission-codes')->assertForbidden();
        $acc = $this->user('MUHASEBE', 'ACC');
        $this->actingAs($acc)->get('/commissions')->assertOk();

        $code = $this->commissionCode();
        $this->actingAs($this->admin)->get("/profiles/{$this->agent}/edit")->assertOk()->assertSee('name="commission_code_id"', false);
        $this->actingAs($this->admin)->put("/profiles/{$this->agent}", ['company_name' => 'Kıbrıs Tur', 'active' => '1', 'commission_code_id' => $code])->assertSessionHasNoErrors();
        $this->assertSame($code, (int) DB::table('pms_profiles')->where('id', $this->agent)->value('commission_code_id'));
        // Bağlı kod silinmez
        $this->actingAs($this->admin)->delete("/settings/commission-codes/{$code}")->assertSessionHas('error');
        // Acentasız ya da komisyonsuz rezervasyonda satır yok
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_code_id' => null]);
        $this->settleAndCheckOut();
        $this->assertSame(0, DB::table('pms_commissions')->count());
    }

    /** HATA-82: koşul kalmayınca elle değiştirilmiş satır silinmez (hesap 0, "koşul yok"); elle olmayan satır denetim kaydıyla silinir. */
    public function test_terms_removed_keeps_manual_row_and_audits_deletion(): void
    {
        $code = $this->commissionCode();
        DB::table('pms_profiles')->where('id', $this->agent)->update(['commission_code_id' => $code]);
        $this->settleAndCheckOut();
        $row = DB::table('pms_commissions')->where('reservation_id', $this->res->id)->sole();
        $range = ['bas' => $this->res->departure_date->format('d.m.Y'), 'bit' => $this->res->departure_date->format('d.m.Y')];
        $this->actingAs($this->admin)->post("/commissions/{$row->id}/adjust", ['amount' => '750', 'note' => 'Sözleşme'])->assertSessionHas('status');

        // Kod pasif: elle satır kalır, hesap 0 ve "koşul yok"
        DB::table('pms_commission_codes')->where('id', $code)->update(['is_active' => false]);
        $this->actingAs($this->admin)->post('/commissions/calculate', $range)->assertSessionHas('status', __('pms.comm.recalculated', ['calculated' => 1, 'changed' => 1, 'deleted' => 0]));
        $kept = DB::table('pms_commissions')->where('id', $row->id)->first();
        $this->assertSame([750.0, 0.0, true, true, 'Sözleşme'], [(float) $kept->commission_amount, (float) $kept->calculated_amount, (bool) $kept->terms_missing, (bool) $kept->is_manual, $kept->note]);
        $this->actingAs($this->admin)->get('/commissions?'.http_build_query($range))->assertSee('data-terms-missing', false)->assertSee('data-terms-missing-cols', false)
            ->assertDontSee(number_format((float) $kept->base_amount, 2, ',', '.'));
        // İkinci hesap değişiklik saymaz
        $this->actingAs($this->admin)->post('/commissions/calculate', $range)->assertSessionHas('status', __('pms.comm.recalculated', ['calculated' => 1, 'changed' => 0, 'deleted' => 0]));
        // Kod yeniden etkin: işaret kalkar, elle tutar korunur
        DB::table('pms_commission_codes')->where('id', $code)->update(['is_active' => true]);
        app(CommissionService::class)->calculate($this->res->fresh());
        $kept = DB::table('pms_commissions')->where('id', $row->id)->first();
        $this->assertSame([750.0, false], [(float) $kept->commission_amount, (bool) $kept->terms_missing]);
        $this->assertGreaterThan(0, (float) $kept->calculated_amount);

        // Elle olmayan satır: kural silinince silinir, denetim kaydı "deleted"
        DB::table('pms_commissions')->where('id', $row->id)->update(['is_manual' => false, 'note' => null]);
        DB::table('pms_commission_rules')->where('commission_code_id', $code)->delete();
        $this->actingAs($this->admin)->post('/commissions/calculate', $range)->assertSessionHas('status', __('pms.comm.recalculated', ['calculated' => 0, 'changed' => 0, 'deleted' => 1]));
        $this->assertFalse(DB::table('pms_commissions')->where('id', $row->id)->exists());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'commission')->where('auditable_id', $row->id)->where('action', 'deleted')->exists());
    }

    /** Aynı kod + aynı fiyat kodu (ya da genel) için tarihleri çakışan kural reddedilir. */
    public function test_overlapping_rules_are_rejected(): void
    {
        $code = $this->commissionCode();   // genel, süresiz kural
        $url = "/settings/commission-codes/{$code}/rules";
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '5', 'valid_from' => '01.01.2027', 'valid_to' => '31.01.2027'])
            ->assertSessionHasErrors('valid_from');
        DB::table('pms_commission_rules')->where('commission_code_id', $code)->update(['valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '5', 'valid_from' => '01.01.2027', 'valid_to' => '31.12.2027'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '6', 'valid_from' => '01.06.2027'])->assertSessionHasErrors('valid_from');
        // Fiyat koduna özel kural genel kuralla çakışabilir; aynı fiyat kodunda çakışamaz
        $rate = $this->res->rate_code_id;
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '7', 'rate_code_id' => $rate, 'valid_from' => '01.03.2027', 'valid_to' => '31.03.2027'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '7', 'rate_code_id' => $rate, 'valid_from' => '31.03.2027'])->assertSessionHasErrors('valid_from');
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '7', 'rate_code_id' => $rate, 'valid_from' => '01.04.2027'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($url, ['basis' => 'room_net', 'percent' => '7', 'valid_from' => 'next monday'])->assertSessionHasErrors('valid_from');   // Düşük r
        $this->assertSame(4, DB::table('pms_commission_rules')->where('commission_code_id', $code)->count());
    }
}
