<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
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
        $this->actingAs($user)->get("/reservations/{$r->id}")->assertSee('Deposit requests')->assertSee('overdue');
        $this->actingAs($user)->get('/reservations?f=depozito')->assertSee('Arslan, Can');

        // Depozito koduyla ödeme: en eski istek ödendi
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '992')->value('id');
        $this->actingAs($user)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $code, 'amount' => '5000'])->assertSessionHas('status');
        $this->assertSame(['paid', 'pending'], DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->orderBy('due_date')->pluck('status')->all());
        $this->assertNotNull(DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'paid')->value('paid_posting_id'));
        $r->refresh();
        $this->assertSame([2500.0, '2026-12-10'], [(float) $r->deposit_required, $r->deposit_due_date->toDateString()]);
        $this->actingAs($user)->get('/reservations?f=depozito')->assertDontSee('Arslan, Can');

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
        $this->assertSame(0.0, app(\App\Domain\Reservations\Services\DepositService::class)->transferToGuestLedger($r->fresh()));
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
        $folioModel = \App\Domain\Cashiering\Models\Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(\App\Domain\Cashiering\Services\PostingService::class)->charge($folioModel, \App\Domain\Rates\Models\TransactionCode::where('property_id', $this->property)->where('code', '100')->firstOrFail(), 100);
        $this->actingAs($user)->post("/reservations/{$r->id}/undo-check-in")->assertSessionHas('error');
        $this->assertSame('in_house', $r->fresh()->status);
    }
}
