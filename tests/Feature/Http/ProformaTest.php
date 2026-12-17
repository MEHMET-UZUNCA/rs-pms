<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19/9: bilgi faturası / proforma — yazılmış kayıtlar + beklenen geceler ve sabit ücretler − ödemeler; ayar kapalıysa yok. */
class ProformaTest extends DomainTestCase
{
    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_proforma_projects_stay_and_respects_setting_and_permission(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $admin = $this->user('ADMIN', 'admin');
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', 'expected')->where('amount', '>', 0)->get();
        $this->assertNotEmpty($nights);
        $roomTotal = round((float) $nights->sum('amount'), 2);

        // Sabit ücret (her gece 2 × 50) ve 300'lük ödeme
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->orderBy('code')->value('id');
        DB::table('pms_fixed_charges')->insert(['reservation_id' => $r->id, 'transaction_code_id' => $code, 'description' => 'Otopark', 'quantity' => 2, 'amount' => 50,
            'frequency' => 'daily', 'date_from' => $r->arrival_date->toDateString(), 'date_to' => $r->departure_date->copy()->subDay()->toDateString(),
            'created_at' => now(), 'updated_at' => now()]);
        $folio = app(FolioService::class)->window($r, 1);
        $cash = TransactionCode::query()->where('property_id', $this->property)->where('code', '900')->firstOrFail();
        app(PostingService::class)->payment($folio, $cash, 300, 'Nakit');
        $fixedTotal = 100.0 * $r->arrival_date->diffInDays($r->departure_date);

        // Alt metin şablondan
        $this->actingAs($admin)->post('/settings/document-templates', ['type' => 'information_folio', 'language_code' => 'tr', 'name' => 'Proforma',
            'is_default' => '1', 'body' => 'Sayın {guest_name}, iyi tatiller.'])->assertSessionHasNoErrors();

        $html = $this->actingAs($admin)->get("/reservations/{$r->id}/proforma?lang=tr")->assertOk()->getContent();
        $this->assertStringContainsString('data-proforma="'.$r->id.'"', $html);
        $this->assertSame(count($nights) * 2, substr_count($html, 'data-proforma-expected'));
        $balance = $roomTotal + $fixedTotal - 300;
        $this->assertStringContainsString('data-proforma-balance>'.number_format($balance, 2, ',', '.').'<', $html);
        $this->assertStringContainsString('Proforma — mali değeri yoktur', $html);
        $this->assertStringContainsString('Sayın '.e($r->profile->display_name).', iyi tatiller.', $html);
        $this->assertSame(1, DB::table('pms_documents')->where('documentable_id', $r->id)->where('type', 'information_folio')->count());
        // Fatura serisinden numara almaz
        $this->assertSame(0, DB::table('pms_invoices')->where('folio_id', $folio->id)->count());
        $this->actingAs($admin)->get("/reservations/{$r->id}")->assertOk()->assertSee('data-proforma-link', false);

        // Yetkisiz: 403; ayar kapalı: 404 ve düğme yok
        $this->actingAs($this->user('KAT', 'HKA'))->get("/reservations/{$r->id}/proforma")->assertForbidden();
        GlobalSettings::save($this->property, 'billing', ['proforma_invoice' => false], null);
        $this->actingAs($admin)->get("/reservations/{$r->id}/proforma")->assertNotFound();
        $this->actingAs($admin)->get("/reservations/{$r->id}")->assertOk()->assertDontSee('data-proforma-link', false);
    }
}
