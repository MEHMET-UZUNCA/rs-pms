<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Adjust: kısmi düzeltme (aynı kod ve vergi oranı, neden kodu zorunlu, ayrı yetki), Adjustment raporu. */
class PostingAdjustTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
    }

    private function charge(float $amount): Posting
    {
        $folio = app(FolioService::class)->window($this->res, 1);

        return app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code('100')), $amount, 1, null, ['no_routing' => true, 'posted_by' => $this->admin->id]);
    }

    private function reason(string $code): int
    {
        return (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'correction')->where('code', $code)->value('id');
    }

    public function test_partial_adjustment_on_screen_with_reason_and_report(): void
    {
        $c = $this->charge(1000);
        $balance = (float) $c->folio->fresh()->balance;
        $this->actingAs($this->admin)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-adjust-form', false)->assertSee('data-url-adjust', false)
            ->assertSee('PRICE');

        // neden kodu zorunlu
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/adjust", ['adjust_amount' => '150'])->assertSessionHasErrors('reason_code_id');
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/adjust", ['adjust_amount' => '150,25', 'reason_code_id' => $this->reason('PRICE'), 'note' => 'yanlış fiyat'])
            ->assertSessionHas('status', 'Adjustment posted: -150,25.');
        $adj = Posting::query()->where('adjustment_of_id', $c->id)->sole();
        $this->assertSame(['adjustment', -150.25, (int) $c->transaction_code_id], [$adj->kind, (float) $adj->amount, (int) $adj->transaction_code_id]);
        $this->assertNull($c->fresh()->reversed_by_id);
        $this->assertEqualsWithDelta($balance - 150.25, (float) $c->folio->fresh()->balance, 0.001);
        // vergi aslının oranıyla
        $this->assertEqualsWithDelta((float) $c->tax_amount * 150.25 / 1000, -(float) $adj->tax_amount, 0.011);
        $rates = DB::table('pms_posting_taxes')->where('posting_id', $adj->id)->pluck('rate')->map(fn ($r) => (float) $r)->sort()->values()->all();
        $this->assertSame(DB::table('pms_posting_taxes')->where('posting_id', $c->id)->pluck('rate')->map(fn ($r) => (float) $r)->sort()->values()->all(), $rates);

        // toplam aslını aşamaz; düzeltilmiş kayıt ters çevrilemez, bölünemez
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/adjust", ['adjust_amount' => '900', 'reason_code_id' => $this->reason('PRICE')])
            ->assertSessionHas('error', fn ($m) => str_contains($m, '849,75'));
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/correct")->assertSessionHas('error', __('pms.adjust.err_has_adjustments'));
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/split", ['split_mode' => 'percent', 'split_value' => '50'])->assertSessionHas('error');

        // düzeltme ters çevrilince (neden koduyla) asıl yeniden çevrilebilir; rapor ikisini de nedeniyle gösterir
        $this->actingAs($this->admin)->post("/folios/postings/{$adj->id}/correct", ['reason_code_id' => $this->reason('POST')])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/correct")->assertSessionHas('status');

        $property = Property::findOrFail($this->property);
        $day = $property->current_business_date->toImmutable();
        $report = app(ReportBuilder::class)->run('adjustments', $property, ['from' => $day, 'to' => $day]);
        $rows = collect($report['rows']);
        $this->assertCount(3, $rows);
        $partial = $rows->firstWhere('kind', 'Partial adjustment');
        $this->assertSame([1000.0, -150.25, 'yanlış fiyat'], [$partial['original'], $partial['amount'], $partial['note']]);
        $this->assertStringStartsWith('PRICE', $partial['reason']);
        $this->assertStringStartsWith('POST', $rows->firstWhere('amount', 150.25)['reason']);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'posting_adjusted')->count());
    }

    public function test_adjust_needs_own_permission_and_transferred_copy_keeps_the_limit(): void
    {
        $c = $this->charge(200);
        $foa = User::create(['username' => 'FOA1', 'name' => 'FOA', 'email' => 'foa@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $foa->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($foa)->post("/folios/postings/{$c->id}/adjust", ['adjust_amount' => '10', 'reason_code_id' => $this->reason('GOOD')])->assertForbidden();
        $this->actingAs($foa)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertDontSee('data-adjust-form', false);

        $postings = app(PostingService::class);
        $postings->adjust($c, 120, $this->reason('GOOD'), null, $this->admin->id);
        $copy = $postings->transfer($c->fresh(), app(FolioService::class)->window($this->res, 2), $this->admin->id);
        $this->assertSame(-120.0, $postings->adjustedTotal($copy));
        try {
            $postings->adjust($copy, 100, $this->reason('GOOD'), null, $this->admin->id);
            $this->fail('aktarılan kopyada sınır aşıldı');
        } catch (PostingException $e) {
            $this->assertStringContainsString('80,00', $e->getMessage());
        }

        // not zorunlu neden kodu
        DB::table('pms_reason_codes')->where('id', $this->reason('OTHER'))->update(['requires_note' => true]);
        $this->expectException(PostingException::class);
        $postings->adjust($copy, 10, $this->reason('OTHER'), ' ', $this->admin->id);
    }
}
