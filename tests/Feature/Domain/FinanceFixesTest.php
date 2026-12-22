<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\RefundCapService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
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
}
