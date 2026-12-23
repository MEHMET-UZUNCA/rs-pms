<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reservations\Models\Reservation;
use App\Mail\StatementMail;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Domain\DomainTestCase;

/** Cari hesaplar (Fidelio Accounts Receivable): şehir hesabı, tahsilat dağıtımı, iptal, elle borç, ekstre, hatırlatma, yaşlandırma. */
class AccountsReceivableTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function company(): int
    {
        return (int) DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Kıbrıs Tur Ltd',
            'display_name' => 'Kıbrıs Tur Ltd', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function cityLedger(): int
    {
        return (int) TransactionCode::where('property_id', $this->property)->where('payment_kind', 'city_ledger')->value('id');
    }

    /**
     * Suite8 4610 A/R Aging Report - 30 (alfabetik) ve 4609 (hesap türüne göre gruplu, tür başına toplam): aynı 30 günlük dönemler;
     * bakiyesi 0 hesap listelenmez; türsüz hesap en sonda.
     */
    public function test_ar_aging_alphabetical_and_by_account_type(): void
    {
        $ar = app(ArService::class);
        $type = fn (string $code, string $name) => DB::table('pms_ar_account_types')->where('property_id', $this->property)->where('code', $code)->value('id')
            ?? DB::table('pms_ar_account_types')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        $open = function (string $name, ?int $typeId, float $amount, string $date) use ($ar) {
            $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => $name, 'display_name' => $name,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('pms_ar_accounts')->insertGetId(['property_id' => $this->property, 'ar_account_type_id' => $typeId, 'account_number' => 'T'.$profile,
                'profile_id' => $profile, 'name' => $name, 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
            if ($amount) {
                $ar->manualCharge(DB::table('pms_ar_accounts')->find($id), $amount, $date, 'test', null);
            }
        };
        [$ta, $cmp] = [$type('TAG', 'Acenta'), $type('CMP', 'Şirket')];
        $c = 'CMP '.DB::table('pms_ar_account_types')->where('id', $cmp)->value('name');
        $open('Zeta Tur', $ta, 300, '2026-09-01');
        $open('Alfa Ltd', $cmp, 200, '2026-11-20');
        $open('Beta Ltd', $cmp, 100, '2026-09-01');
        $open('Sıfır Ltd', $cmp, 0, '2026-11-20');
        $open('Türsüz', null, 50, '2026-11-20');
        $property = Property::query()->findOrFail($this->property);
        $f = ['from' => CarbonImmutable::parse('2026-12-01'), 'to' => CarbonImmutable::parse('2026-12-01')];

        $alpha = app(ReportBuilder::class)->run('ar_aging', $property, $f);
        $names = collect($alpha['rows'])->pluck('name')->intersect(['Zeta Tur', 'Alfa Ltd', 'Beta Ltd', 'Sıfır Ltd', 'Türsüz'])->values()->all();
        $this->assertSame(['Alfa Ltd', 'Beta Ltd', 'Türsüz', 'Zeta Tur'], $names, 'alfabetik, bakiyesi 0 yok');
        $this->assertArrayNotHasKey('group', $alpha);

        $byType = app(ReportBuilder::class)->run('ar_aging_by_type', $property, $f);
        $this->assertSame('account_type', $byType['group']['by']);
        $order = collect($byType['rows'])->whereIn('name', ['Zeta Tur', 'Alfa Ltd', 'Beta Ltd', 'Türsüz'])->map(fn ($r) => $r['account_type'].'|'.$r['name'])->values()->all();
        $this->assertSame([$c.'|Alfa Ltd', $c.'|Beta Ltd', 'TAG Acenta|Zeta Tur', '|Türsüz'], $order, 'türe göre, tür içinde alfabetik, türsüz sonda');
        $this->assertSame(collect($alpha['rows'])->sum('total'), collect($byType['rows'])->sum('total'));
        $this->assertEquals($alpha['totals'], $byType['totals']);

        $html = $this->actingAs($this->user)->get('/reports?r=ar_aging_by_type&show=1&from=01.12.2026')->assertOk()
            ->assertSee('<span class="font-mono text-[12px] text-muted" data-report-number>4609</span>', false)->assertSee('data-report-group="'.$c.'"', false)->getContent();
        preg_match('/data-report-subtotal="'.preg_quote($c, '/').'">(.*?)<\/tr>/s', $html, $m);
        $this->assertStringContainsString('300,00', $m[1] ?? '', 'CMP ara toplamı 200 + 100');
        $this->actingAs($this->user)->get('/reports?r=ar_aging&show=1&from=01.12.2026')->assertOk()->assertSee('4610 '.__('pms.reports.r.ar_aging'));
    }

    public function test_city_ledger_payment_creates_ar_invoice_with_auto_account_and_checkout(): void
    {
        $r = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
        $company = $this->company();
        $r->update(['company_profile_id' => $company]);
        $w1 = Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->charge($w1, TransactionCode::where('property_id', $this->property)->where('code', '400')->firstOrFail(), 500);
        $balance = (float) $r->folios()->where('status', 'open')->sum('balance');

        $this->actingAs($this->user)->get("/folios/reservations/{$r->id}")->assertOk()->assertSee('data-ar-account', false);
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $this->cityLedger(), 'amount' => $balance])
            ->assertSessionHas('status');
        $account = DB::table('pms_ar_accounts')->where('profile_id', $company)->first();   // otomatik açıldı (Account automatic creation)
        $this->assertNotNull($account);
        $this->assertSame('CMP', DB::table('pms_ar_account_types')->where('id', $account->ar_account_type_id)->value('code'));
        $inv = DB::table('pms_ar_invoices')->where('ar_account_id', $account->id)->first();
        $this->assertEqualsWithDelta($balance, (float) $inv->open_amount, 0.001);
        $this->assertSame(CarbonImmutable::parse('2026-12-01')->addDays((int) $account->payment_terms_days)->toDateString(), (string) $inv->due_date);
        $this->assertEqualsWithDelta(0.0, (float) $r->folios()->where('status', 'open')->sum('balance'), 0.001);
        $this->actingAs($this->user)->post("/folios/reservations/{$r->id}/check-out")->assertSessionHas('status');
        $this->assertSame('checked_out', $r->fresh()->status);
    }

    public function test_credit_limit_and_hold_block_city_ledger(): void
    {
        $company = $this->company();
        $acc = DB::table('pms_ar_accounts')->find(app(ArService::class)->saveAccount($this->property, ['profile_id' => $company, 'name' => 'Kıbrıs Tur Ltd',
            'payment_terms_days' => 30, 'currency_code' => 'TRY', 'status' => 'active', 'credit_limit' => 100], null, null));
        $r = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
        GlobalSettings::save($this->property, 'ar', ['check_credit_limit_on_checkout' => true], null);
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $this->cityLedger(), 'amount' => 250, 'ar_account_id' => $acc->id])
            ->assertSessionHas('error');
        $this->assertSame(0, DB::table('pms_ar_invoices')->count());
        $this->assertSame(0, DB::table('pms_postings')->where('transaction_code_id', $this->cityLedger())->count());   // ödeme de geri alındı
        DB::table('pms_ar_accounts')->where('id', $acc->id)->update(['credit_limit' => null, 'status' => 'on_hold']);
        $this->actingAs($this->user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $this->cityLedger(), 'amount' => 250, 'ar_account_id' => $acc->id])
            ->assertSessionHas('error');
    }

    /** Geçmiş tarihli yaşlandırma o güne kadarki faturalar / tahsilatlarla; eksi elle borç (alacak düzeltmesi) bakiye, yaşlandırma ve ekstrede aynı. */
    public function test_aging_as_of_past_date_and_negative_adjustment(): void
    {
        $acc = DB::table('pms_ar_accounts')->find(app(ArService::class)->saveAccount($this->property, ['profile_id' => $this->company(), 'name' => 'Geçmiş Ltd',
            'status' => 'active', 'payment_terms_days' => 30, 'currency_code' => 'TRY'], null, null));
        $ar = app(ArService::class);
        $ar->manualCharge($acc, 1000, '2026-09-01', 'Eylül', null);
        $ar->manualCharge($acc, 500, '2026-11-25', 'Kasım', null);
        $ar->manualCharge($acc, -200, '2026-11-26', 'Düzeltme', null);
        $code = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $ar->payment($acc, $code, 300, '2026-11-30', 'EFT', null);

        $this->assertSame(1000.0, $ar->balance((int) $acc->id));
        $st = $ar->statement((int) $acc->id, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-12-01'));
        $this->assertSame(1000.0, $st['closing']);
        $this->assertSame(1000.0, $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-12-01'))['total']);

        // 20.11: yalnız Eylül faturası (vadesi 01.10, 50 gün geçmiş); 27.11: Kasım faturası ve düzeltme de var, tahsilat yok
        $this->assertSame([1000.0, 1000.0], [$ar->aging((int) $acc->id, CarbonImmutable::parse('2026-11-20'))['d60'], $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-11-20'))['total']]);
        $nov27 = $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-11-27'));
        $this->assertSame([300.0, 1000.0, 0.0, 1300.0], [$nov27['current'], $nov27['d60'], $nov27['unallocated'], $nov27['total']]);
    }

    /** HATA-110: eksi elle borç (alacak) ve dağıtılmamış tahsilat liste, bakiye, yaşlandırma, ekstre ve kredi limitinde aynı (QAR73032: −250). */
    public function test_negative_manual_entry_counts_everywhere(): void
    {
        $acc = DB::table('pms_ar_accounts')->find(app(ArService::class)->saveAccount($this->property, ['profile_id' => $this->company(), 'name' => 'Alacaklı Ltd',
            'status' => 'active', 'payment_terms_days' => 30, 'currency_code' => 'TRY', 'credit_limit' => 100], null, null));
        $ar = app(ArService::class);
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/charges", ['amount' => '-200,00', 'reference' => 'Alacak düzeltmesi', 'document_date' => '01.11.2026'])
            ->assertSessionHasNoErrors();
        // sıfır tutar ("0,00" / "-0") elle borç olarak yazılmaz
        foreach (['0,00', '-0'] as $zero) {
            $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/charges", ['amount' => $zero, 'reference' => 'Sıfır'])->assertSessionHasErrors('amount');
        }
        $this->assertSame(0, DB::table('pms_ar_invoices')->where('ar_account_id', $acc->id)->where('reference', 'Sıfır')->count());
        // HATA-135: ekran iletiyi kendi kutusunda gösterir; genel kutu yinelemez (ileti bir kez)
        $html = $this->actingAs($this->user)->from("/accounts-receivable/{$acc->id}")->followingRedirects()
            ->post("/accounts-receivable/{$acc->id}/charges", ['amount' => '0,00', 'reference' => 'Sıfır'])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, e(__('pms.billing.err_zero_amount', ['attribute' => __('pms.billing.amount')]))));
        $this->assertStringNotContainsString('data-validation-errors', $html);
        $code = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments", ['transaction_code_id' => $code, 'amount' => '50,00', 'reference' => 'EFT'])
            ->assertSessionHasNoErrors();
        // eski kayıt: eksi elle borç "paid" durumuyla kalmış (göçten önce yazılmış) — yine sayılır
        DB::table('pms_ar_invoices')->where('ar_account_id', $acc->id)->update(['status' => 'paid']);

        $st = $ar->statement((int) $acc->id, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
        $aging = $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-12-01'));
        $this->assertSame([-250.0, -250.0, -250.0, -200.0], [$st['closing'], $ar->balance((int) $acc->id), $aging['total'], $aging['current']]);
        // Suite8: alacak Alacak sütununda pozitif (Borç'ta eksi değil); yürüyen bakiye aynı
        $this->assertSame([[0.0, 200.0, -200.0], [0.0, 50.0, -250.0]], $st['lines']->map(fn ($l) => [$l->debit, $l->credit, $l->balance])->all());
        $this->assertSame([-200.0, -200.0], [$ar->aging((int) $acc->id, CarbonImmutable::parse('2026-11-30'))['total'],   // tahsilat 01.12'de
            $ar->statement((int) $acc->id, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-30'))['closing']]);
        $this->actingAs($this->user)->get('/accounts-receivable')->assertOk()->assertSee('-250,00')->assertDontSee('-50,00');
        // kredi limiti alacağı da sayar: 100 limitli hesaba 340 TL şehir hesabı (−250 + 340 = 90) geçer, 360 TL geçmez
        GlobalSettings::save($this->property, 'ar', ['check_credit_limit_on_checkout' => true], null);
        $transfer = fn (float $amount) => app(PostingService::class)->payment(Folio::query()->firstOrFail(), TransactionCode::find($this->cityLedger()), $amount);
        try {
            $ar->cityLedger($acc, $transfer(360), 'CL', null);
            $this->fail('limit aşılmalıydı');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($acc->account_number, $e->getMessage());
        }
        $this->assertGreaterThan(0, $ar->cityLedger($acc, $transfer(340), 'CL', null));
        $this->assertSame(90.0, $ar->balance((int) $acc->id));
    }

    /** EKSIK-111: dağıtılmamış tahsilat ve açık alacak sonraki faturaya uygulanır; geri alınabilir; hatırlatma mektubu alacakları gösterir. */
    public function test_unapplied_payment_and_credit_apply_to_later_invoice(): void
    {
        $acc = DB::table('pms_ar_accounts')->find(app(ArService::class)->saveAccount($this->property, ['profile_id' => $this->company(), 'name' => 'Uygula Ltd',
            'status' => 'active', 'payment_terms_days' => 10, 'currency_code' => 'TRY'], null, null));
        $ar = app(ArService::class);
        $code = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $credit = $ar->manualCharge($acc, -200, '2026-10-01', 'İade faturası', null);
        $pay = $ar->payment($acc, $code, 100, '2026-10-05', 'Avans', null);   // fatura yok: dağıtılmamış
        $old = $ar->manualCharge($acc, 300, '2026-10-20', 'Ekim', null);       // sonraki fatura, vadesi 30.10 (geçmiş)
        $later = $ar->manualCharge($acc, 500, '2026-11-25', 'Kasım', null);

        // Hatırlatma: vadesi geçmiş fatura, alacak ve avans, net
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/reminder")->assertOk()->assertSee('data-reminder-credits', false)
            ->assertSee('İade faturası')->assertSee('-200,00')->assertSee('-100,00')->assertSee('Net amount due')->assertSee('0,00 TRY');

        $page = $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertOk()->assertSee('data-ar-apply-credit', false);
        // tahsilat seçilen sonraki faturaya
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments/{$pay}/allocate", ['invoices' => [$later]])->assertSessionHas('status');
        // alacak işaretsiz: en eski açık faturaya (300), kalan 0
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/credits/{$credit}/apply")->assertSessionHas('status', 'Credit applied: 200,00.');
        $open = fn ($id) => (float) DB::table('pms_ar_invoices')->where('id', $id)->value('open_amount');
        $this->assertSame([0.0, 100.0, 400.0], [$open($credit), $open($old), $open($later)]);
        $this->assertSame(['paid', 'partially_paid'], [DB::table('pms_ar_invoices')->where('id', $credit)->value('status'), DB::table('pms_ar_invoices')->where('id', $old)->value('status')]);
        $this->assertSame(500.0, $ar->balance((int) $acc->id));
        $aging = $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-12-01'));
        $this->assertSame([500.0, 400.0, 100.0, 0.0], [$aging['total'], $aging['current'], $aging['d60'], $aging['unallocated']]);
        $past = $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-11-30'));   // uygulamalar 01.12'de: o gün alacak ve avans açık
        $this->assertSame([500.0, -100.0], [$past['total'], $past['unallocated']]);
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/credits/{$credit}/apply")->assertSessionHas('error');   // açık alacak kalmadı

        // geri alma: alacak yeniden açılır
        $x = DB::table('pms_ar_allocations')->where('credit_ar_invoice_id', $credit)->value('id');
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertOk()->assertSee('data-ar-allocations', false)->assertSee('Credit 01.10.2026');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/allocations/{$x}/cancel")->assertSessionHas('status');
        $this->assertSame([-200.0, 300.0, 'open'], [$open($credit), $open($old), DB::table('pms_ar_invoices')->where('id', $credit)->value('status')]);
        $this->assertSame(500.0, $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-12-01'))['total']);
    }

    /** Düşük (c): ekstredeki yaşlandırma eşlenmemiş tahsilatı da gösterir, dönem sonuna göredir; toplamı kapanış bakiyesine eşit. */
    public function test_statement_aging_includes_unallocated_payment_and_matches_closing(): void
    {
        $company = $this->company();
        $this->actingAs($this->user)->post('/accounts-receivable', ['profile_id' => $company, 'name' => 'Kıbrıs Tur Ltd', 'status' => 'active', 'payment_terms_days' => 30,
            'currency_code' => 'TRY', 'credit_limit' => '50.000,00'])->assertSessionHasNoErrors();
        $acc = DB::table('pms_ar_accounts')->where('profile_id', $company)->firstOrFail();
        app(ArService::class)->manualCharge($acc, 1000, '2026-09-01', 'Opening', null);
        $bank = TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments", ['transaction_code_id' => $bank, 'amount' => '1.500,00'])->assertSessionHas('status');

        $page = $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/statement?from=01.08.2026&to=01.12.2026")->assertOk();
        $page->assertSee('Unallocated -500,00')->assertSee('data-aging-total>Balance -500,00', false);
        $this->assertSame(-500.0, (float) DB::table('pms_ar_statements')->where('ar_account_id', $acc->id)->value('closing_balance'));

        // Dönem sonu tahsilattan önceyse yaşlandırma da o güne göre: tahsilat yok, 1.000 açık
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/statement?from=01.08.2026&to=30.09.2026")->assertOk()
            ->assertDontSee('Unallocated')->assertSee('data-aging-total>Balance 1.000,00', false);
    }

    public function test_screens_payment_allocation_reverse_statement_reminder_and_aging(): void
    {
        $company = $this->company();
        $this->actingAs($this->user)->post('/accounts-receivable', ['profile_id' => $company, 'name' => 'Kıbrıs Tur Ltd', 'status' => 'active', 'payment_terms_days' => 30,
            'currency_code' => 'TRY', 'credit_limit' => '50.000,00'])->assertSessionHasNoErrors();
        $acc = DB::table('pms_ar_accounts')->where('profile_id', $company)->firstOrFail();
        $this->assertSame(50000.0, (float) $acc->credit_limit);
        // Noktalı ondalık yazılan limit yüz katına çıkmaz (eskiden 1500.50 → 150050)
        $this->actingAs($this->user)->put('/accounts-receivable/'.$acc->id, ['profile_id' => $company, 'name' => 'Kıbrıs Tur Ltd', 'status' => 'active', 'payment_terms_days' => 30,
            'currency_code' => 'TRY', 'credit_limit' => '1500.50'])->assertSessionHasNoErrors();
        $this->assertSame(1500.5, (float) DB::table('pms_ar_accounts')->where('id', $acc->id)->value('credit_limit'));
        DB::table('pms_ar_accounts')->where('id', $acc->id)->update(['credit_limit' => 50000]);
        $acc = DB::table('pms_ar_accounts')->where('id', $acc->id)->first();
        $ar = app(ArService::class);
        $old = $ar->manualCharge($acc, 1000, '2026-09-01', 'Fidelio opening balance', null);   // vadesi çok geçmiş
        $new = $ar->manualCharge($acc, 600, '2026-11-20', 'November', null);
        $this->actingAs($this->user)->get('/accounts-receivable')->assertOk()->assertSee('Kıbrıs Tur Ltd')->assertSee('1.600,00');
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertOk()->assertSee('data-ar-aging', false)->assertSee('Fidelio opening balance');

        $cash = TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments", ['transaction_code_id' => $cash, 'amount' => '1.200,00', 'reference' => 'EFT 123'])->assertSessionHas('status');
        $this->assertSame(['paid', 0.0], [DB::table('pms_ar_invoices')->where('id', $old)->value('status'), (float) DB::table('pms_ar_invoices')->where('id', $old)->value('open_amount')]);
        $this->assertSame(['partially_paid', 400.0], [DB::table('pms_ar_invoices')->where('id', $new)->value('status'), (float) DB::table('pms_ar_invoices')->where('id', $new)->value('open_amount')]);
        $this->assertSame(400.0, $ar->balance((int) $acc->id));

        $pay = DB::table('pms_ar_payments')->where('ar_account_id', $acc->id)->first();
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments/{$pay->id}/cancel")->assertSessionHas('status');
        $this->assertSame(1600.0, $ar->balance((int) $acc->id));
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments/{$pay->id}/cancel")->assertSessionHas('error');   // ikinci kez olmaz

        $aging = $ar->aging((int) $acc->id, CarbonImmutable::parse('2026-12-01'));
        $this->assertSame([600.0, 1000.0], [$aging['current'], $aging['d90']]);   // Kasım vadesi gelmemiş; Eylül faturasının vadesi (01.10) 61 gün geçmiş

        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/statement?from=01.08.2026&to=01.12.2026")->assertOk()->assertSee('data-statement', false)->assertSee('1.600,00');
        $this->assertSame(1, DB::table('pms_ar_statements')->where('ar_account_id', $acc->id)->count());
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/reminder")->assertOk()->assertSee('data-reminder', false)->assertSee('1.000,00');
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}/reminder");
        $this->assertSame(2, (int) DB::table('pms_ar_reminders')->where('ar_account_id', $acc->id)->max('level'));
        $this->actingAs($this->user)->get('/reports?r=ar_aging&show=1')->assertOk()->assertSee('Kıbrıs Tur Ltd');

        // Ekstre e-postası
        Mail::fake();
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/statement/send")->assertSessionHas('error');   // adres yok
        DB::table('pms_ar_accounts')->where('id', $acc->id)->update(['statement_email' => 'muhasebe@kibristur.test']);
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/statement/send", ['from' => '01.08.2026', 'to' => '01.12.2026'])->assertSessionHas('status');
        // HATA-69: ek kendi başına açılan ekstre (araç çubuğu / betik / iç adres yok); metin müşteriye ve döneme göre
        Mail::assertSent(StatementMail::class, function ($m) {
            $this->assertStringContainsString('data-statement', $m->document);
            $this->assertStringContainsString('1.600,00', $m->document);
            foreach (['<script', 'class="bar"', 'data-close', '/accounts-receivable/', 'window.print'] as $bad) {
                $this->assertStringNotContainsString($bad, $m->document);
            }
            $this->assertStringContainsString('01.08.2026 – 01.12.2026', $m->bodyText);
            $this->assertStringEndsWith('.html', $m->fileName);

            return $m->hasTo('muhasebe@kibristur.test');
        });
        $this->assertNotNull(DB::table('pms_ar_statements')->where('ar_account_id', $acc->id)->whereNotNull('sent_at')->value('id'));

        // Düşük (a): "Ekstreyi gönder" düğmesinin kopyaladığı alanlar hem tarih formunda hem e-posta formunda aynı adla var; satır içi onclick yok
        $html = $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertOk()->getContent();
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xp = new \DOMXPath($doc);
        $button = $xp->query('//button[@data-copy-fields]')->item(0);
        $this->assertNotNull($button);
        $this->assertFalse($button->hasAttribute('onclick'));
        $target = $button->getAttribute('form');
        foreach (explode(',', $button->getAttribute('data-copy-fields')) as $name) {
            $this->assertSame(1, $xp->query("ancestor::form//input[@name='{$name}']", $button)->length, "tarih formunda {$name} yok");
            $this->assertSame(1, $xp->query("//form[@id='{$target}']//input[@name='{$name}']")->length, "e-posta formunda {$name} yok");
        }
    }

    public function test_ar_payments_count_in_cashier_closing(): void
    {
        $company = $this->company();
        $ar = app(ArService::class);
        $acc = DB::table('pms_ar_accounts')->find($ar->saveAccount($this->property, ['profile_id' => $company, 'name' => 'Kıbrıs Tur Ltd', 'payment_terms_days' => 30,
            'currency_code' => 'TRY', 'status' => 'active'], null, null));
        $ar->manualCharge($acc, 900, '2026-11-01', 'Opening', null);
        $cash = TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'cash')->value('id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments", ['transaction_code_id' => $cash, 'amount' => '900'])->assertSessionHas('status');
        $cashiers = app(CashierService::class);
        $shift = $cashiers->shiftFor($this->property, $this->user);
        $this->assertSame(900.0, $cashiers->totals($shift)->firstWhere('transaction_code_id', $cash)->system_amount);   // kasa kapanışında
        $pay = DB::table('pms_ar_payments')->where('ar_account_id', $acc->id)->first();
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments/{$pay->id}/cancel")->assertSessionHas('status');
        $this->assertSame(0.0, $cashiers->totals($shift)->firstWhere('transaction_code_id', $cash)->system_amount);   // iptal aynı vardiyada eksi
        $this->actingAs($this->user)->get('/reports?r=cashier&show=1')->assertOk()->assertSee('(A/R)');
    }
}
