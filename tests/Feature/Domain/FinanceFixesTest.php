<?php

namespace Tests\Feature\Domain;

use Illuminate\Http\Request;
use App\Http\Controllers\Cashiering\QuickPostingController;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Rates\Models\RateCode;
use App\Domain\NightAudit\Services\DailyStatistics;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\RefundCapService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\LedgerBalanceService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\DepositService;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\MealPlanService;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Kod denetimi finans bulguları (FD-1 … FD-16): her bulgunun kalıcı testi. */
class FinanceFixesTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->admin('ADMIN');
        $this->res = Reservation::query()->whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user);
    }

    private function admin(string $username): User
    {
        $user = User::create(['username' => $username, 'name' => $username, 'email' => strtolower($username).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $user;
    }

    private function window1(): Folio
    {
        return Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
    }

    private function tc(string $code): TransactionCode
    {
        return TransactionCode::query()->findOrFail($this->code($code));
    }

    private function postings(): PostingService
    {
        return app(PostingService::class);
    }

    private function pay(string $code, float $amount, array $extra = [])
    {
        return $this->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code($code), 'amount' => (string) $amount] + $extra);
    }

    private function openShift(User $user): ?object
    {
        return app(CashierService::class)->openShift($this->property, $user);
    }

    private function cash(object $shift, string $currency = 'TRY'): float
    {
        return (float) app(CashierService::class)->totals($shift)->where('currency_code', $currency)->sum('system_amount');
    }

    // ---- 1: çevrilen para kasadan düşer ----

    public function test_voided_payment_leaves_the_shift_total(): void
    {
        $this->pay('900', 1000)->assertSessionHas('status');
        $this->pay('900', 10, ['currency_code' => 'EUR'])->assertSessionHas('status');
        $shift = $this->openShift($this->user);
        $this->assertSame([1000.0, 10.0], [$this->cash($shift), $this->cash($shift, 'EUR')]);

        foreach (Posting::query()->whereNotNull('cashier_shift_id')->get() as $p) {
            $this->post("/folios/postings/{$p->id}/correct")->assertSessionHas('status');
        }
        $this->assertSame([0.0, 0.0], [$this->cash($shift), $this->cash($shift, 'EUR')]);
    }

    public function test_void_after_the_shift_closed_goes_to_the_current_users_open_shift(): void
    {
        $this->pay('900', 1000);
        $payment = Posting::query()->latest('id')->firstOrFail();
        $first = $this->openShift($this->user);
        app(CashierService::class)->close($first, [], null, $this->user->id);
        $other = $this->admin('KASA2');

        $this->actingAs($other)->post("/folios/postings/{$payment->id}/correct")->assertSessionHas('status');

        $this->assertSame(1000.0, $this->cash($first));   // kapanmış vardiya değişmez
        $this->assertSame(-1000.0, $this->cash($this->openShift($other)));
    }

    public function test_void_of_a_transferred_payment_and_of_a_split_paid_out_reaches_the_cash(): void
    {
        $this->pay('900', 1000);
        $copy = $this->postings()->transfer(Posting::query()->latest('id')->firstOrFail(), app(FolioService::class)->window($this->res, 3), $this->user->id);
        $shift = $this->openShift($this->user);
        $this->assertSame(1000.0, $this->cash($shift));
        $this->postings()->reverse($copy, null, null, $this->user->id);
        $this->assertSame(0.0, $this->cash($shift));

        $code = TransactionCode::query()->where('property_id', $this->property)->where('type', 'paid_out')->firstOrFail();
        $paidOut = $this->postings()->charge($this->window1(), $code, 100, 1, null, ['cashier_shift_id' => $shift->id, 'posted_by' => $this->user->id]);
        [$a, $b] = $this->postings()->split($paidOut, 'amount', 30, $this->user->id);
        $this->assertSame(-100.0, $this->cash($shift));
        $this->postings()->reverse($a, null, null, $this->user->id);
        $this->assertSame(-70.0, $this->cash($shift));
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'correction')->where('requires_note', false)->value('id');
        $this->postings()->adjust($b, 20, $reason, null, $this->user->id);   // kısmi düzeltme: 20 geri alındı
        $this->assertSame(-50.0, $this->cash($shift));
    }

    public function test_postings_without_a_shift_stay_without_one(): void
    {
        $charge = $this->postings()->charge($this->window1(), $this->tc('400'), 50);
        $this->assertNull($this->postings()->reverse($charge, null, null, $this->user->id)->cashier_shift_id);
        $this->assertNull($this->openShift($this->user));
    }

    // ---- 6: ters kayıt ve aktarım dövizi taşır ----

    public function test_reversal_and_transfer_carry_the_foreign_amount(): void
    {
        $fx = ['foreign_currency' => 'EUR', 'foreign_unit_price' => 100, 'foreign_amount' => -100, 'exchange_rate' => 39];
        $payment = $this->postings()->payment($this->window1(), $this->tc('900'), 3900, null, $fx);
        $moved = $this->postings()->transfer($payment, app(FolioService::class)->window($this->res, 3));
        $out = Posting::query()->findOrFail($payment->fresh()->reversed_by_id);
        $void = $this->postings()->reverse($moved);
        foreach ([[$out, 100.0], [$moved->fresh(), -100.0], [$void, 100.0]] as [$row, $amount]) {
            $this->assertSame(['EUR', 100.0, $amount, 39.0], [$row->foreign_currency, (float) $row->foreign_unit_price, (float) $row->foreign_amount, (float) $row->exchange_rate]);
        }
    }

    public function test_voided_foreign_deposit_cannot_be_refunded_and_does_not_eat_the_base_deposit(): void
    {
        $deposit = $this->tc('992');
        $folio = $this->window1();
        $fx = ['foreign_currency' => 'EUR', 'foreign_amount' => -100, 'exchange_rate' => 39];
        $this->postings()->reverse($this->postings()->payment($folio, $deposit, 3900, null, $fx));
        $this->postings()->payment($folio->fresh(), $deposit, 1000);
        $this->postings()->payment($folio->fresh(), $deposit, -1000);   // elde tutulan TRY depozito iade edilir

        $this->expectException(PostingException::class);
        $this->postings()->payment($folio->fresh(), $deposit, -3900, null, ['foreign_amount' => 100] + $fx);
    }

    public function test_voided_foreign_payment_is_not_refundable(): void
    {
        $folio = $this->window1();
        $this->pay('900', 100, ['currency_code' => 'EUR']);
        $cap = fn () => app(RefundCapService::class)->credit($folio->fresh(), 'EUR', 'TRY', 39);
        $this->postings()->payment($folio->fresh(), $this->tc('900'), 20000);   // pencere alacaklı
        $this->assertGreaterThan(0, $cap());
        $this->postings()->reverse(Posting::query()->where('foreign_currency', 'EUR')->firstOrFail(), null, null, $this->user->id);
        $this->assertSame(0.0, $cap());
    }

    public function test_foreign_deposit_keeps_its_currency_in_the_guest_ledger(): void
    {
        $this->postings()->payment($this->window1(), $this->tc('992'), 3900, null, ['foreign_currency' => 'EUR', 'foreign_amount' => -100, 'exchange_rate' => 39]);
        $this->postings()->payment($this->window1(), $this->tc('992'), 500);
        $this->assertSame(4400.0, app(DepositService::class)->transferToGuestLedger($this->res));

        $rows = DB::table('pms_postings')->where('kind', 'deposit_transfer')->where('ledger', 'guest')->orderBy('amount')->get();
        $this->assertSame([[-3900.0, 'EUR', -100.0], [-500.0, null, 0.0]], $rows->map(fn ($r) => [(float) $r->amount, $r->foreign_currency, (float) $r->foreign_amount])->all());
        $this->assertSame(0.0, app(DepositService::class)->transferToGuestLedger($this->res));
    }

    // ---- 2 ve 15: gece satırlarının yönlendirmesi, hak kime açılır ----

    private function account(string $number = '999001'): Folio
    {
        return Folio::create(['property_id' => $this->property, 'folio_number' => $number, 'type' => 'account', 'name' => 'Company', 'window' => 1, 'opened_business_date' => '2026-12-01']);
    }

    private function route(array $rule): void
    {
        DB::table('pms_routing_rules')->insert($rule + ['property_id' => $this->property, 'source_reservation_id' => $this->res->id, 'target_type' => 'folio', 'is_active' => true]);
    }

    private function instruction(string $code, ?string $codes): int
    {
        return DB::table('pms_billing_instruction_codes')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code, 'department_codes' => $codes]);
    }

    /** Fiyata dahil paket: 820 koduna gecelik 300, geri kalanı oda (100). */
    private function boardPackage(array $element = []): int
    {
        $id = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'ALW', 'name' => 'A', 'type' => 'board', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => true]);
        DB::table('pms_package_elements')->insert($element + ['package_id' => $id, 'transaction_code_id' => $this->code('820'), 'calc' => 'per_room', 'amount_adult' => 300, 'amount_child' => 0]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->update(['package_id' => $id]);

        return $id;
    }

    private function postNight(string $date = '2026-12-01'): void
    {
        $night = ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', $date)->with('reservation')->firstOrFail();
        app(NightAuditService::class)->postNight(Property::query()->findOrFail($this->property), $night, null);
    }

    public function test_billing_instruction_to_an_account_takes_only_its_own_codes_at_night(): void
    {
        $this->boardPackage();
        $phone = $this->account();
        $this->route(['billing_instruction_code_id' => $this->instruction('TELX', '400'), 'target_folio_id' => $phone->id]);
        $this->route(['billing_instruction_code_id' => $this->instruction('NONE', null), 'target_folio_id' => $phone->id]);
        $board = $this->account('999002');
        $this->route(['billing_instruction_code_id' => $this->instruction('BRDX', '820'), 'target_folio_id' => $board->id]);
        $before = (float) $this->window1()->balance;

        $this->postNight();

        $this->assertSame([3900.0, 0.0, 300.0], [(float) $this->window1()->balance - $before, (float) $phone->fresh()->balance, (float) $board->fresh()->balance]);
    }

    public function test_advance_bill_routes_each_night_by_its_own_date(): void
    {
        $company = $this->account();
        $this->route(['billing_instruction_code_id' => $this->instruction('ROOMX', '100'), 'target_folio_id' => $company->id, 'date_from' => '2026-12-02']);
        $before = (float) $this->window1()->balance;

        app(AdvanceBillService::class)->post($this->res->fresh(), $this->user->id);   // 01.12 ve 02.12

        $this->assertSame([4200.0, 4200.0], [(float) $this->window1()->balance - $before, (float) $company->fresh()->balance]);
    }

    public function test_group_master_rule_still_takes_room_and_board_and_the_allowance_belongs_to_the_guest(): void
    {
        $this->boardPackage(['is_allowance' => true, 'allowance_unused' => 'credit']);
        $master = $this->account();
        $this->route(['target_folio_id' => $master->id]);

        $this->postNight();

        $this->assertSame(4200.0, (float) $master->fresh()->balance);
        $allowance = DB::table('pms_reservation_allowances')->sole();
        $this->assertSame([$this->res->id, $master->id, 300.0], [(int) $allowance->reservation_id, (int) $allowance->folio_id, (float) $allowance->amount]);
    }

    // ---- 3: gece kapanışı bitmeden o gece değişmez; yazılmamış geceler bildirilir ----

    private function brokenAudit(string $status = 'failed', array $steps = ['checks', 'no_shows', 'accounts', 'room_charges'], string $date = '2026-12-01'): void
    {
        $run = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => $date, 'status' => $status, 'trigger' => 'manual',
            'started_at' => now(), 'heartbeat_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ($steps as $i => $code) {
            DB::table('pms_night_audit_steps')->insert(['run_id' => $run, 'code' => $code, 'sequence' => $i + 1, 'status' => 'done', 'started_at' => now()]);
        }
    }

    private function arrival(): Reservation
    {
        $res = Reservation::query()->where('status', 'confirmed')->where('arrival_date', '2026-12-01')->firstOrFail();
        if (! $res->room_id) {
            $res = app(ReservationService::class)->assignRoom($res, Room::query()->where('room_type_id', $res->room_type_id)->where('fo_status', 'vacant')->firstOrFail());
        }
        DB::table('pms_rooms')->where('id', $res->room_id)->update(['hk_status' => 'inspected', 'fo_status' => 'vacant', 'current_reservation_id' => null]);

        return $res->fresh();
    }

    public function test_check_in_waits_for_an_unfinished_audit(): void
    {
        $res = $this->arrival();
        $this->brokenAudit();
        $message = __('pms.err.audit_night_blocked', ['date' => '01.12.2026']);
        $this->post("/reservations/{$res->id}/check-in")->assertSessionHas('error', $message);
        $this->assertSame('confirmed', $res->fresh()->status);

        DB::table('pms_night_audit_steps')->delete();   // çalışan kapanışta adımdan bağımsız
        DB::table('pms_night_audit_runs')->update(['status' => 'running', 'host' => null, 'pid' => null]);
        $this->post("/reservations/{$res->id}/check-in")->assertSessionHas('error', $message);

        DB::table('pms_night_audit_runs')->update(['status' => 'held']);   // kontrolde durmuş kapanış: henüz hiçbir şey yazılmadı
        $this->post("/reservations/{$res->id}/check-in")->assertSessionMissing('error');
        $this->assertSame('in_house', $res->fresh()->status);
    }

    public function test_changes_to_the_night_being_closed_wait_for_the_audit(): void
    {
        $this->brokenAudit();
        $service = app(ReservationService::class);
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id');
        $code = $this->code('400');
        $charge = fn (string $from) => ['transaction_code_id' => $code, 'quantity' => 1, 'amount' => 10, 'frequency' => 'daily', 'date_from' => $from, 'date_to' => '2026-12-02'];
        $blocked = [
            'dates' => fn () => $service->changeDates($this->res->fresh(), $this->res->arrival_date->toDateString(), '2026-12-02'),
            'rate' => fn () => $service->update($this->res->fresh(), ['adults' => 1]),
            'price' => fn () => app(NightPriceService::class)->change($this->res->fresh(), ['2026-12-01' => 5000], $reason),
            'board' => fn () => app(MealPlanService::class)->changeBoard($this->res->fresh(), '2026-12-01', '2026-12-02', null),
            'fixed charge' => fn () => app(FixedChargeService::class)->add($this->res->fresh(), $charge('2026-12-01')),
            'check-out' => fn () => $service->checkOut($this->res->fresh()),
        ];
        foreach ($blocked as $name => $action) {
            try {
                $action();
                $this->fail($name.' was accepted');
            } catch (\RuntimeException $e) {
                $this->assertSame(__('pms.err.audit_night_blocked', ['date' => '01.12.2026']), $e->getMessage(), $name);
            }
        }
        // ileri tarihli gece ve ileri tarihli rezervasyon serbest
        app(NightPriceService::class)->change($this->res->fresh(), ['2026-12-02' => 5000], $reason);
        $this->assertGreaterThan(0, app(FixedChargeService::class)->add($this->res->fresh(), $charge('2026-12-02')));
        $future = Reservation::query()->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-01')->first();
        if ($future) {
            $this->assertSame('confirmed', $service->update($future, ['adults' => 1])->status);
        }
    }

    public function test_audit_reports_nights_that_were_never_charged(): void
    {
        $audit = app(NightAuditService::class);
        $this->assertCount(0, $audit->preview($this->property)['unposted_nights']['items']);   // aktarımla gelen eski geceler sayılmaz

        DB::table('pms_business_dates')->updateOrInsert(['property_id' => $this->property, 'business_date' => '2026-11-30'], ['status' => 'closed']);
        ReservationNight::query()->where('property_id', $this->property)->where('stay_date', '2026-11-30')->where('reservation_id', '<>', $this->res->id)->update(['status' => 'posted']);

        $check = $audit->preview($this->property)['unposted_nights'];
        $this->assertSame(['warn', [$this->res->id]], [$check['severity'], $check['items']->pluck('id')->all()]);
        // rezervasyon, gece ve elle yazılacak tutar: ekranda ve kapanışın kaydında
        DB::table('pms_exchange_rates')->update(['business_date' => '2026-11-01']);
        $night = fn (array $values) => ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '2026-11-30')->update($values);
        $night(['currency_code' => 'EUR', 'amount' => 100]);
        $text = '30.11.2026: 4.100,00 TRY (100,00 EUR)';
        $this->get('/night-audit')->assertOk()->assertSee('data-unposted', false)->assertSee($text)->assertSee($this->res->confirmation_number);
        $this->travelTo('2026-12-02 03:00');
        try {
            $audit->run($this->property, $this->user->id);
        } catch (\RuntimeException) {   // başka kontrolde dursa da kayıt yazılmıştır
        }
        $items = json_decode((string) DB::table('pms_night_audit_checks')->where('code', 'unposted_nights')->value('items'), true);
        $this->assertSame([$this->res->confirmation_number.' — '.$text], $items);
        $night(['is_complimentary' => true]);   // ücretsiz gecede yazılacak bir şey yok
        $this->assertCount(0, $audit->preview($this->property)['unposted_nights']['items']);
    }

    // ---- 4 / 5 / 13: cari hesap ----

    private function arAccount(string $currency = 'TRY'): object
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Örnek Tur', 'display_name' => 'Örnek Tur',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $id = app(ArService::class)->saveAccount($this->property, ['profile_id' => $profile, 'name' => 'Örnek Tur', 'payment_terms_days' => 30, 'currency_code' => 'TRY',
            'status' => 'active'], null, null);
        DB::table('pms_ar_accounts')->where('id', $id)->update(['currency_code' => $currency]);   // eskiden açılmış dövizli hesap

        return DB::table('pms_ar_accounts')->find($id);
    }

    private function cityLedger(object $account, float $amount): Posting
    {
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('payment_kind', 'city_ledger')->value('code');
        $this->pay((string) $code, $amount, ['ar_account_id' => $account->id])->assertSessionHas('status');

        return Posting::query()->latest('id')->firstOrFail();
    }

    private function arBalances(int $id): array
    {
        $ar = app(ArService::class);
        $day = CarbonImmutable::parse('2026-12-01');

        return [$ar->balance($id), $ar->aging($id, $day)['total'], $ar->statement($id, $day->subMonth(), $day)['closing'],
            app(LedgerBalanceService::class)->compute($this->property, '2026-12-01', 'ar')['closing']];
    }

    public function test_city_ledger_correction_closes_the_ar_invoice(): void
    {
        $account = $this->arAccount();
        $this->cityLedger($account, 500);
        $posting = $this->cityLedger($account, 1000);
        $this->assertSame([1500.0, 1500.0, 1500.0, 1500.0], $this->arBalances($account->id));

        $this->post("/folios/postings/{$posting->id}/correct")->assertSessionHas('status');
        $this->assertSame([500.0, 500.0, 500.0, 500.0], $this->arBalances($account->id));
        $this->assertSame(['open', 'reversed', 'paid'], DB::table('pms_ar_invoices')->where('ar_account_id', $account->id)->orderBy('id')->pluck('status')->all());
        $this->get("/accounts-receivable/{$account->id}")->assertOk()->assertSee(__('pms.ar.inv_statuses.reversed'));
        // geçmiş tarihli yaşlandırma (ertesi gün, dünün sonucu) aynı
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);
        $this->assertSame(500.0, app(ArService::class)->aging($account->id, CarbonImmutable::parse('2026-12-01'))['total']);
    }

    public function test_settled_city_ledger_posting_cannot_be_corrected(): void
    {
        $account = $this->arAccount();
        $ar = app(ArService::class);
        $posting = $this->cityLedger($account, 1000);
        $payment = $ar->payment($account, $this->code('900'), 400, '2026-12-01', null, null);
        $this->post("/folios/postings/{$posting->id}/correct")->assertSessionHas('error');
        $this->assertNull($posting->fresh()->reversed_by_id);
        $this->assertSame(600.0, $ar->balance($account->id));

        // tahsilat iptal edilince çevrilir; başka pencereye aktarılmış ödemede de asıl fatura bulunur
        $ar->reversePayment(DB::table('pms_ar_payments')->find($payment), null);
        $moved = $this->postings()->transfer($posting->fresh(), app(FolioService::class)->window($this->res, 2));
        $this->assertSame(1000.0, $ar->balance($account->id));
        $this->postings()->reverse($moved);
        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->arBalances($account->id));
    }

    public function test_ar_accounts_only_in_the_hotel_currency(): void
    {
        $eur = $this->arAccount('EUR');
        $code = (string) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('payment_kind', 'city_ledger')->value('code');
        $this->pay($code, 4100, ['ar_account_id' => $eur->id])->assertSessionHas('error', __('pms.ar.err_city_ledger_currency',
            ['number' => $eur->account_number, 'currency' => 'EUR', 'base' => 'TRY']));
        $this->assertSame(0, DB::table('pms_ar_invoices')->count());

        $data = ['profile_id' => $eur->profile_id, 'name' => 'Yeni', 'status' => 'active', 'payment_terms_days' => 30];
        $count = DB::table('pms_ar_accounts')->count();
        $this->post('/accounts-receivable', $data + ['currency_code' => 'EUR'])->assertSessionHas('error', __('pms.ar.err_currency', ['currency' => 'EUR', 'base' => 'TRY']));
        $this->assertSame($count, DB::table('pms_ar_accounts')->count());
        $this->put("/accounts-receivable/{$eur->id}", $data + ['currency_code' => 'EUR'])->assertSessionHas('status');   // eski hesap düzenlenebilir
        $this->get('/accounts-receivable/new')->assertOk()->assertSee('<option value="TRY"', false)->assertDontSee('<option value="EUR"', false);
    }

    public function test_ar_payment_is_reversed_once_even_with_a_stale_copy(): void
    {
        $account = $this->arAccount();
        $ar = app(ArService::class);
        $row = DB::table('pms_ar_payments')->find($ar->payment($account, $this->code('900'), 400, '2026-12-01', null, null));
        $ar->reversePayment($row, null);
        try {
            $ar->reversePayment($row, null);
            $this->fail('ikinci kez çevrildi');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('pms.ar.err_reversed'), $e->getMessage());
        }
        $this->expectException(UniqueConstraintViolationException::class);   // paralel istek: veritabanı da reddeder
        DB::table('pms_ar_payments')->insert(['reversal_of_id' => $row->id, 'amount' => -400] + collect((array) $row)->except('id')->all());
    }

    public function test_link_migration_copes_with_existing_rows(): void
    {
        $account = $this->arAccount();
        $posting = $this->cityLedger($account, 1000);
        $payment = DB::table('pms_ar_payments')->find(app(ArService::class)->payment($account, $this->code('900'), 400, '2026-12-01', null, null));
        $migration = require database_path('migrations/2026_12_28_100000_ar_city_ledger_link.php');
        $migration->down();
        $extra = fn () => DB::table('pms_ar_payments')->insertGetId(['reversal_of_id' => $payment->id, 'amount' => -400, 'unallocated_amount' => 0]
            + collect((array) $payment)->except('id')->all());
        [$first, $second] = [$extra(), $extra()];
        $migration->up();
        $this->assertSame($posting->id, (int) DB::table('pms_ar_invoices')->where('ar_account_id', $account->id)->value('posting_id'));
        $this->assertSame([$payment->id, null], [(int) DB::table('pms_ar_payments')->where('id', $first)->value('reversal_of_id'),
            DB::table('pms_ar_payments')->where('id', $second)->value('reversal_of_id')]);
    }

    // ---- 7 / 8: ön faturanın çözülmesi ----

    private function guestBalance(): float
    {
        return round((float) $this->res->folios()->sum('balance'), 2);
    }

    private function allowanceNights(string $unused = 'credit'): void
    {
        $package = $this->boardPackage(['is_allowance' => true, 'allowance_unused' => $unused]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->update(['package_id' => $package]);
    }

    private function reasonId(): int
    {
        return (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'correction')->where('is_active', true)
            ->where('requires_note', false)->value('id');
    }

    public function test_released_advance_bill_takes_its_allowances_back(): void
    {
        $this->allowanceNights();
        $before = $this->guestBalance();
        $advance = app(AdvanceBillService::class);
        $rows = fn (string $status) => DB::table('pms_reservation_allowances')->where('reservation_id', $this->res->id)->where('status', $status)->count();

        $advance->post($this->res->fresh());
        $this->assertGreaterThan(0, $granted = $rows('open'));
        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame($before, $this->guestBalance());
        $this->assertSame([0, $granted], [$rows('open'), $rows('revoked')]);
        app(ReservationService::class)->settleAllowances($this->res->fresh(), null);
        $this->assertSame($before, $this->guestBalance());

        // alacak çözülmeden önce yazılmışsa (çıkış denemesi) o da geri alınır
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'cancelled')->update(['status' => 'expected']);
        $advance->post($this->res->fresh());
        $this->assertLessThan(0.0, app(ReservationService::class)->settleAllowances($this->res->fresh(), null));
        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame($before, $this->guestBalance());
    }

    public function test_used_allowance_is_charged_when_its_night_is_released_even_if_invoiced(): void
    {
        $this->allowanceNights('forfeit');
        $before = $this->guestBalance();
        $advance = app(AdvanceBillService::class);
        $advance->post($this->res->fresh());
        $element = DB::table('pms_reservation_allowances')->where('reservation_id', $this->res->id)->orderBy('stay_date')->first();
        $line = $this->postings()->charge($this->window1(), TransactionCode::query()->findOrFail($element->transaction_code_id), 120);
        app(AllowanceService::class)->consume([$line], $this->res->id);
        app(InvoiceService::class)->issue($this->window1(), ['name' => 'Ön'], null, true);

        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame(round($before + 120, 2), $this->guestBalance());   // gece ödenmiyor: hakla karşılanan harcama misafirin
        $this->assertSame(0, DB::table('pms_reservation_allowances')->where('reservation_id', $this->res->id)->where('status', '<>', 'revoked')->count());
    }

    /** Kullanım kaydı folyoda elle çevrildiyse harcama zaten misafirdedir: gece çözülünce ikinci kez yazılmaz. */
    public function test_allowance_use_voided_by_hand_is_not_charged_twice(): void
    {
        $this->allowanceNights('forfeit');
        $before = $this->guestBalance();
        $advance = app(AdvanceBillService::class);
        $advance->post($this->res->fresh());
        $element = DB::table('pms_reservation_allowances')->where('reservation_id', $this->res->id)->orderBy('stay_date')->first();
        $line = $this->postings()->charge($this->window1(), TransactionCode::query()->findOrFail($element->transaction_code_id), 120);
        app(AllowanceService::class)->consume([$line], $this->res->id);
        $this->postings()->reverse(Posting::query()->where('idempotency_key', 'like', 'allowance:%:'.$element->id)->firstOrFail());

        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame(round($before + 120, 2), $this->guestBalance());
    }

    public function test_adjusted_advance_night_is_released_at_its_net(): void
    {
        $before = $this->guestBalance();
        $advance = app(AdvanceBillService::class);
        $advance->post($this->res->fresh());
        $room = Posting::query()->where('idempotency_key', 'like', 'advance:%:room')->orderByDesc('id')->firstOrFail();
        $this->postings()->adjust($room, 200, $this->reasonId());
        $out = $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame($before, $this->guestBalance());
        $this->assertSame(0.0, $out['corrected']);
    }

    public function test_invoiced_adjusted_advance_night_is_corrected_once_at_its_net(): void
    {
        $before = $this->guestBalance();
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->update(['currency_code' => 'EUR', 'amount' => 100]);
        $advance = app(AdvanceBillService::class);
        $advance->post($this->res->fresh());
        $room = Posting::query()->where('idempotency_key', 'like', 'advance:%:room')->orderByDesc('id')->firstOrFail();
        $this->postings()->adjust($room, 1025, $this->reasonId());   // 100 EUR × 41 = 4.100; dörtte biri
        app(InvoiceService::class)->issue($this->window1(), ['name' => 'Ön'], null, true);

        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame($before, $this->guestBalance());
        $fix = Posting::query()->where('source', 'advance_bill')->where('kind', 'adjustment')->where('adjustment_of_id', $room->id)->sole();
        $this->assertSame([-3075.0, 'EUR', -75.0], [(float) $fix->amount, $fix->foreign_currency, (float) $fix->foreign_amount]);
        $this->assertEqualsWithDelta(-0.75 * (float) $room->tax_amount, (float) $fix->tax_amount, 0.01);
        $this->assertEqualsWithDelta((float) $fix->tax_amount, (float) $fix->taxes()->sum('tax_amount'), 0.001);

        // yeniden uzatılıp yeniden ön faturalanan gece çözülünce eski (düzeltilmiş) kayıt ikinci kez geri verilmez
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'cancelled')->update(['status' => 'expected']);
        $advance->post($this->res->fresh());
        $advance->release($this->res->fresh(), '2026-12-01');
        $this->assertSame($before, $this->guestBalance());
    }

    /** Aktarılıp bölünen ön fatura satırı da çözülünce geri alınır (parçalarda gece bağı yok). */
    public function test_transferred_then_split_advance_lines_are_released(): void
    {
        $advance = app(AdvanceBillService::class);
        $total = fn () => round((float) Folio::query()->where('property_id', $this->property)->sum('balance'), 2);
        $window = fn (int $n) => app(FolioService::class)->window($this->res, $n);
        $before = $total();
        $scenarios = [
            'transfer, split' => function (Posting $room) use ($window) {
                $this->postings()->split($this->postings()->transfer($room, $window(2)), 'amount', 300);
            },
            'split, transfer, split, transfer' => function (Posting $room) use ($window) {
                [$a] = $this->postings()->split($room, 'percent', 40);
                [, $b] = $this->postings()->split($this->postings()->transfer($a, $window(2)), 'percent', 50);
                $this->postings()->transfer($b, $window(3));
            },
            'adjust, transfer, transfer back' => function (Posting $room) use ($window) {
                $this->postings()->adjust($room, 100, $this->reasonId());
                $this->postings()->adjust($room, 50, $this->reasonId());
                $this->postings()->transfer($this->postings()->transfer($room, $window(2)), $window(1));
            },
            'adjust, transfer, invoice' => function (Posting $room) use ($window) {
                $this->postings()->adjust($room, 100, $this->reasonId());
                $this->postings()->transfer($room, $window(4));
                app(InvoiceService::class)->issue($window(4)->fresh(), ['name' => 'Ön'], null, true);
            },
            // Düzeltmeli kayıt aktarılsa da bölünmez (düzeltme hangi parçanın belli olmaz); reddedilen deneme iz bırakmaz
            'adjust, transfer, refused split' => function (Posting $room) use ($window, $total) {
                $this->postings()->adjust($room, 100, $this->reasonId());
                $moved = $this->postings()->transfer($room, $window(2));
                $net = $total();
                foreach (['amount' => 300, 'percent' => 50] as $mode => $value) {
                    try {
                        $this->postings()->split($moved->fresh(), $mode, $value);
                        $this->fail('düzeltmeli kayıt bölünmemeli');
                    } catch (PostingException $e) {
                        $this->assertSame(__('pms.adjust.err_has_adjustments'), $e->getMessage());
                    }
                }
                $this->assertSame($net, $total());
                $this->assertNull($moved->fresh()->reversed_by_id);
            },
            'split, adjust one part, transfer both parts, transfer back' => function (Posting $room) use ($window, $total) {
                [$a, $b] = $this->postings()->split($this->postings()->transfer($room, $window(2)), 'percent', 40);
                $this->postings()->adjust($a, 100, $this->reasonId());
                $net = $total();
                $a = $this->postings()->transfer($a->fresh(), $window(3));
                $this->postings()->transfer($b->fresh(), $window(3));
                $this->postings()->transfer($a, $window(1));
                $this->assertSame($net, $total());
            },
            'transfer, split, adjust one part, invoice the other window' => function (Posting $room) use ($window) {
                [$a, $b] = $this->postings()->split($this->postings()->transfer($room, $window(2)), 'amount', 300);
                $this->postings()->adjust($a, 100, $this->reasonId());
                $this->postings()->transfer($b, $window(3));
                app(InvoiceService::class)->issue($window(3)->fresh(), ['name' => 'Ön'], null, true);
            },
        ];
        foreach ($scenarios as $name => $change) {
            $advance->post($this->res->fresh());
            $change(Posting::query()->where('idempotency_key', 'like', 'advance:%:room')->orderByDesc('id')->firstOrFail());
            $advance->release($this->res->fresh(), '2026-12-01');
            $this->assertSame($before, $total(), $name);
            ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'cancelled')->update(['status' => 'expected']);
        }
    }

    public function test_discount_of_a_transferred_and_split_advance_line_is_released_too(): void
    {
        $advance = app(AdvanceBillService::class);
        $total = fn () => round((float) Folio::query()->where('property_id', $this->property)->sum('balance'), 2);
        $before = $total();
        foreach ([2, 3] as $discountWindow) {   // 3: indirim harcamadan ayrı folyoya aktarılmış (bölmede kalır)
            $advance->post($this->res->fresh());
            $room = Posting::query()->where('idempotency_key', 'like', 'advance:%:room')->orderByDesc('id')->firstOrFail();
            $discount = $this->postings()->charge($room->folio, $room->transactionCode, -500, 1, 'İndirim', ['kind' => 'discount', 'discount_of_id' => $room->id,
                'no_routing' => true, 'no_rebate' => true]);
            if ($discountWindow === 3) {
                $this->postings()->transfer($discount, app(FolioService::class)->window($this->res, 3));
            }
            $this->postings()->split($this->postings()->transfer($room->fresh(), app(FolioService::class)->window($this->res, 2)), 'percent', 30);
            $advance->release($this->res->fresh(), '2026-12-01');
            $this->assertSame($before, $total(), "window {$discountWindow}");
            ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'cancelled')->update(['status' => 'expected']);
        }
    }

    public function test_transferred_then_split_penalty_is_still_found(): void
    {
        $penalty = $this->postings()->charge($this->window1(), $this->tc('400'), 900, 1, 'Ceza', ['source' => CancellationPenaltyService::SOURCES['no_show'], 'no_routing' => true]);
        $parts = $this->postings()->split($this->postings()->transfer($penalty, app(FolioService::class)->window($this->res, 2)), 'amount', 300);
        $this->assertSame(array_map(fn ($p) => $p->id, $parts), app(CancellationPenaltyService::class)->livePostings($this->res)->pluck('id')->all());
    }

    // ---- 9: vergi hariç departman kodu ----

    /** @return float kodun vergi oranı */
    private function exclusive(string $code): float
    {
        $tc = $this->tc($code);
        $tc->update(['is_tax_inclusive' => false]);
        $rate = app(TaxCalculator::class)->split($tc->fresh(), 1000, CarbonImmutable::parse('2026-12-01'));
        $this->assertGreaterThan(0.0, $rate['tax'], 'kodun vergisi olmalı');

        return $rate['tax'] / 1000;
    }

    public function test_tax_exclusive_code_charges_net_plus_tax_everywhere(): void
    {
        $rate = $this->exclusive('400');
        $gross = round(200 * (1 + $rate), 2);
        $before = $this->guestBalance();
        $this->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '400', 'amount' => '100', 'quantity' => 2])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $p = Posting::query()->latest('id')->firstOrFail();
        $this->assertSame([$gross, 200.0, round($gross - 200, 2), 100.0], [(float) $p->amount, (float) $p->net_amount, (float) $p->tax_amount, (float) $p->unit_price]);
        $this->assertSame(round($before + $gross, 2), $this->guestBalance());
        $this->assertSame($gross, $this->postings()->chargeTotal($this->window1(), $this->tc('400'), 200));

        // fatura ve günlük gelir aynı toplamı verir
        $folio = $this->account();
        $this->postings()->charge($folio, $this->tc('400'), 200);
        $invoice = DB::table('pms_invoices')->find(app(InvoiceService::class)->issue($folio->fresh(), ['name' => 'X'], null, true));
        $this->assertSame([200.0, round($gross - 200, 2), $gross], [(float) $invoice->total_net, (float) $invoice->total_tax, (float) $invoice->total_gross]);
        app(DailyStatistics::class)->writeRevenue($this->property, '2026-12-01');
        $row = DB::table('pms_daily_revenue')->where('transaction_code_id', $this->code('400'))->selectRaw('SUM(net_amount) n, SUM(tax_amount) t, SUM(gross_amount) g')->first();
        $this->assertEqualsWithDelta((float) $row->g, (float) $row->n + (float) $row->t, 0.001);

        $this->postings()->reverse($p);   // ters kayıt aslının aynısı
        $this->assertSame($before, $this->guestBalance());
    }

    public function test_tax_exclusive_foreign_night_and_amounts_that_already_include_tax(): void
    {
        $room = RateCode::query()->findOrFail($this->res->rate_code_id)->roomTransactionCode;
        $rate = $this->exclusive((string) $room->code);
        $night = ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-01')->firstOrFail();
        $night->update(['currency_code' => 'EUR', 'amount' => 100, 'package_id' => null]);
        $this->postNight();
        $p = Posting::query()->where('transaction_code_id', $room->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta((float) $p->amount, (float) $p->foreign_amount * 41, 0.5);
        $this->assertEqualsWithDelta((float) $p->net_amount * (1 + $rate), (float) $p->amount, 0.01);

        // toplamı belli tutar (Simphony çeki, indirim, hak …) büyümez; vergi içinden ayrılır
        $this->exclusive('400');
        $check = $this->postings()->charge($this->window1(), $this->tc('400'), 100, 1, null, ['amount_is_gross' => true]);
        $this->assertSame([100.0, 100.0], [(float) $check->amount, round((float) $check->net_amount + (float) $check->tax_amount, 2)]);
        $this->assertGreaterThan(0.0, (float) $check->tax_amount);
    }

    public function test_credit_limit_counts_the_tax_of_an_exclusive_code(): void
    {
        $this->exclusive('400');
        $this->res->update(['credit_limit' => $this->guestBalance() + 100]);
        $this->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '400', 'amount' => '100'])->assertSessionHas('credit_limit', true);
    }

    // ---- 10 / 11: dövizli geceler proforma ve tahmin raporlarında ----

    private function eurNights(float $amount = 100): int
    {
        $this->res->update(['currency_code' => 'EUR', 'total_room_amount' => $amount * $this->res->nights]);

        return ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->where('stay_date', '>=', '2026-12-01')
            ->update(['currency_code' => 'EUR', 'amount' => $amount]);
    }

    private function report(string $key, string $from = '2026-12-01', string $to = '2026-12-02'): array
    {
        return app(ReportBuilder::class)->run($key, Property::query()->findOrFail($this->property), ['from' => CarbonImmutable::parse($from), 'to' => CarbonImmutable::parse($to)]);
    }

    public function test_proforma_equals_what_the_night_audit_will_post(): void
    {
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '<', '2026-12-01')->update(['status' => 'cancelled']);
        $this->eurNights();
        $package = $this->boardPackage(['amount_adult' => 10]);
        DB::table('pms_packages')->where('id', $package)->update(['is_included_in_rate' => false]);   // ayrıca ücretlendirilen pansiyon
        $addon = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'SPA', 'name' => 'Spa', 'type' => 'extra', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $addon, 'transaction_code_id' => $this->code('400'), 'calc' => 'per_room', 'amount_adult' => 5, 'amount_child' => 0]);
        PackagePosting::attach($this->res->fresh(), ['package_id' => $addon, 'date_from' => '2026-12-01', 'date_to' => '2026-12-01']);
        $this->exclusive('400');

        $pro = app(ProformaService::class)->build($this->res->fresh());
        $first = collect($pro['expected'])->where('date', '2026-12-01');
        $this->assertCount(3, $first);
        $this->assertSame(['currency' => 'EUR', 'amount' => 100.0], $first->first()['foreign']);
        $before = $this->guestBalance();
        $this->postNight();
        $this->assertSame(round($this->guestBalance() - $before, 2), round($first->sum('amount'), 2));
        $this->get("/reservations/{$this->res->id}/proforma")->assertOk()->assertSee('EUR 100,00')->assertDontSee('data-proforma-no-rate', false);
    }

    public function test_proforma_without_a_rate_leaves_the_amount_open_instead_of_1_to_1(): void
    {
        $nights = $this->eurNights();
        DB::table('pms_exchange_rates')->delete();
        $pro = app(ProformaService::class)->build($this->res->fresh());
        $this->assertSame([['EUR'], 0.0], [$pro['no_rate'], round(collect($pro['expected'])->where('foreign', '!=', null)->sum('amount'), 2)]);
        $this->assertGreaterThan(0, $nights);
        $this->get("/reservations/{$this->res->id}/proforma")->assertOk()->assertSee('data-proforma-no-rate', false);
    }

    public function test_forecast_reports_convert_foreign_nights(): void
    {
        $sums = fn () => collect(['forecast', 'history_forecast', 'forecast_segment'])->mapWithKeys(fn ($k) => [$k => (float) $this->report($k)['totals']['revenue']]);
        $before = $sums();
        $old = (float) ReservationNight::query()->where('reservation_id', $this->res->id)->whereBetween('stay_date', ['2026-12-01', '2026-12-02'])->where('status', 'expected')->sum('amount');
        $nights = $this->eurNights();
        foreach ($sums() as $key => $value) {
            $this->assertEqualsWithDelta($before[$key] - $old + $nights * 4100, $value, 0.01, $key);   // 100 EUR × 41
        }
        $this->assertArrayNotHasKey('note', $this->report('forecast'));

        // fiyat kodu kuru (Ratecode Rate) varsa o; yazılmış gecede kaydın kuru
        DB::table('pms_exchange_rates')->update(['ratecode_rate' => 50]);
        $this->assertEqualsWithDelta($before['forecast'] - $old + $nights * 5000, $sums()['forecast'], 0.01);
        $this->postNight();
        DB::table('pms_exchange_rates')->update(['ratecode_rate' => 60]);
        $this->assertEqualsWithDelta($before['forecast'] - $old + 5000 + ($nights - 1) * 6000, $sums()['forecast'], 0.01);

        DB::table('pms_exchange_rates')->delete();
        $result = $this->report('forecast');
        $this->assertEqualsWithDelta($before['forecast'] - $old + 5000, (float) $result['totals']['revenue'], 0.01);
        $this->assertStringContainsString('EUR', $result['note']);
        $this->get('/reports?report=forecast&from=2026-12-01&to=2026-12-02')->assertOk();
    }

    public function test_stay_totals_penalty_and_deposit_are_in_the_hotel_currency(): void
    {
        $acg = (float) $this->report('acg_summary', '2026-01-01', '2026-12-31')['totals']['revenue'];
        $old = (float) $this->res->total_room_amount;
        $this->eurNights();
        $total = 100 * $this->res->nights;
        DB::table('pms_exchange_rates')->update(['business_date' => '2026-01-01']);
        $this->assertEqualsWithDelta($acg - $old + $total * 41, (float) $this->report('acg_summary', '2026-01-01', '2026-12-31')['totals']['revenue'], 0.01);

        $policy = DB::table('pms_cancellation_policies')->insertGetId(['property_id' => $this->property, 'code' => 'FDX', 'name' => 'x']);
        DB::table('pms_cancellation_policy_rules')->insert(['policy_id' => $policy, 'days_before_arrival' => 365, 'penalty_type' => 'percent', 'penalty_value' => 100, 'applies_to_no_show' => true]);
        $this->res->update(['cancellation_policy_id' => $policy]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('currency_code', '<>', 'EUR')->update(['status' => 'cancelled']);
        $nights = ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', '<>', 'cancelled')->count();
        $this->assertSame($nights * 4100.0, app(CancellationPenaltyService::class)->penalty($this->res->fresh())['amount']);
        $deposit = DB::table('pms_deposit_policies')->insertGetId(['property_id' => $this->property, 'code' => 'FDX', 'name' => 'x']);
        DB::table('pms_deposit_policy_rules')->insert(['policy_id' => $deposit, 'due_type' => 'on_booking', 'due_days' => 0, 'amount_type' => 'nights', 'amount_value' => 1]);
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['deposit_policy_id' => $deposit]);
        $this->assertSame(4100.0, app(DepositPolicyService::class)->required($this->res->fresh())[0]['amount']);

        DB::table('pms_exchange_rates')->delete();
        $penalty = app(CancellationPenaltyService::class)->penalty($this->res->fresh());
        $this->assertSame(0.0, $penalty['amount']);
        $this->assertStringContainsString('EUR', $penalty['rule']);
        $this->assertSame([], app(DepositPolicyService::class)->required($this->res->fresh()));
    }

    // ---- 12: ikinci faturada yalnız kalan ödeme ----

    public function test_second_invoice_does_not_repeat_the_payment_of_the_first(): void
    {
        $folio = app(FolioService::class)->window($this->res, 4);
        $invoices = app(InvoiceService::class);
        $paid = fn (int $id) => (float) DB::table('pms_invoices')->where('id', $id)->value('total_paid');
        $this->postings()->charge($folio, $this->tc('400'), 300, 1, null, ['no_routing' => true]);
        $this->postings()->payment($folio, $this->tc('900'), 350);
        $first = $invoices->issue($folio->fresh(), ['name' => 'A'], $this->user->id, true);
        $this->postings()->charge($folio, $this->tc('400'), 120, 1, null, ['no_routing' => true]);
        $second = $invoices->issue($folio->fresh(), ['name' => 'A'], $this->user->id, true);
        $this->assertSame([350.0, 50.0], [$paid($first), $paid($second)]);

        // iade edilen fatura ödemeyi serbest bırakır
        $invoices->credit($first, $this->user->id);
        $this->assertSame(230.0, $paid($invoices->issue($folio->fresh(), ['name' => 'A'], $this->user->id, true)));
    }

    // ---- 14: hesap kapatma kilit altında ----

    public function test_account_with_a_charge_posted_meanwhile_is_not_closed(): void
    {
        $this->post('/cashier/passer-by', ['name' => 'Yoldan geçen']);
        $stale = Folio::query()->where('type', 'passer_by')->latest('id')->firstOrFail();
        $this->assertSame(0.0, (float) $stale->balance);
        $this->postings()->charge(Folio::query()->findOrFail($stale->id), $this->tc('400'), 75);   // istek folyoyu okuduktan sonra yazılan kayıt

        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->user);
        app(QuickPostingController::class)->closeAccount($request, $stale);
        $this->assertSame('open', Folio::query()->whereKey($stale->id)->value('status'));
    }

    // ---- 16: "kapalı" bayrakları sunucuda ----

    public function test_disabled_flags_are_enforced_on_the_server(): void
    {
        $flag = fn (string $code, array $flags) => DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', $code)->update($flags);
        $count = fn () => Posting::query()->count();
        $before = $count();
        $flag('900', ['disabled_in_payments' => true]);
        $this->pay('900', 50)->assertSessionHasErrors('payment_code_id');
        $account = $this->arAccount();
        $ar = fn () => $this->post("/accounts-receivable/{$account->id}/payments", ['transaction_code_id' => $this->code('900'), 'amount' => 10]);
        $ar()->assertSessionHasErrors('transaction_code_id');
        $flag('900', ['disabled_in_payments' => false, 'disabled_in_ar' => true]);
        $ar()->assertSessionHasErrors('transaction_code_id');
        $flag('900', ['disabled_in_ar' => false]);
        $ar()->assertSessionHasNoErrors();
        $this->assertSame($before, $count());

        // ön kayıtta kapalı: rezervasyonda reddedilir, içerideki misafirde yazılır
        $flag('900', ['disabled_in_prearrival' => true]);
        $flag('400', ['disabled_in_prearrival' => true]);
        $future = Reservation::query()->where('status', 'confirmed')->firstOrFail();
        $this->post('/folios/payments', ['reservation_id' => $future->id, 'window' => 1, 'payment_code_id' => $this->code('900'), 'amount' => '50'])->assertSessionHas('error', __('pms.billing.err_code_disabled', ['code' => '900', 'where' => __('pms.dc.in_prearrival')]));
        $this->post('/folios/postings', ['reservation_id' => $future->id, 'window' => 1, 'code' => '400', 'amount' => '50'])->assertSessionHas('error', __('pms.billing.err_code_disabled', ['code' => '400', 'where' => __('pms.dc.in_prearrival')]));
        $this->assertSame($before, $count());
        $this->pay('900', 50)->assertSessionHas('status');
        $this->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '400', 'amount' => '50'])->assertSessionHas('status');
        $this->assertSame($before + 2, $count());
    }
}
