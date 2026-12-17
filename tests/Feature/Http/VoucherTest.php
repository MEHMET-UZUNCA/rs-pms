<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 5: hediye çeki (Suite8 Voucher Management) — tür, çek kesme, folyoda kullanım, ters kayıtla geri alma, süre ve iptal. */
class VoucherTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    private int $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->user('ADMIN', 'admin');
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $group = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('group_id');
        $this->code = DB::table('pms_transaction_codes')->insertGetId(['property_id' => $this->property, 'group_id' => $group, 'code' => '930', 'name' => 'Gift voucher',
            'type' => 'payment', 'payment_kind' => 'voucher', 'is_tax_inclusive' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function type(): int
    {
        $this->actingAs($this->admin)->post('/settings/voucher-types', ['code' => 'gv', 'name' => 'Gift voucher', 'barcode_prefix' => 'gv', 'transaction_code_id' => $this->code,
            'default_amount' => '1.000,00', 'valid_days' => '30', 'is_active' => '1'])->assertSessionHasNoErrors();

        return (int) DB::table('pms_voucher_types')->where('code', 'GV')->value('id');
    }

    private function pay(array $data)
    {
        return $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $this->res->id, 'window' => 1, 'payment_code_id' => $this->code] + $data);
    }

    public function test_type_issue_redeem_and_reverse(): void
    {
        $type = $this->type();
        $this->assertSame(['GV', 1000.0, 30], [DB::table('pms_voucher_types')->find($type)->barcode_prefix, (float) DB::table('pms_voucher_types')->find($type)->default_amount,
            (int) DB::table('pms_voucher_types')->find($type)->valid_days]);
        $this->actingAs($this->admin)->get('/settings/voucher-types')->assertOk()->assertSee('data-voucher-types', false);

        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '1.000,00', 'currency_code' => 'TRY', 'issued_to_name' => 'Ayşe Demir'])
            ->assertSessionHas('voucher_print');
        $v = DB::table('pms_vouchers')->sole();
        $this->assertSame(['GV000001', 'active', '2026-12-31', $this->admin->id], [$v->number, $v->status, (string) $v->valid_until, (int) $v->issued_by]);
        $this->actingAs($this->admin)->get('/vouchers')->assertOk()->assertSee('data-voucher="GV000001"', false);
        $this->actingAs($this->admin)->get("/vouchers/{$v->id}/print")->assertOk()->assertSee('Ayşe Demir');

        // Folyoda: numarasız olmaz, fazlası olmaz, doğru tutarla kullanılır, ikinci kez olmaz
        $this->pay(['amount' => '400'])->assertSessionHasErrors('voucher_number');
        $this->pay(['amount' => '1500', 'voucher_number' => 'gv000001'])->assertSessionHas('error');
        $this->pay(['amount' => '400', 'voucher_number' => 'gv000001'])->assertSessionHas('status');
        $v = DB::table('pms_vouchers')->sole();
        $this->assertSame(['used', 400.0], [$v->status, (float) $v->used_amount]);
        $posting = DB::table('pms_postings')->find($v->used_posting_id);
        $this->assertSame([-400.0, (int) $this->code], [(float) $posting->amount, (int) $posting->transaction_code_id]);
        $this->pay(['amount' => '100', 'voucher_number' => 'GV000001'])->assertSessionHas('error', __('pms.vch.err_status', ['number' => 'GV000001', 'status' => __('pms.vch.statuses.used')]));

        // Aktarılan ödemenin ters kaydı çeki yeniden etkin yapar
        $this->actingAs($this->admin)->post("/folios/postings/{$posting->id}/transfer", ['window' => 2])->assertSessionHas('status');
        $moved = DB::table('pms_postings')->where('transfer_from_id', $posting->id)->value('id');
        $this->actingAs($this->admin)->post("/folios/postings/{$moved}/correct")->assertSessionHas('status');
        $this->assertSame(['active', null], [DB::table('pms_vouchers')->value('status'), DB::table('pms_vouchers')->value('used_posting_id')]);
    }

    /** Satış: passer-by folyosuna yükümlülük kodu (907, gelir değil, KDV'siz) + ödeme; ücretsiz çekte tahsilat yok. */
    public function test_sale_collects_on_passer_by_with_liability_code(): void
    {
        $type = $this->type();
        $cash = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->value('id');
        $this->actingAs($this->admin)->get('/vouchers')->assertOk()->assertSee('name="collect"', false);
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '750', 'currency_code' => 'TRY', 'collect' => '1', 'payment_code_id' => $cash])
            ->assertSessionHas('status');
        $v = DB::table('pms_vouchers')->sole();
        $folio = DB::table('pms_folios')->find($v->sale_folio_id);
        $this->assertSame(['passer_by', 'closed', 0.0], [$folio->type, $folio->status, (float) $folio->balance]);
        $sale = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.id', $v->sale_posting_id)
            ->first(['t.code', 't.type', 't.revenue_bucket', 'p.amount', 'p.tax_amount']);
        $this->assertSame(['907', 'internal', null, 750.0, 0.0], [$sale->code, $sale->type, $sale->revenue_bucket, (float) $sale->amount, (float) $sale->tax_amount]);
        $this->assertSame(-750.0, (float) DB::table('pms_postings')->where('folio_id', $folio->id)->where('transaction_code_id', $cash)->value('amount'));
        $this->assertNotNull(DB::table('pms_postings')->where('folio_id', $folio->id)->where('transaction_code_id', $cash)->value('cashier_shift_id'));

        // Ücretsiz çekte tahsilat yapılmaz
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '100', 'currency_code' => 'TRY', 'is_complimentary' => '1', 'collect' => '1',
            'payment_code_id' => $cash])->assertSessionHasErrors('collect');
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '100', 'currency_code' => 'TRY', 'is_complimentary' => '1'])->assertSessionHas('status');
        $free = DB::table('pms_vouchers')->where('is_complimentary', true)->sole();
        $this->assertNull($free->sale_folio_id);
        // Döviz çekte tahsilat yok, çek de kesilmez
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'number' => 'EUR-9', 'amount' => '50', 'currency_code' => 'EUR', 'collect' => '1', 'payment_code_id' => $cash])
            ->assertSessionHas('error');
        $this->assertFalse(DB::table('pms_vouchers')->where('number', 'EUR-9')->exists());
    }

    public function test_each_type_has_its_own_counter(): void
    {
        $gv = $this->type();
        $this->actingAs($this->admin)->post('/settings/voucher-types', ['code' => 'sp', 'name' => 'Spa', 'barcode_prefix' => 'sp', 'transaction_code_id' => $this->code,
            'next_number' => '500', 'is_active' => '1'])->assertSessionHasNoErrors();
        $sp = (int) DB::table('pms_voucher_types')->where('code', 'SP')->value('id');
        $issue = fn (int $type, array $extra = []) => $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '10', 'currency_code' => 'TRY'] + $extra)
            ->assertSessionHasNoErrors();
        $issue($gv);
        $issue($sp);
        $issue($gv);
        $this->assertSame(['GV000001', 'SP000500', 'GV000002'], DB::table('pms_vouchers')->orderBy('id')->pluck('number')->all());

        // Elle kesilmiş numara atlanır; sayaç ekrandan değiştirilir ve denetime yazılır
        $issue($gv, ['number' => 'GV000003']);
        $issue($gv);
        $this->assertTrue(DB::table('pms_vouchers')->where('number', 'GV000004')->exists());
        $this->actingAs($this->admin)->get("/settings/voucher-types?id={$sp}")->assertOk()->assertSee('value="501"', false);
        $this->actingAs($this->admin)->put("/settings/voucher-types/{$sp}", ['code' => 'sp', 'name' => 'Spa', 'barcode_prefix' => 'sp', 'transaction_code_id' => $this->code,
            'next_number' => '900', 'is_active' => '1'])->assertSessionHasNoErrors();
        $issue($sp);
        $this->assertTrue(DB::table('pms_vouchers')->where('number', 'SP000900')->exists());
        $audit = DB::table('pms_audit_logs')->where('auditable_type', 'voucher_type')->where('auditable_id', $sp)->where('action', 'updated')->latest('id')->first();
        $this->assertSame([501, 900], [json_decode($audit->old_values, true)['next_number'], json_decode($audit->new_values, true)['next_number']]);
    }

    public function test_sale_code_list_excludes_system_transfer_codes(): void
    {
        $base = (array) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '900')->first();
        unset($base['id']);
        $ids = [];
        foreach (['993', '879', '981'] as $code) {
            DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', $code)->delete();
            $ids[$code] = DB::table('pms_transaction_codes')->insertGetId(['code' => $code, 'name' => 'Internal '.$code, 'type' => 'internal', 'revenue_bucket' => null] + $base);
        }
        $html = $this->actingAs($this->admin)->get('/settings/voucher-types')->assertOk()->getContent();
        $this->assertStringContainsString('value="'.$ids['981'].'"', $html);
        $this->assertStringNotContainsString('Internal 993', $html);
        $this->assertStringNotContainsString('Internal 879', $html);
        $this->actingAs($this->admin)->post('/settings/voucher-types', ['code' => 'gx', 'name' => 'X', 'barcode_prefix' => 'gx', 'transaction_code_id' => $this->code,
            'sale_transaction_code_id' => $ids['993'], 'is_active' => '1'])->assertSessionHasErrors('sale_transaction_code_id');
    }

    public function test_expired_cancelled_currency_and_permissions(): void
    {
        $type = $this->type();
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'number' => 'ESKI-1', 'amount' => '100', 'currency_code' => 'TRY']);
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'number' => 'eski-1', 'amount' => '100', 'currency_code' => 'TRY'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'number' => 'EUR-1', 'amount' => '50', 'currency_code' => 'EUR']);
        $this->actingAs($this->admin)->post('/vouchers', ['voucher_type_id' => $type, 'amount' => '100', 'currency_code' => 'TRY', 'valid_until' => '30.11.2026'])
            ->assertSessionHasErrors('valid_until');
        DB::table('pms_vouchers')->where('number', 'ESKI-1')->update(['valid_until' => '2026-11-30']);
        $this->actingAs($this->admin)->get('/vouchers?status=expired')->assertSee('data-voucher="ESKI-1"', false)->assertDontSee('data-voucher="EUR-1"', false);
        $this->pay(['amount' => '50', 'voucher_number' => 'ESKI-1'])->assertSessionHas('error', __('pms.vch.err_status', ['number' => 'ESKI-1', 'status' => __('pms.vch.statuses.expired')]));
        $this->pay(['amount' => '50', 'voucher_number' => 'EUR-1'])->assertSessionHas('error', __('pms.vch.err_currency', ['currency' => 'EUR']));

        $eur = DB::table('pms_vouchers')->where('number', 'EUR-1')->first();
        $this->actingAs($this->admin)->post("/vouchers/{$eur->id}/cancel", ['reason' => 'Kayıp'])->assertSessionHas('status');
        $this->assertSame(['cancelled', 'Kayıp'], [DB::table('pms_vouchers')->where('id', $eur->id)->value('status'), DB::table('pms_vouchers')->where('id', $eur->id)->value('cancel_reason')]);
        $this->actingAs($this->admin)->post("/vouchers/{$eur->id}/cancel", ['reason' => 'Yine'])->assertSessionHas('error');
        $this->actingAs($this->admin)->delete("/settings/voucher-types/{$type}")->assertSessionHas('error');
        $this->assertSame(0, DB::table('pms_postings')->where('transaction_code_id', $this->code)->count());

        $clerk = $this->user('KASA', 'FOA');
        $this->actingAs($clerk)->get('/vouchers')->assertForbidden();
        $this->actingAs($clerk)->get('/settings/voucher-types')->assertForbidden();
    }
}
