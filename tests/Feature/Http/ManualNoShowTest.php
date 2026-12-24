<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Elle no-show: ücreti her seferinde personel belirler (yüzde / tutar / ücretsiz), politika varsa öneridir; gece kapanışı kararı değiştirmez. */
class ManualNoShowTest extends ReservationFixtureTestCase
{
    private User $admin;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user();
        $this->clerk = $this->user('FOA');
    }

    /** Fiyat koduna no-show kuralı: ilk gecenin tutarı. */
    private function policy(string $type = 'nights', float $value = 1): void
    {
        $id = DB::table('pms_cancellation_policies')->insertGetId(['property_id' => $this->property, 'code' => 'NS', 'name' => 'No-show']);
        DB::table('pms_cancellation_policy_rules')->insert(['policy_id' => $id, 'days_before_arrival' => 0, 'penalty_type' => $type, 'penalty_value' => $value, 'applies_to_no_show' => true]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['cancellation_policy_id' => $id]);
    }

    private function submit(Reservation $r, array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->from('/reservations')->post("/reservations/{$r->id}/no-show", $data);
    }

    private function dialog(Reservation $r, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->get("/reservations/{$r->id}/no-show")->assertOk();
    }

    /** @return list<float> */
    private function fees(Reservation $r): array
    {
        return DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'no_show_penalty')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    private function decision(Reservation $r): object
    {
        return DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'manual_no_show')->sole();
    }

    private function audit(): void
    {
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue'], null);
        app(NightAuditService::class)->run($this->property);
    }

    public function test_percent_of_first_night_or_stay_is_recalculated_and_posted(): void
    {
        $r = $this->assign($this->book('2026-12-01', '2026-12-04'), 'DBL1');   // 3 × 1000
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '2026-12-01')->update(['amount' => 1200]);
        $this->dialog($r)->assertSee('data-first="120000"', false)->assertSee('data-total="320000"', false)->assertSee(__('pms.nsh.no_policy'))
            ->assertSee('Deneme, Misafir')->assertDontSee('checked', false);
        // istemcinin tutarı eskiyse (arada fiyat değişmiş) reddedilir: ekrandaki tutar = folyodaki tutar
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '50', 'fee_basis' => 'total', 'fee_shown' => 100000])->assertSessionHas('error');
        $this->assertSame('confirmed', $r->fresh()->status);

        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '12,5', 'fee_basis' => 'total', 'fee_shown' => 40000])->assertSessionHasNoErrors()->assertSessionHas('status');
        $r = $r->fresh();
        $this->assertSame(['no_show', null, 'percent'], [$r->status, $r->room_id, $r->no_show_fee_method]);
        $this->assertSame([400.0], $this->fees($r));
        $posting = DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'no_show_penalty')->first();
        $this->assertSame('105', DB::table('pms_transaction_codes')->where('id', $posting->transaction_code_id)->value('code'));
        $this->assertStringContainsString('12,5', $posting->note);
        $this->assertStringContainsString('3.200,00', $posting->note);
        $new = json_decode($this->decision($r)->new_values, true);
        $this->assertEquals(['percent', 12.5, 'total', 3200, 400], [$new['method'], $new['percent'], $new['basis'], $new['basis_amount'], $new['amount']]);
        $this->assertSame('manual', DB::table('pms_reservation_status_logs')->where('reservation_id', $r->id)->where('to_status', 'no_show')->value('source'));
        $this->assertSame(0, (int) $this->inventory('2026-12-02')->sold_definite);

        $b = $this->book('2026-12-01', '2026-12-04');
        $this->submit($b, ['fee_method' => 'percent', 'fee_percent' => '100', 'fee_basis' => 'first'])->assertSessionHas('status');
        $this->assertSame([1000.0], $this->fees($b));
    }

    /** Other CA oda fiyatına girmez ama kişi başı pansiyonda çocuktur: yüzdenin esası gece kapanışının yazacağı tutarla aynı. */
    public function test_basis_counts_other_children_like_the_night_audit(): void
    {
        DB::table('pms_rate_amounts')->update(['child_band_2' => 300]);
        $package = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'EXT', 'name' => 'Kahvaltı', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => 100, 'amount_child' => 50]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['package_id' => $package]);
        $book = fn () => $this->book('2026-12-01', '2026-12-03', ['child_bands' => [2 => 1, 4 => 1]]);
        $r = $book();
        $this->assertSame([1, 2], [(int) $r->fresh()->child_other, (int) $r->fresh()->children]);
        $night = 1000 + 300 + 2 * 100 + 2 * 50;   // Other CA: oda 0, pansiyon çocuk payı
        $this->dialog($r)->assertSee('data-first="'.($night * 100).'"', false)->assertSee('data-total="'.($night * 200).'"', false);
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '50', 'fee_basis' => 'total'])->assertSessionHas('status');
        $this->assertSame([(float) $night], $this->fees($r));

        $stay = $this->checkIn($book(), 'DBL1');
        $this->audit();
        $this->assertEquals($night, DB::table('pms_postings')->where('reservation_id', $stay->id)->where('business_date', '2026-12-01')->sum('amount'));
    }

    public function test_room_takes_the_configured_status(): void
    {
        $r = $this->assign($this->book('2026-12-01', '2026-12-03'), 'DBL1');
        $room = $r->room_id;
        DB::table('pms_rooms')->where('id', $room)->update(['hk_status' => 'inspected']);
        ReservationOptions::save($this->property, ['status_after_no_show' => 'dirty'] + ReservationOptions::get($this->property), null);
        $this->submit($r, ['fee_method' => 'free'])->assertSessionHas('status');
        $this->assertSame('dirty', DB::table('pms_rooms')->where('id', $room)->value('hk_status'));
    }

    public function test_choice_is_required_and_input_is_validated(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        foreach ([[[], 'fee_method'], [['fee_method' => 'x'], 'fee_method'], [['fee_method' => 'percent', 'fee_basis' => 'first'], 'fee_percent'],
            [['fee_method' => 'percent', 'fee_percent' => 'DBL1', 'fee_basis' => 'first'], 'fee_percent'], [['fee_method' => 'percent', 'fee_percent' => '-1', 'fee_basis' => 'first'], 'fee_percent'],
            [['fee_method' => 'percent', 'fee_percent' => '50'], 'fee_basis'], [['fee_method' => 'amount'], 'fee_amount'], [['fee_method' => 'amount', 'fee_amount' => '0'], 'fee_amount']] as [$data, $field]) {
            $this->submit($r, $data)->assertSessionHasErrors($field);
        }
        $this->assertSame('confirmed', $r->fresh()->status);
    }

    /** Politika yoksa resepsiyon düz tutar yazabilir (garantisizde de), not isteğe bağlıdır; ikinci gönderim ikinci ücret yazmaz. */
    public function test_amount_without_policy_needs_no_reason_and_double_submit_posts_once(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03', ['reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('is_guaranteed', false)->value('id')]);
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '1.250,50', 'fee_reason' => 'Telefonla görüşüldü'], $this->clerk)->assertSessionHas('status');
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '1.250,50'], $this->clerk)->assertSessionHas('error');
        $this->assertSame([1250.5], $this->fees($r));
        $this->assertStringContainsString('Telefonla görüşüldü', DB::table('pms_postings')->where('reservation_id', $r->id)->value('note'));
        $this->assertSame('Telefonla görüşüldü', $this->decision($r)->note);
    }

    public function test_policy_is_suggested_and_a_deviation_needs_a_reason(): void
    {
        $this->policy();
        $r = $this->book('2026-12-01', '2026-12-03');
        $this->dialog($r)->assertSee('1.000,00')->assertSee('data-suggested="100000"', false);
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '500'])->assertSessionHasErrors('fee_reason');
        $this->submit($r, ['fee_method' => 'free'])->assertSessionHasErrors('fee_reason');
        $this->assertSame('confirmed', $r->fresh()->status);
        // politikayla aynı tutar: neden gerekmez, yüzdeyle bulunsa da
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '100', 'fee_basis' => 'first'])->assertSessionHas('status');
        $this->assertSame([1000.0], $this->fees($r));

        $b = $this->book('2026-12-01', '2026-12-03');
        $this->submit($b, ['fee_method' => 'amount', 'fee_amount' => '500', 'fee_reason' => 'Müdür onayı'])->assertSessionHas('status');
        $this->assertSame([500.0], $this->fees($b));
        $this->assertEquals(1000, json_decode($this->decision($b)->old_values, true)['policy']);

        // politikayı değiştirme yetkisi olmayan (iptaldeki kural): politika tutarı yazılır, girilen yok sayılır
        $c = $this->book('2026-12-01', '2026-12-03');
        $this->dialog($c, $this->clerk)->assertSee('1.000,00')->assertDontSee('name="fee_method"', false);
        $this->submit($c, ['fee_method' => 'free'], $this->clerk)->assertSessionHas('status');
        $this->assertSame([1000.0], $this->fees($c));
        $this->assertSame('policy', $c->fresh()->no_show_fee_method);
    }

    /** Garantisize politika uygulanmaz (gece kapanışındaki kural): "ücretsiz" önerilir, ücret yazılabilir ve neden istenmez. */
    public function test_non_guaranteed_suggests_no_fee(): void
    {
        $this->policy();
        $type = (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('is_guaranteed', false)->value('id');
        $r = $this->book('2026-12-01', '2026-12-03', ['reservation_type_id' => $type]);
        $this->dialog($r, $this->clerk)->assertSee(__('pms.nsh.not_guaranteed'))->assertSee('value="free" checked', false);
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '300'], $this->clerk)->assertSessionHas('status');
        $this->assertSame([300.0], $this->fees($r));
    }

    /** Ücret vergi dahildir: vergi hariç kodda da ekrandaki tutar folyoya aynen geçer. */
    public function test_fee_is_tax_included_on_a_tax_exclusive_code(): void
    {
        DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '105')->update(['is_tax_inclusive' => false]);
        $r = $this->book('2026-12-01', '2026-12-03');
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '50', 'fee_basis' => 'first'])->assertSessionHas('status');
        $this->assertSame([500.0], $this->fees($r));
        $this->assertSame(500.0, (float) DB::table('pms_folios')->where('reservation_id', $r->id)->value('balance'));
    }

    public function test_foreign_currency_uses_the_rate_of_the_night_and_missing_rate_is_refused(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['currency_code' => 'EUR', 'amount' => 100]);
        DB::table('pms_exchange_rates')->where('currency_code', 'EUR')->delete();
        $this->dialog($r)->assertSee(__('pms.nsh.err_no_rate', ['currency' => 'EUR']));
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '50', 'fee_basis' => 'total'])->assertSessionHas('error', __('pms.nsh.err_no_rate', ['currency' => 'EUR']));
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->rate('2026-12-01', 50);
        $this->rate('2026-12-02', 60);
        $this->submit($r, ['fee_method' => 'percent', 'fee_percent' => '50', 'fee_basis' => 'total'])->assertSessionHas('status');
        // Sözleşme kuru (docs/20 §14): kayıt günü 01.12 = 50, iki gece de aynı kurla: %50 × (100 + 100) × 50 = 5.000,00
        $this->assertSame([5000.0], $this->fees($r));
    }

    private function rate(string $date, float $rate): void
    {
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => $date, 'rate_type' => 'day',
            'buy_rate' => $rate, 'sell_rate' => $rate, 'posting_rate' => $rate]);
    }

    public function test_future_arrival_wrong_status_permission_and_running_audit_are_refused(): void
    {
        $future = $this->book('2026-12-02', '2026-12-04');
        $this->dialog($future)->assertSee(__('pms.nsh.err_future', ['date' => '02.12.2026']))->assertSee('data-blocks-submit', false);
        $this->submit($future, ['fee_method' => 'free'])->assertSessionHas('error', __('pms.nsh.err_future', ['date' => '02.12.2026']));
        $in = $this->checkIn($this->book('2026-12-01', '2026-12-02'), 'DBL1');
        $this->submit($in, ['fee_method' => 'free'])->assertSessionHas('error');
        $this->assertSame(['confirmed', 'in_house'], [$future->fresh()->status, $in->fresh()->status]);

        $r = $this->book('2026-12-01', '2026-12-02');
        $hk = $this->user('HKA');
        $this->actingAs($hk)->get("/reservations/{$r->id}/no-show")->assertForbidden();
        $this->actingAs($hk)->post("/reservations/{$r->id}/no-show", ['fee_method' => 'free'])->assertForbidden();

        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running', 'started_at' => now(), 'heartbeat_at' => now()]);
        $this->submit($r, ['fee_method' => 'free'])->assertSessionHas('error', __('pms.err.audit_night_blocked', ['date' => '01.12.2026']));
        $this->assertSame('confirmed', $r->fresh()->status);
    }

    /** Personelin kararı (ücretsiz / başka tutar / yazılıp geri alınmış) kesindir: o günün kapanışı ceza eklemez; işaretlenmeyeni kapanış yapar. */
    public function test_night_audit_respects_the_decision(): void
    {
        $this->policy();
        \App\Support\GlobalSettings::save($this->property, 'policies', ['no_show_action' => 'automatic'], null);   // Policies 6 → No show: Automatic
        $free = $this->book('2026-12-01', '2026-12-03');
        $less = $this->book('2026-12-01', '2026-12-03');
        $this->submit($free, ['fee_method' => 'free', 'fee_reason' => 'Hastalık'])->assertSessionHas('status');
        $this->submit($less, ['fee_method' => 'amount', 'fee_amount' => '250', 'fee_reason' => 'Anlaşma'])->assertSessionHas('status');
        $posting = \App\Domain\Cashiering\Models\Posting::query()->where('reservation_id', $less->id)->where('source', 'no_show_penalty')->firstOrFail();
        app(PostingService::class)->reverse($posting, null, 'Vazgeçildi', $this->admin->id);
        $auto = $this->book('2026-12-01', '2026-12-03');

        $this->audit();
        $this->assertSame([], $this->fees($free));
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('reservation_id', $less->id)->sum('balance'));
        $this->assertSame(['no_show', null], [$auto->fresh()->status, $auto->fresh()->no_show_fee_method]);
        $this->assertSame([1000.0], $this->fees($auto));
    }

    /** Geri alma iptaldekiyle aynı: ceza sorulur; tutulan ceza ikinci no-show'da yeniden yazılmaz. Karar silinir, kapanış yeniden geçerlidir. */
    public function test_reinstate_clears_the_decision_and_a_kept_fee_is_not_repeated(): void
    {
        $r = $this->book('2026-12-01', '2026-12-04');
        $this->dialog($r)->assertSee(__('pms.nsh.reinstate_hint'));
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '400'])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate")->assertSessionHas('reinstate_penalty');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate", ['penalty_decision' => 1])->assertSessionHas('status');
        $this->assertSame(['confirmed', null], [$r->fresh()->status, $r->fresh()->no_show_fee_method]);

        $this->dialog($r)->assertSee(__('pms.nsh.existing', ['amount' => '400,00 TRY']))->assertDontSee('name="fee_method"', false);
        $this->submit($r)->assertSessionHas('status');
        $this->assertSame([400.0], $this->fees($r));
        $this->assertSame('kept', $r->fresh()->no_show_fee_method);
    }

    /** Depozito iptaldeki gibi folyoda kalır: ücret düşülür, kapalı rezervasyonun folyosunda ödeme / iade alınır. */
    public function test_deposit_stays_on_the_folio_and_the_folio_stays_usable(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        app(DepositService::class)->request($r->fresh(), '2026-12-01', 1500, 'TRY');
        $deposit = TransactionCode::query()->where('property_id', $this->property)->where('type', 'deposit')->firstOrFail();
        $cash = TransactionCode::query()->where('property_id', $this->property)->where('payment_kind', 'cash')->firstOrFail();
        $shift = app(CashierService::class)->openShift($this->property, $this->admin)?->id;
        $folio = app(FolioService::class)->window($r->fresh(), 1);
        app(PostingService::class)->payment($folio, $deposit, 1000, null, ['shift_id' => $shift, 'posted_by' => $this->admin->id]);
        $this->submit($r, ['fee_method' => 'amount', 'fee_amount' => '600'])->assertSessionHas('status');
        $this->assertSame('cancelled', DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->value('status'));
        $this->assertSame(-400.0, (float) $folio->fresh()->balance);
        $this->actingAs($this->admin)->get(route('billing.reservation', $r))->assertOk();
        app(PostingService::class)->payment($folio->fresh(), $cash, -400, null, ['shift_id' => $shift, 'posted_by' => $this->admin->id]);
        $this->assertSame(0.0, (float) $folio->fresh()->balance);
    }

    public function test_buttons_on_navigator_and_card(): void
    {
        $r = $this->book('2026-12-01', '2026-12-03');
        $url = "/reservations/{$r->id}/no-show";
        $this->actingAs($this->clerk)->get('/reservations?f=upcoming')->assertOk()->assertSee('data-action="noShow"', false)->assertSee($url)->assertSee('id="no-show-dialog"', false);
        $this->actingAs($this->clerk)->get("/reservations/{$r->id}")->assertOk()->assertSee('data-modal-open="no-show-dialog"', false)->assertSee('data-remote-url', false);
        $this->submit($r, ['fee_method' => 'free'])->assertSessionHas('status');
        $this->actingAs($this->clerk)->get("/reservations/{$r->id}")->assertOk()->assertDontSee('no-show-dialog', false);
    }
}
