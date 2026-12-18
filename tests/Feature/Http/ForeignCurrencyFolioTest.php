<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 döviz: döviz fiyatlı gece günün fiyat kodu kuruyla yazılır, dövizle kapanan folyoda kur farkı (550) otomatik, folyo / fatura dövizde basım. */
class ForeignCurrencyFolioTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $type = $this->roomType('DBL', 2);
        $rate = $this->rateCode('EURO', ['currency_code' => 'EUR']);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-01-01', 'date_to' => '2027-12-31', 'price_2' => 100]);
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue', 'departures_pending' => 'continue'], null);

        $svc = app(ReservationService::class);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Döviz, Misafir', 'nationality_code' => 'DE']);
        $r = $svc->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $type, 'rate_code_id' => $rate,
            'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-03', 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'FX1', 'name' => 'x']),
            'source_code_id' => DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'FX1', 'name' => 'x']),
        ]);
        $svc->assignRoom($r, Room::query()->where('number', 'DBL1')->firstOrFail());
        $this->res = $svc->checkIn($r->fresh());
    }

    private function rate(): void
    {
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'ratecode_rate' => 40, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function folio(): Folio
    {
        return Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
    }

    public function test_foreign_night_posts_at_ratecode_rate_and_foreign_settlement_posts_exchange_difference(): void
    {
        $this->rate();
        app(NightAuditService::class)->run($this->property);
        $room = DB::table('pms_postings')->where('folio_id', $this->folio()->id)->where('kind', 'charge')->sole();
        $this->assertSame([4000.0, 'EUR', 100.0, 40.0], [(float) $room->amount, $room->foreign_currency, (float) $room->foreign_amount, (float) $room->exchange_rate]);
        $this->assertSame(40.0, (float) DB::table('pms_reservation_nights')->where('posted_posting_id', $room->id)->value('exchange_rate'));

        // Döviz bakiyesi kapanmadıkça yazılmaz (kısmi ödeme: 50 EUR kartla, folyo kuru 41 → 2.050 TL)
        $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code('910'),
            'amount' => '50', 'currency_code' => 'EUR'])->assertSessionHas('status', fn ($s) => ! str_contains($s, 'Exchange difference'));
        $this->assertSame(0, DB::table('pms_postings')->where('kind', 'exchange_difference')->count());

        // Kalan 50 EUR: döviz bakiyesi 0, TL bakiyesi -100 → 550 kur farkı +100
        $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code('910'),
            'amount' => '50', 'currency_code' => 'EUR'])->assertSessionHas('status', fn ($s) => str_contains($s, 'Exchange difference posted: 100,00.'));
        $diff = DB::table('pms_postings')->where('kind', 'exchange_difference')->sole();
        $this->assertSame([$this->code('550'), 100.0, 'EUR', 0.0], [(int) $diff->transaction_code_id, (float) $diff->amount, $diff->foreign_currency, (float) $diff->foreign_amount]);
        $this->assertSame(0.0, (float) $this->folio()->fresh()->balance);

        // Otel para biriminde kayıt olan folyoda yazılmaz
        $this->assertNull(app(PostingService::class)->exchangeDifference($this->folio()->fresh(), 'USD'));
    }

    public function test_night_audit_stops_before_room_charges_without_a_rate(): void
    {
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('kur yokken kapanış durmalıydı');
        } catch (NightAuditException $e) {
            $this->assertStringContainsString('EUR', $e->getMessage());
        }
        $this->assertSame(0, DB::table('pms_postings')->where('folio_id', $this->folio()->id)->count());
    }

    public function test_folio_and_invoice_print_in_foreign_currency_with_the_invoice_day_rate(): void
    {
        $this->rate();
        app(NightAuditService::class)->run($this->property);
        $folio = $this->folio();

        $this->actingAs($this->admin)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-folio-currency', false)
            ->assertSee('data-invoice-currency', false)->assertSee('<option value="EUR" selected', false);
        $this->actingAs($this->admin)->get("/folios/{$folio->id}/print?currency=EUR")->assertOk()->assertSee('data-print-rate', false)
            ->assertSee('Exchange rate: 1 EUR = 41,0000 TRY (02.12.2026)')->assertSee('100,00');
        $this->actingAs($this->admin)->get("/folios/{$folio->id}/print?currency=GBP")->assertRedirect();   // kur yok

        $this->actingAs($this->admin)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Döviz, Misafir', 'print_currency' => 'EUR'])->assertRedirect();
        $inv = DB::table('pms_invoices')->where('folio_id', $folio->id)->sole();
        $this->assertSame(['EUR', 41.0, 'TRY', 4000.0], [$inv->print_currency_code, (float) $inv->print_exchange_rate, $inv->currency_code, (float) $inv->total_gross]);

        // Kur sonradan değişse de fatura kendi kuruyla basılır
        DB::table('pms_exchange_rates')->where('currency_code', 'EUR')->update(['posting_rate' => 45]);
        $this->actingAs($this->admin)->get("/invoices/{$inv->id}")->assertOk()->assertSee('data-print-currency', false)
            ->assertSee('Exchange rate: 1 EUR = 41,0000 TRY (02.12.2026)')->assertSee('100,00')->assertDontSee('97,56');   // HATA-121: kaydın kendi EUR tutarı

        // Otel para biriminde kesilen faturada döviz satırı yok
        $this->assertNull(InvoiceService::printRate($this->property, 'TRY'));
    }

    /** HATA-121: EUR faturada satır kendi döviz tutarıyla; kur farkı (550) faturaya girmez (Varsayılan (Suite8)), ödenen ve kalan tutarlı. */
    public function test_invoice_uses_each_posting_foreign_amount_and_leaves_exchange_difference_on_the_folio(): void
    {
        $this->rate();
        app(NightAuditService::class)->run($this->property);
        $folio = $this->folio();
        $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code('910'),
            'amount' => '100', 'currency_code' => 'EUR'])->assertSessionHas('status', fn ($s) => str_contains($s, 'Exchange difference posted: 100,00.'));

        $this->actingAs($this->admin)->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Döviz, Misafir', 'print_currency' => 'EUR'])->assertRedirect();
        $inv = DB::table('pms_invoices')->where('folio_id', $folio->id)->sole();
        $this->assertSame([4000.0, 4000.0], [(float) $inv->total_gross, (float) $inv->total_paid]);
        $this->assertSame(1, DB::table('pms_invoice_lines')->where('invoice_id', $inv->id)->count());
        $this->assertNull(DB::table('pms_postings')->where('kind', 'exchange_difference')->value('invoice_id'));

        $html = $this->actingAs($this->admin)->get("/invoices/{$inv->id}")->assertOk()->assertDontSee('data-balance-due', false)->getContent();
        $this->assertMatchesRegularExpression('/data-print-currency>.*?100,00/s', $html);
        $this->assertStringNotContainsString('97,56', $html);
    }
}
