<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\LedgerBalanceService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 A/R: dağıtımı geri alma ve yeniden dağıtma, dağıtım günüyle geçmiş yaşlandırma, silme (write-off, yetki + neden), hesaplar arası aktarım. */
class ArWriteOffTransferTest extends DomainTestCase
{
    private User $user;

    private ArService $ar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->userWithRole('ACC1', 'ACC');
        $this->ar = app(ArService::class);
    }

    private function userWithRole(string $username, string $role): User
    {
        $user = User::create(['username' => $username, 'name' => $username, 'email' => strtolower($username).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    private function account(string $name): object
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => $name, 'display_name' => $name,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('pms_ar_accounts')->find($this->ar->saveAccount($this->property, ['profile_id' => $profile, 'name' => $name, 'status' => 'active',
            'payment_terms_days' => 30, 'currency_code' => 'TRY'], null, null));
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
    }

    private function nextDay(): void
    {
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $this->day()->addDay()->toDateString()]);
    }

    public function test_unallocate_and_reallocate_with_dated_aging(): void
    {
        $acc = $this->account('Dağıtım Ltd');
        $d0 = $this->day();
        $a = $this->ar->manualCharge($acc, 1000, $d0->toDateString(), 'A', null);
        $b = $this->ar->manualCharge($acc, 500, $d0->toDateString(), 'B', null);
        $code = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $pay = $this->ar->payment($acc, $code, 600, $d0->toDateString(), 'EFT', null, [$a]);
        $this->assertSame($d0->toDateString(), (string) DB::table('pms_ar_allocations')->where('ar_payment_id', $pay)->value('allocated_on'));

        $this->nextDay();   // d1: dağıtım geri alınır
        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertOk()->assertSee('data-ar-allocations', false)->assertSee('data-ar-invoice-actions', false);
        $alloc = (int) DB::table('pms_ar_allocations')->where('ar_payment_id', $pay)->value('id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/allocations/{$alloc}/cancel")->assertSessionHas('status');
        $this->assertSame([1000.0, 'open', 600.0], [(float) DB::table('pms_ar_invoices')->where('id', $a)->value('open_amount'),
            DB::table('pms_ar_invoices')->where('id', $a)->value('status'), (float) DB::table('pms_ar_payments')->where('id', $pay)->value('unallocated_amount')]);
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/allocations/{$alloc}/cancel")->assertSessionHas('error');

        $this->nextDay();   // d2: B'ye dağıtılır
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/payments/{$pay}/allocate", ['invoices' => [$b]])->assertSessionHas('status');
        $this->assertSame([0.0, 'paid', 100.0], [(float) DB::table('pms_ar_invoices')->where('id', $b)->value('open_amount'),
            DB::table('pms_ar_invoices')->where('id', $b)->value('status'), (float) DB::table('pms_ar_payments')->where('id', $pay)->value('unallocated_amount')]);

        $this->nextDay();   // geçmiş tarihli yaşlandırma: her gün o günün dağıtımıyla
        $at = fn (CarbonImmutable $d) => $this->ar->aging((int) $acc->id, $d);
        $this->assertSame([900.0, 0.0], [$at($d0)['current'], $at($d0)['unallocated']]);                  // d0: A'ya 600 dağıtılmış
        $this->assertSame([1500.0, -600.0], [$at($d0->addDay())['current'], $at($d0->addDay())['unallocated']]);   // d1: geri alınmış
        $this->assertSame([1000.0, -100.0], [$at($d0->addDays(2))['current'], $at($d0->addDays(2))['unallocated']]);   // d2: B'ye
        foreach ([0, 1, 2] as $n) {
            $this->assertSame(900.0, $at($d0->addDays($n))['total']);
        }
    }

    public function test_write_off_needs_permission_and_reason(): void
    {
        $acc = $this->account('Silme Ltd');
        $a = $this->ar->manualCharge($acc, 300, $this->day()->toDateString(), 'A', null);
        $b = $this->ar->manualCharge($acc, 40, $this->day()->toDateString(), 'B', null);
        $this->nextDay();   // silme ertesi gün
        $reason = fn (string $c) => (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'ar_write_off')->where('code', $c)->value('id');

        $fom = $this->userWithRole('FOM1', 'FOM');   // cari hesap yetkisi var, silme yetkisi yok
        $this->actingAs($fom)->get("/accounts-receivable/{$acc->id}")->assertOk()->assertDontSee('data-ar-write-off', false);
        $this->actingAs($fom)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$b], 'reason_code_id' => $reason('SMALL')])->assertForbidden();

        $this->actingAs($this->user)->get("/accounts-receivable/{$acc->id}")->assertSee('data-ar-write-off', false);
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$b]])->assertSessionHasErrors('reason_code_id');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$a, $b], 'write_off_amount' => '10', 'reason_code_id' => $reason('BAD')])
            ->assertSessionHas('error', __('pms.ar.err_write_off_one'));
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$a], 'write_off_amount' => '500', 'reason_code_id' => $reason('BAD')])
            ->assertSessionHas('error', fn ($m) => str_contains($m, '300,00'));
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$a], 'write_off_amount' => '100,50', 'reason_code_id' => $reason('DISC'), 'note' => 'anlaşma'])
            ->assertSessionHas('status');
        $this->actingAs($this->user)->post("/accounts-receivable/{$acc->id}/invoices/write-off", ['invoices' => [$b], 'reason_code_id' => $reason('SMALL')])->assertSessionHas('status');

        $this->assertSame([199.5, 'partially_paid'], [(float) DB::table('pms_ar_invoices')->where('id', $a)->value('open_amount'), DB::table('pms_ar_invoices')->where('id', $a)->value('status')]);
        $this->assertSame('written_off', DB::table('pms_ar_invoices')->where('id', $b)->value('status'));
        $rows = DB::table('pms_ar_invoices')->where('ar_account_id', $acc->id)->where('kind', 'write_off')->orderBy('id')->get();
        $this->assertSame([-100.5, -40.0], $rows->pluck('amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([$reason('DISC'), 'anlaşma'], [(int) $rows[0]->reason_code_id, $rows[0]->note]);
        $this->assertSame(199.5, $this->ar->balance((int) $acc->id));
        $this->assertSame(199.5, $this->ar->aging((int) $acc->id, $this->day())['total']);
        $st = $this->ar->statement((int) $acc->id, $this->day(), $this->day());
        $this->assertSame([199.5, 140.5], [$st['closing'], $st['lines']->sum('credit')]);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'written_off')->where('auditable_id', $a)->count());

        // defter: silme alacak tarafında; geçmiş tarihli yaşlandırma silmeyi o günden düşer
        $ledger = app(LedgerBalanceService::class)->compute($this->property, $this->day()->toDateString(), 'ar');
        $this->assertGreaterThanOrEqual(140.5, $ledger['credits']);
        $this->nextDay();
        $this->assertSame(199.5, $this->ar->aging((int) $acc->id, $this->day()->subDay())['total']);
        $this->assertSame(340.0, $this->ar->aging((int) $acc->id, $this->day()->subDays(2))['total']);
    }

    public function test_transfer_open_amount_to_another_account(): void
    {
        $from = $this->account('Kaynak Ltd');
        $to = $this->account('Hedef Ltd');
        $usd = $this->account('Dolar Ltd');
        DB::table('pms_ar_accounts')->where('id', $usd->id)->update(['currency_code' => 'USD']);
        $a = $this->ar->manualCharge($from, 800, $this->day()->toDateString(), 'Konaklama', null);
        $code = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $this->ar->payment($from, $code, 300, $this->day()->toDateString(), 'EFT', null, [$a]);

        $this->nextDay();   // aktarım ertesi gün
        $this->actingAs($this->user)->post("/accounts-receivable/{$from->id}/invoices/transfer", ['invoices' => [$a], 'target_account' => 'YOK'])->assertSessionHas('error');
        $this->actingAs($this->user)->post("/accounts-receivable/{$from->id}/invoices/transfer", ['invoices' => [$a], 'target_account' => $usd->account_number])
            ->assertSessionHas('error', fn ($m) => str_contains($m, $usd->account_number));
        $this->actingAs($this->user)->post("/accounts-receivable/{$from->id}/invoices/transfer", ['invoices' => [$a], 'target_account' => $to->account_number])
            ->assertSessionHas('status');

        $orig = DB::table('pms_ar_invoices')->find($a);
        $this->assertSame([0.0, 'transferred'], [(float) $orig->open_amount, $orig->status]);
        $in = DB::table('pms_ar_invoices')->where('ar_account_id', $to->id)->sole();
        $this->assertSame(['transfer_in', 500.0, 500.0, (string) $orig->due_date, (int) $a], [$in->kind, (float) $in->amount, (float) $in->open_amount, (string) $in->due_date, (int) $in->adjusts_invoice_id]);
        $this->assertSame([0.0, 500.0], [$this->ar->balance((int) $from->id), $this->ar->balance((int) $to->id)]);
        $this->assertSame(0.0, $this->ar->aging((int) $from->id, $this->day())['total']);
        $this->nextDay();
        $this->assertSame([0.0, 500.0], [$this->ar->aging((int) $from->id, $this->day()->subDay())['total'], $this->ar->aging((int) $to->id, $this->day()->subDay())['total']]);
        $this->assertSame([500.0, 0.0], [$this->ar->aging((int) $from->id, $this->day()->subDays(2))['total'], $this->ar->aging((int) $to->id, $this->day()->subDays(2))['total']]);

        // aktarılan fatura hedefte tahsil edilir; kaynakta tekrar aktarılamaz
        $this->ar->payment($to, $code, 500, $this->day()->toDateString(), 'EFT', null);
        $this->assertSame('paid', DB::table('pms_ar_invoices')->where('id', $in->id)->value('status'));
        $this->actingAs($this->user)->post("/accounts-receivable/{$from->id}/invoices/transfer", ['invoices' => [$a], 'target_account' => $to->account_number])
            ->assertSessionHas('error', __('pms.ar.err_not_open'));
    }
}
