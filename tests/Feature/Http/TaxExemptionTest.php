<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-13: vergi muafiyeti (Suite8 Tax Exemption). */
class TaxExemptionTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->user('ADMIN', 'admin');
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function exemption(array $codes = ['510']): int
    {
        $this->actingAs($this->admin)->post('/settings/tax-exemptions', ['code' => 'dip', 'name' => 'Diplomatik', 'invoice_note' => 'KDV Kanunu md. 15',
            'is_active' => '1', 'codes' => array_map(fn ($c) => $this->code($c), $codes)])->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('pms_tax_exemptions')->where('code', 'DIP')->value('id');
    }

    private function enable(bool $on = true): void
    {
        GlobalSettings::save($this->property, 'billing', ['tax_exemption_handling' => $on], null);
    }

    private function charge(string $code, float $amount): Posting
    {
        $folio = Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();

        return app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code($code)), $amount);
    }

    public function test_setup_screen_takes_only_revenue_codes_and_needs_permission(): void
    {
        $id = $this->exemption(['510', '100']);
        $this->assertSame([$this->code('100'), $this->code('510')], DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $id)->orderBy('transaction_code_id')
            ->pluck('transaction_code_id')->map(fn ($v) => (int) $v)->sort()->values()->all());
        $html = $this->actingAs($this->admin)->get('/settings/tax-exemptions?id='.$id)->assertOk()->getContent();
        $this->assertStringContainsString('data-tax-ex-off', $html);   // genel ayar kapalı uyarısı
        $this->assertStringContainsString('KDV Kanunu md. 15', $html);

        // Ödeme kodu muafiyete eklenemez
        $payment = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->value('id');
        $this->actingAs($this->admin)->put("/settings/tax-exemptions/{$id}", ['code' => 'DIP', 'name' => 'Diplomatik', 'codes' => [$payment]])
            ->assertSessionHasErrors('codes.0');
        // Kod kümesi değişir; denetim kaydına yazılır
        $this->actingAs($this->admin)->put("/settings/tax-exemptions/{$id}", ['code' => 'DIP', 'name' => 'Diplomatik', 'is_active' => '1', 'codes' => [$this->code('510')]])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('pms_tax_exemption_codes')->where('tax_exemption_id', $id)->count());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'tax_exemption')->where('auditable_id', $id)->where('action', 'updated')->exists());

        // Profile bağlı muafiyet silinmez
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['tax_exemption_id' => $id]);
        $this->actingAs($this->admin)->delete("/settings/tax-exemptions/{$id}")->assertSessionHas('error');
        $this->assertTrue(DB::table('pms_tax_exemptions')->where('id', $id)->exists());

        // Yetkisiz kullanıcı ekranı açamaz
        $this->actingAs($this->user('ONBURO', 'FOA'))->get('/settings/tax-exemptions')->assertForbidden();
    }

    public function test_exempt_codes_post_without_tax_and_inclusive_gross_stays_the_same(): void
    {
        $id = $this->exemption(['510']);
        $this->res->update(['tax_exemption_id' => $id]);

        // Genel ayar kapalı: muafiyet uygulanmaz
        $taxed = $this->charge('510', 116);
        $this->assertGreaterThan(0, (float) $taxed->tax_amount);
        $this->assertNull($taxed->tax_exemption_id);

        $this->enable();
        $exempt = $this->charge('510', 116);
        $this->assertSame([116.0, 116.0, 0.0, $id], [(float) $exempt->amount, (float) $exempt->net_amount, (float) $exempt->tax_amount, (int) $exempt->tax_exemption_id]);
        $this->assertSame(0, $exempt->taxes()->count());

        // Kümede olmayan kod vergilenir
        $other = $this->charge('520', 116);
        $this->assertGreaterThan(0, (float) $other->tax_amount);
        $this->assertNull($other->tax_exemption_id);

        // Düzeltme aslının (vergisiz) kırılımını taşır; muafiyet sonradan kalksa da
        $this->res->update(['tax_exemption_id' => null]);
        $reversal = app(PostingService::class)->reverse($exempt);
        $this->assertSame([-116.0, -116.0, 0.0, $id], [(float) $reversal->amount, (float) $reversal->net_amount, (float) $reversal->tax_amount, (int) $reversal->tax_exemption_id]);
        // Pasif muafiyet uygulanmaz
        $this->res->update(['tax_exemption_id' => $id]);
        DB::table('pms_tax_exemptions')->where('id', $id)->update(['is_active' => false]);
        $this->assertGreaterThan(0, (float) $this->charge('510', 116)->tax_amount);
    }

    /** HATA-81: muafiyet notu faturaya kesildiği an yazılır; iade faturası ve aslının yeniden basımı da notu taşır, tanım değişse de. */
    public function test_exemption_note_survives_credit_bill_and_reprint(): void
    {
        $this->enable();
        $id = $this->exemption(['510']);
        $this->res->update(['tax_exemption_id' => $id]);
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['tax_exemption_number' => 'MB-778']);
        $this->charge('510', 116);
        $folio = Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
        $this->actingAs($this->admin)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Yılmaz', 'bill_to_profile_id' => $this->res->profile_id])->assertRedirect();
        $invoice = DB::table('pms_invoices')->sole();
        $this->assertSame(['DIP', 'MB-778'], [json_decode($invoice->tax_exemptions, true)[0]['code'], $invoice->tax_exemption_number]);
        $this->actingAs($this->admin)->get("/invoices/{$invoice->id}")->assertSee('data-tax-exemption-note', false)->assertSee('KDV Kanunu md. 15');
        // Alanlardan önce kesilmiş fatura: migration satır kayıtlarından doldurur
        DB::table('pms_invoices')->where('id', $invoice->id)->update(['tax_exemptions' => null, 'tax_exemption_number' => null]);
        (require base_path('database/migrations/2026_12_18_140000_invoice_tax_exemption_snapshot.php'))->up();
        $this->assertSame($invoice->tax_exemptions, DB::table('pms_invoices')->where('id', $invoice->id)->value('tax_exemptions'));

        $reason = DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'credit_bill', 'code' => 'HT', 'name' => 'Hata', 'is_active' => true]);
        $this->actingAs($this->admin)->post("/invoices/{$invoice->id}/credit", ['reason_code_id' => $reason])->assertSessionHas('status');
        // Tanım sonradan değişse de kesilmiş belgeler değişmez
        DB::table('pms_tax_exemptions')->where('id', $id)->update(['invoice_note' => 'Değişti']);
        $credit = DB::table('pms_invoices')->where('type', 'credit_note')->sole();
        foreach ([$invoice->id, $credit->id] as $doc) {
            $this->actingAs($this->admin)->get("/invoices/{$doc}")->assertOk()->assertSee('data-tax-exemption-note', false)->assertSee('KDV Kanunu md. 15')->assertDontSee('Değişti');
        }
    }

    /** Karar: ayar kapalıyken açılan rezervasyon da profilin muafiyetini devralır (ayar yalnız uygulamayı açar / kapatır). */
    public function test_reservation_inherits_even_when_setting_is_off(): void
    {
        $id = $this->exemption();
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['tax_exemption_id' => $id]);
        $base = $this->res->only(['property_id', 'room_type_id', 'rate_code_id', 'adults', 'reservation_type_id', 'market_segment_id', 'source_code_id']);
        $r = app(ReservationService::class)->create($base + ['profile_id' => $this->res->profile_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'manual_amount' => 3000]);
        $this->assertSame($id, (int) $r->tax_exemption_id);
    }

    public function test_reservation_inherits_from_guest_company_or_agent_profile(): void
    {
        $this->enable();
        $id = $this->exemption();
        $company = (int) DB::table('pms_profiles')->where('display_name', 'Örnek Holding A.Ş.')->value('id');
        DB::table('pms_profiles')->where('id', $company)->update(['tax_exemption_id' => $id]);
        $base = $this->res->only(['property_id', 'room_type_id', 'rate_code_id', 'adults', 'reservation_type_id', 'market_segment_id', 'source_code_id']);
        $service = app(ReservationService::class);

        $r = $service->create($base + ['profile_id' => $this->res->profile_id, 'company_profile_id' => $company, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'manual_amount' => 3000]);
        $this->assertSame($id, (int) $r->tax_exemption_id);
        // Elle boş verilen muafiyet geçmez
        $r2 = $service->create($base + ['profile_id' => $this->res->profile_id, 'company_profile_id' => $company, 'tax_exemption_id' => null,
            'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'manual_amount' => 3000]);
        $this->assertNull($r2->tax_exemption_id);
        // Sonradan firma bağlanınca geçer
        $r3 = $service->create($base + ['profile_id' => $this->res->profile_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'manual_amount' => 3000]);
        $this->assertNull($r3->tax_exemption_id);
        $this->assertSame($id, (int) $service->update($r3, ['company_profile_id' => $company])->tax_exemption_id);
    }

    public function test_card_profile_and_billing_follow_permissions(): void
    {
        $id = $this->exemption();
        // Ayar kapalıyken alan görünmez
        $this->assertStringNotContainsString('data-tax-exemption', $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->getContent());
        $this->enable();
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->assertOk()->assertSee('name="tax_exemption_id"', false);

        // Yetkisiz kullanıcı (FOA): alan kilitli, gönderilen değer reddedilir
        $foa = $this->user('ONBURO', 'FOA');
        $html = $this->actingAs($foa)->get("/reservations/{$this->res->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('name="tax_exemption_id"', $html);
        $this->actingAs($foa)->post("/folios/{$this->folioId()}/tax-exemption", ['tax_exemption_id' => $id])->assertForbidden();

        // Kasada uygula (FOM): rezervasyonun muafiyeti değişir, sonraki kayıt vergisiz
        $fom = $this->user('AMIR', 'FOM');
        $this->actingAs($fom)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-tax-exemption-bar', false);
        $this->actingAs($fom)->post("/folios/{$this->folioId()}/tax-exemption", ['tax_exemption_id' => $id])->assertSessionHas('status');
        $this->assertSame($id, (int) $this->res->fresh()->tax_exemption_id);
        $this->actingAs($fom)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => '116'])->assertSessionHas('status');
        $this->assertSame(0.0, (float) DB::table('pms_postings')->where('transaction_code_id', $this->code('510'))->orderByDesc('id')->value('tax_amount'));

        // Fatura muafiyet notunu ve profilin belge numarasını basar
        DB::table('pms_profiles')->where('id', $this->res->profile_id)->update(['tax_exemption_number' => 'MB-2026/77']);
        $this->actingAs($this->admin)->post("/folios/{$this->folioId()}/invoice", ['bill_to_name' => 'Yılmaz, Ahmet'])->assertRedirect();
        $invoice = DB::table('pms_invoices')->orderByDesc('id')->first();
        $this->assertSame((int) $this->res->profile_id, (int) $invoice->bill_to_profile_id);
        $this->actingAs($this->admin)->get("/invoices/{$invoice->id}")->assertOk()->assertSee('data-tax-exemption-note', false)
            ->assertSee('KDV Kanunu md. 15')->assertSee('MB-2026/77');

        // Profil kartı: yetkiyle muafiyet ve belge numarası kaydedilir
        $profile = DB::table('pms_profiles')->where('display_name', 'Örnek Holding A.Ş.')->first();
        $this->actingAs($fom)->get("/profiles/{$profile->id}/edit")->assertOk()->assertSee('name="tax_exemption_number"', false);
        $this->actingAs($fom)->put("/profiles/{$profile->id}", ['company_name' => $profile->company_name, 'active' => '1', 'tax_exemption_id' => $id, 'tax_exemption_number' => 'X-1'])
            ->assertSessionHasNoErrors();
        $this->assertSame([$id, 'X-1'], [(int) DB::table('pms_profiles')->where('id', $profile->id)->value('tax_exemption_id'),
            DB::table('pms_profiles')->where('id', $profile->id)->value('tax_exemption_number')]);
    }

    private function folioId(): int
    {
        return (int) DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->value('id');
    }
}
