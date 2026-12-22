<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\NoShowPenalty;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** SORU-19/8: NoShowPenalty::apply — yalnız no-show kuralı, tekrar çağrıda tek kayıt, aktarılan ceza sayılır, çevrilen ceza yeniden yazılır. */
class NoShowPenaltyTest extends DomainTestCase
{
    private Reservation $res;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; Arslan 03.12 gelişli
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
    }

    private function policy(bool $noShow): void
    {
        $code = 'NS'.(int) $noShow;
        $this->actingAs($this->admin)->post('/settings/policies/cancellation', ['code' => $code, 'name' => 'No-show'])->assertSessionHas('status');
        $id = (int) DB::table('pms_cancellation_policies')->where('property_id', $this->property)->where('code', $code)->value('id');
        $this->actingAs($this->admin)->post("/settings/policies/cancellation/{$id}/rules", ['days_before_arrival' => 0, 'penalty_type' => 'nights', 'penalty_value' => '1']
            + ($noShow ? ['applies_to_no_show' => 1] : []))->assertSessionHas('status');
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['cancellation_policy_id' => $id]);
        $this->res->refresh();
    }

    private function penalties(): array
    {
        return Posting::query()->whereIn('folio_id', DB::table('pms_folios')->where('reservation_id', $this->res->id)->pluck('id'))
            ->where('source', 'no_show_penalty')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    public function test_no_policy_or_non_no_show_rule_posts_nothing(): void
    {
        $service = app(NoShowPenalty::class);
        $this->assertNull($service->apply($this->res));
        $this->policy(false);
        $this->assertNull($service->apply($this->res));
        $this->assertSame([], $this->penalties());
        $this->assertFalse(DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $this->res->id)->where('action', 'no_show_penalty')->exists());
    }

    public function test_apply_is_idempotent_follows_transfers_and_reposts_after_reversal(): void
    {
        $this->policy(true);
        $first = (float) DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->orderBy('stay_date')->value('amount');
        $this->assertGreaterThan(0, $first);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['status' => 'no_show']);
        $this->res->refresh();
        $service = app(NoShowPenalty::class);

        $posting = $service->apply($this->res, $this->admin->id);
        $this->assertNotNull($posting);
        $this->assertSame([$first], $this->penalties());
        $this->assertNull($service->apply($this->res));   // ikinci çağrı: yeni kayıt yok
        $this->assertSame([$first], $this->penalties());
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_id', $this->res->id)->where('action', 'no_show_penalty')->count());

        // 2. pencereye aktarılan ceza hâlâ geçerli sayılır
        $copy = app(PostingService::class)->transfer($posting, app(FolioService::class)->window($this->res, 2), $this->admin->id);
        $this->assertNull($service->apply($this->res));
        // Ceza düzeltmeyle kaldırılırsa sonraki çağrı yeniden yazar
        app(PostingService::class)->reverse($copy->fresh(), null, 'Feragat', $this->admin->id);
        $this->assertNotNull($service->apply($this->res));
        $this->assertNull($service->apply($this->res));

        $this->assertSame(2, DB::table('pms_audit_logs')->where('auditable_id', $this->res->id)->where('action', 'no_show_penalty')->count());

        // İptal edilmiş rezervasyonda ceza yazılmaz (çevrilmemiş ceza olmasa bile)
        foreach (Posting::query()->whereIn('folio_id', DB::table('pms_folios')->where('reservation_id', $this->res->id)->pluck('id'))
            ->where('source', 'no_show_penalty')->whereNull('reversed_by_id')->whereNull('reversal_of_id')->get() as $p) {
            app(PostingService::class)->reverse($p, null, 'Feragat', $this->admin->id);
        }
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['status' => 'cancelled']);
        $this->assertFalse($service->posted(Reservation::query()->findOrFail($this->res->id)));
        $this->assertNull($service->apply(Reservation::query()->findOrFail($this->res->id)));
    }

    /** No-show adımı ile ceza arasında yeniden etkinleştirilen (ya da hiç no-show olmamış) rezervasyona ceza yazılmaz. */
    public function test_reservation_that_is_not_a_no_show_any_more_gets_no_penalty(): void
    {
        $this->policy(true);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['status' => 'no_show']);
        $stale = $this->res->fresh();   // kapanışın listesi
        foreach (['confirmed', 'tentative', 'waitlist', 'inquiry'] as $status) {
            DB::table('pms_reservations')->where('id', $stale->id)->update(['status' => $status]);
            $this->assertNull(app(NoShowPenalty::class)->apply($stale), $status);
        }
        $this->assertSame([], $this->penalties());
    }
}
