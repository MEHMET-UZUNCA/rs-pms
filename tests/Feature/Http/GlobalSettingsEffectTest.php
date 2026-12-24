<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\RegistrationCardService;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/** docs/29 §2: Genel ayarlar ekranındaki her alanın işlevi var; işlevi olmayanlar kaldırıldı, kayıtlı değerleri korunur. */
class GlobalSettingsEffectTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user);
    }

    private function set(string $group, array $values): void
    {
        GlobalSettings::save($this->property, $group, $values, null);
    }

    private function paymentCode(string $kind): int
    {
        return (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', $kind)
            ->where('is_active', true)->where('disabled_in_payments', false)->orderBy('id')->value('id');
    }

    private function pay(string $kind, array $extra = [])
    {
        return $this->post('/folios/payments', $extra + ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->paymentCode($kind), 'amount' => '100']);
    }

    public function test_every_field_on_the_screen_is_read_by_the_application(): void
    {
        $source = collect([app_path(), resource_path('views')])->flatMap(fn ($d) => File::allFiles($d))
            ->reject(fn ($f) => $f->getFilename() === 'GlobalSettings.php')->map(fn ($f) => $f->getContents())->implode("\n");
        $dead = [];
        foreach (GlobalSettings::GROUPS as $group => $fields) {
            foreach (array_keys($fields) as $field) {
                // Early Arrival / Late Departure alanları türle birlikte okunur: $type.'_code' (davranışları EarlyLateFeeTest'te)
                $typed = $group === 'early_late' && str_contains($source, "\$type.'".preg_replace('/^(early_arrival|late_departure)/', '', $field)."'");
                if (! $typed && ! preg_match('/[\'"]'.$field.'[\'"]/', $source)) {
                    $dead[] = $group.'.'.$field;
                }
            }
        }
        $this->assertSame([], $dead);
    }

    public function test_removed_fields_keep_their_stored_value(): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => 'global.billing'], ['value' => json_encode(['max_open_windows' => 4, 'petty_cash_receipt' => true]), 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/settings/general?tab=billing')->assertOk()->assertDontSee('max_open_windows')->assertSee('name="payment_receipts"', false);
        $this->set('billing', ['petty_cash_receipt' => false]);
        $stored = json_decode(DB::table('pms_settings')->where('property_id', $this->property)->where('key', 'global.billing')->value('value'), true);
        $this->assertSame([4, false], [$stored['max_open_windows'], $stored['petty_cash_receipt']]);
    }

    public function test_payment_receipt(): void
    {
        $this->pay('cash', ['currency_code' => 'EUR', 'amount' => '50'])->assertSessionHas('status')->assertSessionHas('payment_receipt');
        $p = DB::table('pms_postings')->where('foreign_currency', 'EUR')->sole();
        $this->get("/folios/reservations/{$this->res->id}")->assertSee('data-payment-receipt-link', false);
        $this->get("/folios/postings/{$p->id}/receipt")->assertOk()->assertSee('data-payment-receipt', false)->assertSee('50,00 EUR')->assertSee('1.950,00 TRY')->assertSee('Amount received');
        $charge = DB::table('pms_postings')->where('folio_id', $p->folio_id)->where('kind', 'charge')->value('id');
        $this->get("/folios/postings/{$charge}/receipt")->assertNotFound();
        $this->set('billing', ['payment_receipts' => false]);
        $this->get("/folios/postings/{$p->id}/receipt")->assertNotFound();
        $this->pay('cash')->assertSessionHas('status')->assertSessionMissing('payment_receipt');
        $this->get("/folios/reservations/{$this->res->id}")->assertDontSee('data-payment-receipt-link', false);
    }

    public function test_foreign_currency_credit_cards_can_be_refused(): void
    {
        $this->pay('card', ['currency_code' => 'EUR'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->set('billing', ['foreign_currency_cards' => false]);
        $count = DB::table('pms_postings')->count();
        $this->pay('card', ['currency_code' => 'EUR'])->assertSessionHasErrors('currency_code');
        $this->assertSame($count, DB::table('pms_postings')->count());
        $this->pay('card')->assertSessionHasNoErrors();
        $this->pay('cash', ['currency_code' => 'EUR'])->assertSessionHasNoErrors();
    }

    public function test_telephone_details_on_folio_and_invoice(): void
    {
        $folio = app(FolioService::class)->window($this->res, 1);
        $code = TransactionCode::where('property_id', $this->property)->where('code', '510')->firstOrFail();
        app(PostingService::class)->charge($folio, $code, 25, 1, 'Tel 05321112233 03:12');
        app(PostingService::class)->charge($folio, $code, 5, 1, 'Tel aviv salatası');
        $url = "/folios/{$folio->id}/print";
        $this->get($url)->assertSee('Tel 05321112233 03:12')->assertSee('data-phone-details', false);
        $this->get($url.'?phone=0')->assertDontSee('05321112233')->assertSee('Tel aviv salatası')->assertSee('25,00');
        $this->set('billing', ['telephone_details_on_invoice' => false]);
        $this->get($url)->assertDontSee('05321112233');
        $this->get($url.'?phone=1')->assertSee('05321112233');
        $this->post("/folios/{$folio->id}/invoice", ['bill_to_name' => 'Ahmet Yılmaz'])->assertSessionMissing('error');
        $invoice = DB::table('pms_invoices')->latest('id')->value('id');
        $this->get("/invoices/{$invoice}")->assertOk()->assertDontSee('05321112233');
        $this->get("/invoices/{$invoice}?phone=1")->assertSee('05321112233');
        $this->assertSame(1, DB::table('pms_invoice_lines')->where('invoice_id', $invoice)->where('description', 'Tel 05321112233 03:12')->count());   // kayıt değişmez
    }

    private function account(): object
    {
        $id = app(ArService::class)->saveAccount($this->property, ['profile_id' => $this->res->profile_id, 'name' => 'Cari Deneme', 'account_number' => 'CD1', 'currency_code' => 'TRY',
            'ar_account_type_id' => DB::table('pms_ar_account_types')->where('property_id', $this->property)->value('id'), 'payment_terms_days' => 30, 'status' => 'active'], null, null);

        return DB::table('pms_ar_accounts')->find($id);
    }

    public function test_ar_payment_receipt_and_manual_postings(): void
    {
        $a = $this->account();
        $url = "/accounts-receivable/{$a->id}";
        $this->get($url)->assertSee('/charges', false);
        $this->post($url.'/charges', ['amount' => '300', 'reference' => 'Elle'])->assertSessionHas('status');
        $this->post($url.'/payments', ['transaction_code_id' => $this->paymentCode('bank_transfer'), 'amount' => '120'])->assertSessionHas('ar_payment_receipt');
        $payment = DB::table('pms_ar_payments')->where('ar_account_id', $a->id)->value('id');
        $this->get("{$url}/payments/{$payment}/receipt")->assertOk()->assertSee('120,00 TRY')->assertSee('CD1');
        $this->set('ar', ['print_payment_receipt' => false, 'create_new_invoice' => false]);
        $this->get("{$url}/payments/{$payment}/receipt")->assertNotFound();
        $this->post($url.'/payments', ['transaction_code_id' => $this->paymentCode('bank_transfer'), 'amount' => '10'])->assertSessionHas('status')->assertSessionMissing('ar_payment_receipt');
        $this->get($url)->assertOk()->assertDontSee('data-ar-receipt-link', false)->assertDontSee('/charges', false);
        $this->post($url.'/charges', ['amount' => '50', 'reference' => 'Elle'])->assertSessionHas('error');
        $this->assertSame(1, DB::table('pms_ar_invoices')->where('ar_account_id', $a->id)->count());
    }

    public function test_imbalance_check_is_off_until_the_hotel_turns_it_on(): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => 'global.night_audit'], ['value' => json_encode(['check_imbalance' => true]), 'created_at' => now(), 'updated_at' => now()]);
        $folio = app(FolioService::class)->window($this->res, 1);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['status' => 'checked_out']);
        DB::table('pms_folios')->where('id', $folio->id)->update(['balance' => 75, 'status' => 'closed']);
        $audit = app(NightAuditService::class);
        $this->assertArrayNotHasKey('imbalance_accounts', $audit->preview($this->property));   // eski kayıtlı "açık" değer kapanışı durdurmaz
        $this->get('/night-audit')->assertOk()->assertDontSee('Checked-out accounts with an open balance');
        $this->set('night_audit', ['check_imbalance_accounts' => true]);
        $check = $audit->preview($this->property)['imbalance_accounts'];
        $this->assertSame(['block', [$folio->folio_number]], [$check['severity'], $check['items']->pluck('folio_number')->all()]);
        $this->get('/night-audit')->assertOk()->assertSee('data-check="imbalance_accounts"', false)->assertSee('75,00');
        DB::table('pms_folios')->where('id', $folio->id)->update(['balance' => 0]);
        $this->assertCount(0, $audit->preview($this->property)['imbalance_accounts']['items']);
    }

    public function test_hiding_more_fields_keeps_the_values(): void
    {
        $id = $this->res->profile_id;
        DB::table('pms_profiles')->where('id', $id)->update(['no_mailing' => true, 'wedding_date' => '2010-05-05']);
        $this->get("/profiles/{$id}/edit")->assertSee('name="no_mailing"', false);
        $this->set('profile', ['show_more_fields' => false]);
        $this->get("/profiles/{$id}/edit")->assertOk()->assertDontSee('name="no_mailing"', false)->assertDontSee('name="wedding_date"', false);
        $this->put("/profiles/{$id}", ['last_name' => 'Yılmaz', 'first_name' => 'Ahmet', 'position' => 'Müdür', 'active' => 1, 'duplicates_confirmed' => 1])->assertSessionHasNoErrors();
        $p = DB::table('pms_profiles')->find($id);
        $this->assertSame(['Müdür', true, '2010-05-05'], [$p->position, (bool) $p->no_mailing, substr($p->wedding_date, 0, 10)]);
        $this->set('profile', ['no_mailing_on_new_profile' => true]);
        $this->post('/profiles/new/individual', ['last_name' => 'Yepyeni', 'active' => 1, 'duplicates_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertTrue((bool) DB::table('pms_profiles')->where('last_name', 'Yepyeni')->value('no_mailing'));
    }

    public function test_startup_language_first_day_of_week_and_hotel_details(): void
    {
        $header = fn () => preg_match('/data-day-calendar.*?<thead><tr>(.*?)<\/tr>/s', $this->get('/settings/day-types?year=2026')->assertOk()->getContent(), $m) ? strip_tags($m[1]) : '';
        $this->assertStringStartsWith('Mo', $header());
        $this->set('generic', ['startup_language' => 'tr', 'first_day_of_week' => '7', 'bank_iban' => 'TR00 TEST', 'fax' => '+90 1']);
        $this->assertStringStartsWith('Su', $header());
        $vars = app(RegistrationCardService::class)->vars($this->res);
        $this->assertSame(['TR00 TEST', '+90 1', ''], [$vars['bank_iban'], $vars['hotel_fax'], $vars['bank_name']]);
        $this->assertSame([], array_diff(RegistrationCardService::FIELDS, array_keys($vars)));
        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get('/login')->assertOk()->assertSee('<html lang="tr"', false);
        $this->set('generic', ['startup_language' => 'en']);
        $this->get('/login')->assertSee('<html lang="en"', false);
    }
}
