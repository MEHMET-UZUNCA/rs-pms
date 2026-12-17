<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\RebateService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 5: Suite8 Rebate — indirim kodu tanımı, rezervasyona bağlama, harcamayla kendiliğinden indirim kaydı, ücretsiz adet, ters kayıt. */
class RebateTest extends DomainTestCase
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
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
    }

    private function rebateCode(array $rules): int
    {
        $this->actingAs($this->admin)->post('/settings/rebate-codes', ['code' => 'vip', 'name' => 'VIP rebate', 'is_active' => '1'])->assertSessionHasNoErrors();
        $id = (int) DB::table('pms_rebate_codes')->where('code', 'VIP')->value('id');
        foreach ($rules as $rule) {
            $this->actingAs($this->admin)->post("/settings/rebate-codes/{$id}/rules", $rule)->assertSessionHasNoErrors();
        }

        return $id;
    }

    private function charge(string $code, float $amount): Posting
    {
        $folio = app(FolioService::class)->window($this->res, 1);

        return app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code($code)), $amount, 1, null, ['no_routing' => true, 'posted_by' => $this->admin->id]);
    }

    private function discounts(Posting $charge)
    {
        return Posting::query()->where('discount_of_id', $charge->id)->get();
    }

    public function test_setup_screen_and_percent_rule_posts_discount_on_adjustment_code(): void
    {
        $id = $this->rebateCode([['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10']]);
        $this->actingAs($this->admin)->get('/settings/rebate-codes?id='.$id)->assertOk()->assertSee('data-rebate-rules', false)->assertSee('VIP rebate');
        $this->actingAs($this->admin)->post("/settings/rebate-codes/{$id}/rules", ['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '150'])
            ->assertSessionHasErrors('value');

        $before = $this->charge('100', 500);   // bağlamadan önceki kayıt
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $id, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->discounts($before));
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->assertOk()->assertSee('data-rebates', false)->assertSee('VIP rebate');

        $charge = $this->charge('100', 1000);
        $d = $this->discounts($charge);
        $this->assertCount(1, $d);
        $this->assertSame(['discount', -100.0, $id, (int) DB::table('pms_transaction_codes')->where('id', $this->code('100'))->value('adjustment_transaction_code_id')],
            [$d[0]->kind, (float) $d[0]->amount, (int) $d[0]->rebate_code_id, (int) $d[0]->transaction_code_id]);
        $this->assertSame((int) $charge->folio_id, (int) $d[0]->folio_id);

        // Harcama çevrilince indirimi de çevrilir
        app(PostingService::class)->reverse($charge, null, 'test', $this->admin->id);
        $this->assertNotNull($d[0]->fresh()->reversed_by_id);

        // Bağlı kod silinemez; kaldırılınca yeni kayıtlara indirim yazılmaz
        $this->actingAs($this->admin)->delete("/settings/rebate-codes/{$id}")->assertSessionHas('error');
        $link = (int) DB::table('pms_reservation_rebates')->where('reservation_id', $this->res->id)->value('id');
        $this->actingAs($this->admin)->delete("/reservations/{$this->res->id}/rebates/{$link}")->assertSessionHasNoErrors();
        $this->assertCount(0, $this->discounts($this->charge('100', 200)));
    }

    public function test_attach_now_applies_to_open_charges_and_group_rule_amount_is_capped(): void
    {
        $mini = TransactionCode::query()->findOrFail($this->code('350'));
        $id = $this->rebateCode([['transaction_code_group_id' => $mini->group_id, 'type' => 'amount', 'value' => '30']]);
        $small = $this->charge('350', 20);
        $big = $this->charge('350', 80);
        $open = Posting::query()->where('reservation_id', $this->res->id)->where('kind', 'charge')->where('amount', '>', 0)->whereNull('reversed_by_id')
            ->whereNull('invoice_id')->whereIn('transaction_code_id', TransactionCode::query()->where('group_id', $mini->group_id)->pluck('id'))->count();   // demo verisindeki minibar kayıtları dahil
        $this->assertGreaterThanOrEqual(2, $open);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $id, 'apply_from' => 'now'])
            ->assertSessionHas('status', __('pms.rbt.attached', ['count' => $open]));
        $this->assertSame(-20.0, (float) $this->discounts($small)[0]->amount);   // tutar harcamayı geçmez
        $this->assertSame(-30.0, (float) $this->discounts($big)[0]->amount);
        // ikinci kez bağlanmaz
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $id, 'apply_from' => 'now'])->assertSessionHas('error');
        $this->assertCount($open, Posting::query()->where('rebate_code_id', $id)->get());
    }

    public function test_free_count_limits_and_reversal_gives_the_right_back(): void
    {
        $id = $this->rebateCode([['transaction_code_id' => $this->code('350'), 'type' => 'free_count', 'max_count' => '2']]);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $id, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $a = $this->charge('350', 15);
        $b = $this->charge('350', 25);
        $c = $this->charge('350', 35);
        $this->assertSame([-15.0, -25.0], [(float) $this->discounts($a)[0]->amount, (float) $this->discounts($b)[0]->amount]);
        $this->assertCount(0, $this->discounts($c));
        $this->assertSame(2, (int) DB::table('pms_reservation_rebates')->where('rebate_code_id', $id)->value('used_count'));

        app(PostingService::class)->reverse($b, null, 'test', $this->admin->id);   // hak geri gelir
        $this->assertSame(1, (int) DB::table('pms_reservation_rebates')->where('rebate_code_id', $id)->value('used_count'));
        $this->assertSame(-45.0, (float) $this->discounts($this->charge('350', 45))[0]->amount);
        // indirim kodlu kayda ya da ödemeye indirim yazılmaz; kayıtların toplamı folyo bakiyesine uyar
        $folio = app(FolioService::class)->window($this->res, 1)->fresh();
        $this->assertEqualsWithDelta((float) Posting::query()->where('folio_id', $folio->id)->sum('amount'), (float) $folio->balance, 0.001);
    }

    /** Ücretsiz adet indirimi harcamayla aktarıldıktan sonra çevrilirse hak yine geri gelir. */
    public function test_free_count_right_comes_back_after_transfer(): void
    {
        $id = $this->rebateCode([['transaction_code_id' => $this->code('350'), 'type' => 'free_count', 'max_count' => '1']]);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $id, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $charge = $this->charge('350', 15);
        $this->assertSame(1, (int) DB::table('pms_reservation_rebates')->where('rebate_code_id', $id)->value('used_count'));
        $copy = app(PostingService::class)->transfer($charge, app(FolioService::class)->window($this->res, 2), $this->admin->id);
        $moved = Posting::query()->where('kind', 'discount')->where('discount_of_id', $copy->id)->sole();
        $root = Posting::query()->where('kind', 'discount')->where('discount_of_id', $charge->id)->sole();
        $this->assertSame([$id, $root->note], [(int) $moved->rebate_code_id, $moved->note]);   // L1: kod ve ücretsiz adet notu kopyada

        app(PostingService::class)->reverse($moved, null, 'test', $this->admin->id);
        $this->assertSame(0, (int) DB::table('pms_reservation_rebates')->where('rebate_code_id', $id)->value('used_count'));
    }

    /** HATA-86: aktarılan kopyaya ikinci indirim yazılmaz; ileti indirimi gerçekten yazan kodu gösterir. */
    public function test_transferred_copy_is_not_discounted_twice(): void
    {
        $vip = $this->rebateCode([['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10']]);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $vip, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $charge = $this->charge('100', 1000);
        $this->assertCount(1, $this->discounts($charge));

        // harcama ikinci pencereye aktarılınca bağlı indirimi de onunla gider; sonra indirim ayrıca üçüncü pencereye aktarılır
        $postings = app(PostingService::class);
        $window2 = app(FolioService::class)->window($this->res, 2);
        $copy = $postings->transfer($charge, $window2, $this->admin->id);
        $moved = app(RebateService::class)->discountOf($copy->fresh());
        $this->assertSame([(int) $window2->id, -100.0], [(int) $moved->folio_id, (float) $moved->amount]);
        $ids = [$charge->id, $this->discounts($charge)[0]->id];   // 1. pencerede harcama, indirim ve ikisinin aktarım ters kaydı = 0
        $this->assertSame(0.0, round((float) Posting::query()->where('folio_id', $charge->folio_id)->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('reversal_of_id', $ids))->sum('amount'), 2));
        $postings->transfer($moved, app(FolioService::class)->window($this->res, 3), $this->admin->id);
        $this->assertNotNull(app(RebateService::class)->discountOf($copy->fresh()));

        $this->actingAs($this->admin)->post('/settings/rebate-codes', ['code' => 'gold', 'name' => 'Gold', 'is_active' => '1'])->assertSessionHasNoErrors();
        $gold = (int) DB::table('pms_rebate_codes')->where('code', 'GOLD')->value('id');
        $this->actingAs($this->admin)->post("/settings/rebate-codes/{$gold}/rules", ['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '50'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $gold, 'apply_from' => 'now'])
            ->assertSessionHas('status', fn ($m) => str_ends_with($m, __('pms.rbt.skipped', ['count' => 1, 'codes' => 'VIP'])));
        $this->assertSame(0, Posting::query()->where('kind', 'discount')->where('rebate_code_id', $gold)->whereIn('discount_of_id', [$charge->id, $copy->id])->count());
        $this->assertNull(app(RebateService::class)->apply($copy->fresh(), $this->admin->id));

        // indirim gerçekten çevrilirse kopya yeniden indirim alabilir
        $live = Posting::query()->where('kind', 'discount')->whereNull('reversed_by_id')->whereNotNull('transfer_from_id')->sole();
        $postings->reverse($live, null, 'test', $this->admin->id);
        $this->assertNull(app(RebateService::class)->discountOf($copy->fresh()));
    }

    /** Harcamayla taşınan indirimin kopyası yeni harcama kopyasına bağlanır; kopya çevrilince indirimi de çevrilir. */
    public function test_moved_discount_links_to_the_charge_copy(): void
    {
        $vip = $this->rebateCode([['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10']]);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $vip, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $charge = $this->charge('100', 1000);
        $postings = app(PostingService::class);
        $copy = $postings->transfer($charge, app(FolioService::class)->window($this->res, 2), $this->admin->id);
        $moved = Posting::query()->where('kind', 'discount')->where('folio_id', $copy->folio_id)->sole();
        $this->assertSame((int) $copy->id, (int) $moved->discount_of_id);

        // indirim ayrıca başka pencereye aktarılsa da bağ korunur
        $again = $postings->transfer($moved, app(FolioService::class)->window($this->res, 3), $this->admin->id);
        $this->assertSame((int) $copy->id, (int) $again->discount_of_id);
        // L1: indirim kodu kopyalarda veritabanına yazılır (raporlar ve indirim listesi kodu görür)
        $this->assertSame([$vip, $vip], [(int) $moved->fresh()->rebate_code_id, (int) $again->fresh()->rebate_code_id]);

        $postings->reverse($copy->fresh(), null, 'test', $this->admin->id);
        $this->assertNotNull($again->fresh()->reversed_by_id);
    }

    /** Bakiyeli çıkışta bütün kayıtlar hesaba aktarılırken harcamayla taşınan indirim ikinci kez aktarılmaz (çıkış hata vermez). */
    public function test_check_out_to_account_moves_charge_and_its_discount_once(): void
    {
        $vip = $this->rebateCode([['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10']]);
        $this->actingAs($this->admin)->post("/reservations/{$this->res->id}/rebates", ['rebate_code_id' => $vip, 'apply_from' => 'future_only'])->assertSessionHasNoErrors();
        $charge = $this->charge('100', 1000);
        $balance = (float) $this->res->folios()->where('status', 'open')->sum('balance');

        $this->actingAs($this->admin)->post("/folios/reservations/{$this->res->id}/check-out", ['to_account' => 1, 'alerts_seen' => 1])->assertSessionHas('status');
        $this->assertSame('checked_out', $this->res->fresh()->status);
        $discount = $this->discounts($charge)[0];
        $this->assertSame(1, Posting::query()->where('transfer_from_id', $discount->id)->count());
        $account = Folio::whereNull('reservation_id')->where('payee_profile_id', $this->res->profile_id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta($balance, (float) $account->balance, 0.001);
    }

    /** İndirim kodunun kendisine kural kurulmaz; aynı kodda aynı kapsamda ikinci kural reddedilir. */
    public function test_rule_on_discount_code_and_overlapping_rule_are_rejected(): void
    {
        $id = $this->rebateCode([['transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => '10']]);
        $url = "/settings/rebate-codes/{$id}/rules";
        $this->actingAs($this->admin)->post($url, ['transaction_code_id' => $this->code('100'), 'type' => 'amount', 'value' => '50'])
            ->assertSessionHasErrors(['transaction_code_id' => __('pms.rbt.err_overlap')]);
        $other = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->where('id', '!=', $this->code('100'))->value('id');
        $this->actingAs($this->admin)->post($url, ['transaction_code_id' => $other, 'discount_transaction_code_id' => $other, 'type' => 'percent', 'value' => '5'])
            ->assertSessionHasErrors(['transaction_code_id' => __('pms.rbt.err_self')]);
        DB::table('pms_transaction_codes')->where('id', $other)->update(['is_discount' => true]);
        $this->actingAs($this->admin)->post($url, ['transaction_code_id' => $other, 'type' => 'percent', 'value' => '5'])
            ->assertSessionHasErrors(['transaction_code_id' => __('pms.rbt.err_self')]);
        $group = (int) DB::table('pms_transaction_codes')->where('id', $this->code('100'))->value('group_id');
        $this->actingAs($this->admin)->post($url, ['transaction_code_group_id' => $group, 'type' => 'percent', 'value' => '5'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($url, ['transaction_code_group_id' => $group, 'type' => 'percent', 'value' => '7'])
            ->assertSessionHasErrors(['transaction_code_group_id' => __('pms.rbt.err_overlap')]);
        $this->assertSame(2, DB::table('pms_rebate_code_rules')->where('rebate_code_id', $id)->count());
    }
}
