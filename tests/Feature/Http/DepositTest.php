<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Domain\Reservations\Services\DepositService;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class DepositTest extends DomainTestCase
{
    public function test_deposit_request_paid_by_deposit_payment_and_overdue_view(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // +2

        $this->actingAs($user)->post("/reservations/{$r->id}/deposits", ['due_date' => '30.11.2026', 'amount' => '5000', 'currency_code' => 'TRY'])->assertSessionHas('status');
        $this->actingAs($user)->post("/reservations/{$r->id}/deposits", ['due_date' => '10.12.2026', 'amount' => '2500', 'currency_code' => 'TRY'])->assertSessionHas('status');
        $r->refresh();
        $this->assertSame([7500.0, '2026-11-30'], [(float) $r->deposit_required, $r->deposit_due_date->toDateString()]);
        // HATA-126: kart 500 vermemeli (hata sayfası da şablon metnini içerdiğinden assertOk şart)
        $this->actingAs($user)->get("/reservations/{$r->id}")->assertOk()->assertSee('Deposit requests')->assertSee('overdue')
            ->assertSee('id="dep-'.DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->min('id').'"', false);
        $this->actingAs($user)->get('/reservations?f=deposit')->assertSee('Arslan, Can');

        // Depozito koduyla ödeme: en eski istek ödendi
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => '5000'])->assertSessionHas('status');
        $this->assertSame(['paid', 'pending'], DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->orderBy('due_date')->pluck('status')->all());
        $this->assertNotNull(DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'paid')->value('paid_posting_id'));
        $r->refresh();
        $this->assertSame([2500.0, '2026-12-10'], [(float) $r->deposit_required, $r->deposit_due_date->toDateString()]);
        $this->actingAs($user)->get('/reservations?f=deposit')->assertDontSee('Arslan, Can');

        // HATA-120: depozito iadesi tutulan depozitoyu aşamaz; tutulan kadarı iade edilebilir
        $refund = fn (string $amount) => $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => $amount]);
        $refund('-5000,01')->assertSessionHas('error', 'The deposit refund (5.000,01 TRY) cannot exceed the deposit held on the folio in that currency (5.000,00 TRY).');
        $refund('-1000')->assertSessionHas('status');
        $refund('-4500')->assertSessionHas('error');
        $this->assertSame(-4000.0, (float) DB::table('pms_postings')->whereIn('folio_id', Folio::where('reservation_id', $r->id)->pluck('id'))->where('ledger', 'deposit')->sum('amount'));

        // Elle iptal
        $second = DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'pending')->value('id');
        $this->actingAs($user)->post("/reservations/{$r->id}/deposits/{$second}", ['status' => 'cancelled'])->assertSessionHas('status');
        $this->assertSame(0.0, (float) $r->fresh()->deposit_required);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'deposit_requested')->exists());
    }

    public function test_deposit_moves_to_guest_ledger_at_check_in_and_back_on_undo(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $r = Reservation::where('property_id', $this->property)->whereIn('status', ['confirmed', 'tentative'])->whereDate('arrival_date', '2026-12-01')->whereNotNull('room_id')
            ->whereHas('room', fn ($q) => $q->where('fo_status', 'vacant'))->firstOrFail();
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => '3000'])->assertSessionHas('status');
        $ledger = fn (string $l) => round((float) DB::table('pms_postings')->where('reservation_id', $r->id)->where('ledger', $l)->sum('amount'), 2);
        $folio = fn () => DB::table('pms_folios')->where('reservation_id', $r->id)->where('window', 1)->first();
        $this->assertSame([-3000.0, 0.0, -3000.0], [$ledger('deposit'), $ledger('guest'), (float) $folio()->balance]);

        // Giriş: depozito defteri kapanır, misafir defterinde −3000 (folyo bakiyesi aynı), kasaya girmez, değişiklik kaydı
        $this->actingAs($user)->post("/reservations/{$r->id}/check-in")->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('in_house', $r->fresh()->status);
        $this->assertSame([0.0, -3000.0, -3000.0], [$ledger('deposit'), $ledger('guest'), (float) $folio()->balance]);
        $moves = DB::table('pms_postings')->where('reservation_id', $r->id)->where('kind', 'deposit_transfer')->get();
        $this->assertCount(2, $moves);
        $this->assertSame([null, null], $moves->pluck('cashier_shift_id')->all());
        $this->assertSame('904', DB::table('pms_transaction_codes')->where('id', $moves[0]->transaction_code_id)->value('code'));
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'deposit_transferred')->exists());

        // Tekrar çağrı etkisiz (idempotent)
        $this->assertSame(0.0, app(DepositService::class)->transferToGuestLedger($r->fresh()));
        $this->assertSame(2, DB::table('pms_postings')->where('reservation_id', $r->id)->where('kind', 'deposit_transfer')->count());

        // Girişi geri al: aktarım ters kayıtla kapanır, depozito defteri −3000'e döner
        $this->actingAs($user)->post("/reservations/{$r->id}/undo-check-in")->assertSessionMissing('error');
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->assertSame([-3000.0, 0.0, -3000.0], [$ledger('deposit'), $ledger('guest'), (float) $folio()->balance]);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'deposit_transfer_reversed')->exists());

        // Yeniden giriş: yeniden aktarılır (yalnız bir kez)
        $this->actingAs($user)->post("/reservations/{$r->id}/check-in")->assertSessionMissing('error');
        $this->assertSame([0.0, -3000.0], [$ledger('deposit'), $ledger('guest')]);
        $this->assertSame(2, DB::table('pms_postings')->where('reservation_id', $r->id)->where('kind', 'deposit_transfer')->whereNull('reversed_by_id')->whereNull('reversal_of_id')->count());

        // Folyoda gerçek harcama varsa giriş geri alınmaz
        $folioModel = Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->charge($folioModel, TransactionCode::where('property_id', $this->property)->where('code', '100')->firstOrFail(), 100);
        $this->actingAs($user)->post("/reservations/{$r->id}/undo-check-in")->assertSessionHas('error');
        $this->assertSame('in_house', $r->fresh()->status);
    }

    /** HATA-87: kısmi ödeme isteği kapatmaz; kalan bekler, politika senkronu kalanı görür, ödeme çevrilince istek yeniden açılır. */
    public function test_partial_deposit_payment_keeps_the_rest_pending(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $policy = DB::table('pms_deposit_policies')->insertGetId(['property_id' => $this->property, 'code' => 'FIX', 'name' => 'Sabit']);
        DB::table('pms_deposit_policy_rules')->insert(['policy_id' => $policy, 'due_type' => 'on_booking', 'amount_type' => 'amount', 'amount_value' => 10500]);
        DB::table('pms_rate_codes')->where('id', $r->rate_code_id)->update(['deposit_policy_id' => $policy]);
        $sync = fn () => app(DepositPolicyService::class)->sync($r->fresh());
        $sync();
        $req = fn () => DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->whereIn('status', ['pending', 'paid'])->get(['status', 'amount', 'paid_amount'])
            ->map(fn ($x) => [$x->status, (float) $x->amount, (float) $x->paid_amount])->all();
        $this->assertSame([['pending', 10500.0, 0.0]], $req());

        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $pay = fn (string $amount) => $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => $amount])->assertSessionHas('status');
        $pay('1.000');
        $this->assertSame([['pending', 10500.0, 1000.0]], $req());
        $this->assertSame(9500.0, (float) $r->fresh()->deposit_required);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'deposit_partly_paid')->exists());
        $this->actingAs($user)->get("/reservations/{$r->id}")->assertOk()->assertSee('Partly paid')->assertSee('9.500,00');
        $this->assertFalse($sync());   // senkron kalanı doğru görür, isteği değiştirmez
        $this->assertSame([['pending', 10500.0, 1000.0]], $req());

        $pay('9.500');
        $this->assertSame([['paid', 10500.0, 10500.0]], $req());
        $this->assertSame(0.0, (float) $r->fresh()->deposit_required);

        // ikinci ödeme çevrilince istek yeniden kısmi ödenmiş olur
        $second = Posting::where('reservation_id', $r->id)->where('kind', 'deposit')->orderByDesc('id')->firstOrFail();
        app(PostingService::class)->reverse($second, null, 'test', $user->id);
        $this->assertSame([['pending', 10500.0, 1000.0]], $req());
        $this->assertSame(9500.0, (float) $r->fresh()->deposit_required);

        // gereken tutar ödenenin altına inerse istek ödenen kadarıyla kapanır
        DB::table('pms_deposit_policy_rules')->where('policy_id', $policy)->update(['amount_value' => 800]);
        $this->assertTrue($sync());
        $this->assertSame([['paid', 1000.0, 1000.0]], $req());
        $this->assertSame(0.0, (float) $r->fresh()->deposit_required);
    }

    /** SORU-26, Varsayılan (Suite8): dövizle alınan depozito isteğe ödeme kuruyla sayılır; ayar açıksa yalnız aynı döviz. */
    public function test_deposit_in_another_currency_counts_toward_the_request(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        DB::table('pms_exchange_rates')->where('property_id', $this->property)->where('currency_code', 'EUR')->delete();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'ratecode_rate' => 40, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $deposits = app(DepositService::class);
        $deposits->request($r, '2026-12-01', 10500, 'TRY');
        $deposits->request($r, '2026-12-05', 50, 'EUR');
        $req = fn () => DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->orderBy('due_date')->get(['status', 'paid_amount'])
            ->map(fn ($x) => [$x->status, (float) $x->paid_amount])->all();

        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => '300', 'currency_code' => 'EUR'])
            ->assertSessionHas('status');
        // Düşük (d) / SORU-26 (1764): EUR ödeme önce kendi dövizindeki EUR isteğini (50) kapatır; artan 250 EUR × 41 = 10.250 TL TL isteğine
        $this->assertSame([['pending', 10250.0], ['paid', 50.0]], $req());
        // Aynı dövizle (TL) ödeme TL isteğini tamamlar; EUR isteği EUR'da kalır
        $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => '250'])->assertSessionHas('status');
        $this->assertSame([['paid', 10500.0], ['paid', 50.0]], $req());

        GlobalSettings::save($this->property, 'billing', ['deposit_request_same_currency_only' => true], null);
        $deposits->recompute($r->fresh());
        $this->assertSame([['pending', 250.0], ['paid', 50.0]], $req());
    }

    /** HATA-87 veri düzeltmesi: eski kodun kısmi ödemeyle "ödendi" yaptığı istek gerçek ödemelerden yeniden hesaplanır. */
    public function test_migration_recomputes_wrongly_paid_requests_from_real_payments(): void
    {
        $this->seed(DemoDataSeeder::class);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $folio = app(FolioService::class)->window($r, 1);
        $code = TransactionCode::where('property_id', $this->property)->where('code', '992')->firstOrFail();
        $p = app(PostingService::class)->payment($folio, $code, 1000);
        $wrong = DB::table('pms_deposit_requests')->insertGetId(['reservation_id' => $r->id, 'due_date' => '2026-12-01', 'amount' => 10500, 'currency_code' => 'TRY',
            'status' => 'paid', 'paid_posting_id' => $p->id, 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manual = DB::table('pms_deposit_requests')->insertGetId(['reservation_id' => $r->id, 'due_date' => '2026-11-20', 'amount' => 300, 'currency_code' => 'TRY',
            'status' => 'paid', 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $r->update(['deposit_required' => 0]);

        (require database_path('migrations/2026_12_20_130000_deposit_request_paid_amount.php'))->up();

        $row = DB::table('pms_deposit_requests')->where('id', $wrong)->first();
        $this->assertSame(['pending', 1000.0], [$row->status, (float) $row->paid_amount]);
        $this->assertSame(['paid', 300.0], [DB::table('pms_deposit_requests')->where('id', $manual)->value('status'), (float) DB::table('pms_deposit_requests')->where('id', $manual)->value('paid_amount')]);
        $this->assertSame(9500.0, (float) $r->fresh()->deposit_required);
    }

    /** HATA-96: kapanmış rezervasyonun bekleyen talebi kapatılır (ödenen kısım kalır); yeniden hesaplama talebi yeniden açmaz. */
    public function test_closed_reservation_requests_are_not_reopened(): void
    {
        $this->seed(DemoDataSeeder::class);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $folio = app(FolioService::class)->window($r, 1);
        $code = TransactionCode::where('property_id', $this->property)->where('code', '992')->firstOrFail();
        $p = app(PostingService::class)->payment($folio, $code, 1000);
        $row = fn (array $x) => DB::table('pms_deposit_requests')->insertGetId($x + ['reservation_id' => $r->id, 'currency_code' => 'TRY',
            'created_at' => now(), 'updated_at' => now()]);
        $part = $row(['due_date' => '2026-12-01', 'amount' => 3000, 'status' => 'pending', 'paid_amount' => 1000, 'paid_posting_id' => $p->id]);
        $open = $row(['due_date' => '2027-01-18', 'amount' => 9500, 'status' => 'pending', 'paid_amount' => 0]);
        $paid = $row(['due_date' => '2026-11-20', 'amount' => 300, 'status' => 'paid', 'paid_amount' => 0]);
        DB::table('pms_reservations')->where('id', $r->id)->update(['status' => 'cancelled', 'deposit_required' => 11500, 'deposit_due_date' => '2026-12-01']);
        $other = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride: dokunulmaz
        $live = DB::table('pms_deposit_requests')->insertGetId(['reservation_id' => $other->id, 'currency_code' => 'TRY', 'due_date' => '2026-12-05',
            'amount' => 500, 'status' => 'pending', 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $migration = require database_path('migrations/2026_12_21_110000_close_deposit_requests_of_closed_reservations.php');
        $migration->up();
        $migration->up();   // yeniden çalıştırılabilir
        $get = fn (int $id) => DB::table('pms_deposit_requests')->where('id', $id)->first();
        $this->assertSame(['paid', 1000.0, 1000.0], [$get($part)->status, (float) $get($part)->amount, (float) $get($part)->paid_amount]);
        $this->assertSame('cancelled', $get($open)->status);
        $this->assertSame(['paid', 300.0], [$get($paid)->status, (float) $get($paid)->amount]);
        $this->assertSame('pending', $get($live)->status);
        $this->assertSame([0.0, null], [(float) $r->fresh()->deposit_required, $r->fresh()->deposit_due_date]);

        // Ödeme iade edilip yeniden hesaplanınca talep "pending" olmaz; kapanmış rezervasyonda kalan hep 0
        DB::table('pms_deposit_requests')->where('id', $open)->update(['status' => 'paid', 'paid_amount' => 9500, 'paid_posting_id' => $p->id]);
        app(DepositService::class)->recompute($r->fresh());
        $this->assertSame('paid', $get($part)->status);
        $this->assertNotSame('pending', $get($open)->status);
        $this->assertSame(0, DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'pending')->count());
        $this->assertSame(0.0, (float) $r->fresh()->deposit_required);
    }

    /** Düşük (b): depozito iadesi döviz bazında sınırlanır — TRY iadesi EUR depozitosundan yiyemez, EUR iadesi EUR depozitosu kadar. */
    public function test_deposit_refund_limit_is_per_currency(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        DB::table('pms_exchange_rates')->where('property_id', $this->property)->where('currency_code', 'EUR')->delete();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'ratecode_rate' => 40, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $pay = fn (string $amount, ?string $currency = null) => $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1,
            'payment_code_id' => $code, 'amount' => $amount] + ($currency ? ['currency_code' => $currency] : []));
        $pay('100', 'EUR')->assertSessionHas('status');   // 4.100 TL karşılığı EUR depozito
        $pay('1000')->assertSessionHas('status');          // 1.000 TL depozito

        $pay('-1500')->assertSessionHas('error', 'The deposit refund (1.500,00 TRY) cannot exceed the deposit held on the folio in that currency (1.000,00 TRY).');
        $pay('-100,01', 'EUR')->assertSessionHas('error', 'The deposit refund (100,01 EUR) cannot exceed the deposit held on the folio in that currency (100,00 EUR).');
        $pay('-1000')->assertSessionHas('status');
        $pay('-100', 'EUR')->assertSessionHas('status');
        $this->assertSame(0.0, round((float) DB::table('pms_postings')->where('reservation_id', $r->id)->where('ledger', 'deposit')->sum('amount'), 2));
    }
}
