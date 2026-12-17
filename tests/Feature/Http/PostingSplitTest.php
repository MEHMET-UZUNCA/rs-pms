<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Split: kaydı tutar / yüzde / adetle ikiye bölme — aynı kod, aynı vergi, toplam aslına eşit; faturalı kayıt bölünmez. */
class PostingSplitTest extends DomainTestCase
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

    private function charge(string $code, float $amount, float $qty = 1): Posting
    {
        $folio = app(FolioService::class)->window($this->res, 1);

        return app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code($code)), $amount, $qty, null, ['no_routing' => true, 'posted_by' => $this->admin->id]);
    }

    /** @param  array<int, Posting>  $parts */
    private function assertSumsTo(Posting $original, array $parts): void
    {
        foreach (['amount', 'net_amount', 'tax_amount'] as $col) {
            $this->assertEqualsWithDelta((float) $original->$col, array_sum(array_map(fn ($p) => (float) $p->$col, $parts)), 0.001, $col);
        }
        $orig = DB::table('pms_posting_taxes')->where('posting_id', $original->id)->get()->keyBy('tax_id');
        foreach ($orig as $taxId => $line) {
            $sum = DB::table('pms_posting_taxes')->whereIn('posting_id', array_map(fn ($p) => $p->id, $parts))->where('tax_id', $taxId)->get();
            $this->assertEqualsWithDelta((float) $line->tax_amount, (float) $sum->sum('tax_amount'), 0.001);
            $this->assertEqualsWithDelta((float) $line->base_amount, (float) $sum->sum('base_amount'), 0.001);
            $this->assertSame([(float) $line->rate], $sum->pluck('rate')->map(fn ($r) => (float) $r)->unique()->values()->all());
        }
        foreach ($parts as $p) {
            $this->assertSame((int) $original->transaction_code_id, (int) $p->transaction_code_id);
            $this->assertSame((int) $original->folio_id, (int) $p->folio_id);
        }
    }

    public function test_split_by_amount_on_screen_keeps_code_tax_and_total(): void
    {
        $c = $this->charge('100', 1000);
        $folio = (float) $c->folio->fresh()->balance;
        $this->actingAs($this->admin)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-split-form', false)->assertSee('data-url-split', false);

        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/split", ['split_mode' => 'amount', 'split_value' => '300,50'])
            ->assertSessionHas('status', 'Posting split: 300,50 + 699,50.');
        $c->refresh();
        $reversal = Posting::query()->findOrFail($c->reversed_by_id);
        $this->assertSame(['split', -1000.0], [$reversal->kind, (float) $reversal->amount]);
        $parts = Posting::query()->where('folio_id', $c->folio_id)->where('id', '>', $reversal->id)->where('kind', 'charge')->orderBy('id')->get()->all();
        $this->assertSame([300.5, 699.5], array_map(fn ($p) => (float) $p->amount, $parts));
        $this->assertSumsTo($c, $parts);
        $this->assertEqualsWithDelta($folio, (float) $c->folio->fresh()->balance, 0.001);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'posting_split')->count());

        // bölünmüş kayıt tekrar bölünmez; parça bölünür
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/split", ['split_mode' => 'amount', 'split_value' => '10'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/folios/postings/{$parts[0]->id}/split", ['split_mode' => 'amount', 'split_value' => '400'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/folios/postings/{$parts[0]->id}/split", ['split_mode' => 'percent', 'split_value' => '50'])->assertSessionHas('status');
    }

    public function test_split_by_percent_and_quantity(): void
    {
        $c = $this->charge('100', 333.33);
        [$a, $b] = app(PostingService::class)->split($c, 'percent', 33, $this->admin->id);
        $this->assertSame([110.0, 223.33], [(float) $a->amount, (float) $b->amount]);
        $this->assertSumsTo($c->fresh(), [$a, $b]);

        $q = $this->charge('100', 25, 4);   // 4 x 25 = 100
        [$a, $b] = app(PostingService::class)->split($q, 'quantity', 1, $this->admin->id);
        $this->assertSame([25.0, 75.0, 1.0, 3.0], [(float) $a->amount, (float) $b->amount, (float) $a->quantity, (float) $b->quantity]);
        $this->assertSumsTo($q->fresh(), [$a, $b]);

        foreach ([['quantity', 4], ['quantity', 1.5], ['percent', 100], ['amount', 1000]] as [$mode, $value]) {
            try {
                app(PostingService::class)->split($this->charge('100', 25, 4), $mode, $value, $this->admin->id);
                $this->fail("{$mode} {$value} kabul edildi");
            } catch (PostingException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_bound_discount_is_split_with_the_charge(): void
    {
        $this->actingAs($this->admin)->post('/settings/rebate-codes', ['code' => 'vip', 'name' => 'VIP rebate', 'is_active' => '1'])->assertSessionHasNoErrors();
        $vip = (int) DB::table('pms_rebate_codes')->where('code', 'VIP')->value('id');
        $this->actingAs($this->admin)->post("/settings/rebate-codes/{$vip}/rules", ['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $vip, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $c = $this->charge('100', 1000);
        $d = Posting::query()->where('discount_of_id', $c->id)->sole();

        [$a, $b] = app(PostingService::class)->split($c, 'amount', 400, $this->admin->id);
        $this->assertNotNull($d->fresh()->reversed_by_id);
        $da = Posting::query()->where('discount_of_id', $a->id)->where('kind', 'discount')->sole();
        $db = Posting::query()->where('discount_of_id', $b->id)->where('kind', 'discount')->sole();
        $this->assertSame([-40.0, -60.0], [(float) $da->amount, (float) $db->amount]);
    }

    public function test_invoiced_posting_cannot_be_split(): void
    {
        $c = $this->charge('100', 120);
        app(InvoiceService::class)->issue($c->folio->fresh(), ['name' => 'QA'], null, true);
        $c->refresh();
        $this->assertNotNull($c->invoice_id);
        $this->actingAs($this->admin)->post("/folios/postings/{$c->id}/split", ['split_mode' => 'percent', 'split_value' => '50'])
            ->assertSessionHas('error', __('pms.err.invoiced'));
        $this->assertNull($c->fresh()->reversed_by_id);
    }
}
