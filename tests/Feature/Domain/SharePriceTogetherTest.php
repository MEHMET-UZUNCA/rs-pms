<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Support\Facades\DB;

/** SORU-50 — Suite8 "Calculate Share Price Together" (Reservation Manual 8.9, s. 110–112): odanın fiyatı toplam kişiye göre, pay kişi başına. */
class SharePriceTogetherTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pms_rate_amounts')->where('rate_code_id', $this->rate)->update(['price_1' => 100, 'price_2' => 150, 'price_3' => 200, 'price_4' => 260, 'child_band_1' => 30]);
        $this->together(true);
    }

    private function together(bool $on): void
    {
        ReservationOptions::save($this->property, ['calculate_share_price_together' => $on], null);
    }

    private function sharers(string $price, array $adults = [2, 1], array $extra = []): array
    {
        $all = [];
        foreach ($adults as $i => $n) {
            $all[] = $r = $this->book('2026-12-01', '2026-12-03', ($extra[$i] ?? []) + ['adults' => $n]);
            if ($i > 0) {
                $this->svc->share($all[0]->fresh(), $r, null, $i === 1 ? $price : null);
            }
        }

        return array_map(fn ($r) => $r->fresh(), $all);
    }

    /** @return list<float> kayıtların o geceki tutarı */
    private function amounts(array $all, string $date = '2026-12-01'): array
    {
        return array_map(fn ($r) => (float) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $date)->where('status', '<>', 'cancelled')->value('amount'), $all);
    }

    public function test_manual_example_and_off_by_default(): void
    {
        $this->assertFalse(ReservationOptions::DEFAULTS['calculate_share_price_together']);
        $this->assertSame([133.33, 66.67], $this->amounts($this->sharers('split')));   // kılavuzdaki örnek: 3 kişi 200
        DB::table('pms_reservations')->update(['status' => 'cancelled']);
        $this->refreshInventory();
        $this->together(false);
        $this->assertSame([75.0, 50.0], $this->amounts($this->sharers('split')));   // kapalı: her kaydın kendi fiyatı ÷ kayıt sayısı
    }

    public function test_full_pays_for_everyone_and_leaving_restores_own_price(): void
    {
        [$a, $b] = $all = $this->sharers('full');
        $this->assertSame([200.0, 0.0], $this->amounts($all));
        $this->actingAs($this->user())->get("/reservations/{$a->id}")->assertOk()->assertSee('data-share-full-hint', false)->assertSee('data-share-together', false);
        $this->svc->unshare($b->fresh());
        $this->assertSame([150.0, 100.0], $this->amounts($all));
        $this->assertFalse($b->fresh()->share_rate_together || $a->fresh()->share_rate_together);
    }

    public function test_setting_change_leaves_existing_shares_until_the_price_is_applied_again(): void
    {
        $this->together(false);
        [$a, $b] = $all = $this->sharers('split');
        $this->together(true);
        $this->assertSame([75.0, 50.0], $this->amounts($all));
        $this->svc->changeDates($a->fresh(), '2026-12-01', '2026-12-04');   // başka değişiklik de eski hesabı korur
        $this->svc->update($a->fresh(), ['adults' => 3]);
        $this->assertSame([100.0, 50.0], $this->amounts($all));   // kapalıyken pay kendi fiyatındandır: diğerinin kişi sayısı b'yi etkilemez
        $this->svc->update($a->fresh(), ['adults' => 2]);
        $this->svc->changeShareRate($a->fresh(), 'split');
        $this->assertSame([133.33, 66.67], $this->amounts($all));
        $this->together(false);
        $this->svc->update($b->fresh(), ['adults' => 2]);   // seçim yapıldığı andaki ayar grupta kalır
        $this->assertSame([130.0, 130.0], $this->amounts($all));
    }

    public function test_person_change_and_early_leave_follow_on_the_partner(): void
    {
        [$a, $b] = $all = $this->sharers('split', [1, 1]);
        $this->assertSame([75.0, 75.0], $this->amounts($all));
        app(NightPriceService::class)->change($b->fresh(), ['2026-12-02' => 90], $this->rateReason());
        $this->svc->update($a->fresh(), ['adults' => 2]);
        $this->assertSame([133.33, 66.67], $this->amounts($all));
        $this->assertSame([133.33, 90.0], $this->amounts($all, '2026-12-02'));   // elle fiyatlı gece değişmez
        $this->assertTrue(DB::table('pms_audit_logs')->where('action', 'share_price_changed')->where('auditable_id', $b->id)->exists());
        DB::table('pms_child_age_bands')->where('band', 1)->update(['free_of_charge' => true]);
        $this->svc->update($a->fresh(), ['adults' => 1, 'child_bands' => [1 => 1]]);   // ücretsiz kategorideki çocuk pay ödemez
        $this->assertSame([75.0, 75.0], $this->amounts($all));
        DB::table('pms_child_age_bands')->where('band', 1)->update(['free_of_charge' => false]);
        $this->svc->changeShareRate($a->fresh(), 'split');   // çocuk da kişidir: 2 yetişkin 150 + çocuk 30 = 180
        $this->assertSame([120.0, 60.0], $this->amounts($all));
        $this->assertEqualsWithDelta(array_sum($this->amounts([$b])) + 90, (float) $b->fresh()->total_room_amount, 0.001);
        $this->svc->changeDates($a->fresh(), '2026-12-01', '2026-12-02');
        $this->svc->changeDates($b->fresh(), '2026-12-01', '2026-12-04');
        $this->assertSame([100.0], $this->amounts([$b], '2026-12-03'));   // odada tek: kendi fiyatı
    }

    public function test_different_codes_and_three_sharers_keep_the_cents(): void
    {
        $other = $this->rateCode('QOTH');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $other, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 200, 'price_2' => 300, 'price_3' => 400]);
        $all = $this->sharers('split', [2, 1], [1 => ['rate_code_id' => $other]]);
        $this->assertSame([133.33, 133.33], $this->amounts($all));   // her kayıt kendi koduyla: 200 × 2/3 ve 400 × 1/3
        DB::table('pms_reservations')->update(['status' => 'cancelled']);
        $this->refreshInventory();
        $all = $this->sharers('split', [1, 1, 1]);
        $this->assertSame([66.67, 66.67, 66.66], $this->amounts($all));
    }

    public function test_included_package_counts_each_person_once_in_audit_and_proforma(): void
    {
        $board = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'QBB', 'name' => 'Kahvaltı', 'type' => 'board', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => true]);
        DB::table('pms_package_elements')->insert(['package_id' => $board, 'transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => 10, 'amount_child' => 5]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['package_id' => $board]);
        foreach (['split' => [['100' => 113.33, '110' => 20.0], ['100' => 56.67, '110' => 10.0]], 'full' => [['100' => 180.0, '110' => 20.0], []]] as $price => $expected) {
            DB::beginTransaction();
            [$a, $b] = $all = $this->sharers($price);
            $this->assertSame($price === 'split' ? ['20.00', '10.00'] : ['20.00', '0.00'],
                array_map(fn ($r) => (string) $r->nightRows()->where('stay_date', '2026-12-01')->value('package_included_amount'), $all));
            $this->checkIn($a, 'DBL1');
            $this->svc->checkIn($b->fresh());
            $proforma = array_map(fn ($r) => (float) (app(ProformaService::class)->nightTotals($r->fresh())['2026-12-01']['amount'] ?? 0), $all);
            app(NightAuditService::class)->run($this->property);
            $posted = array_map(fn ($r) => DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
                ->where('f.reservation_id', $r->id)->where('p.stay_date', '2026-12-01')->orderBy('t.code')->pluck('p.amount', 't.code')->map(fn ($x) => (float) $x)->all(), $all);
            $this->assertEquals($expected, $posted);
            $this->assertEqualsWithDelta(200.0, array_sum(array_map('array_sum', $posted)), 0.001);
            foreach ($all as $i => $r) {
                $this->assertEqualsWithDelta($proforma[$i], array_sum($posted[$i]), 0.001);
            }
            DB::rollBack();
        }
    }

    public function test_setting_screen(): void
    {
        $this->actingAs($this->user());
        $this->assertMatchesRegularExpression('/name="calculate_share_price_together" value="1"[^>]* checked/', $this->get('/settings/reservation-options?tab=guests')->assertOk()->getContent());
        $time = ['check_in_time' => '14:00', 'check_out_time' => '12:00', 'day_use_check_in_time' => '14:00', 'day_use_check_out_time' => '18:00'];
        $status = array_fill_keys(['status_after_check_in', 'status_after_check_out', 'status_after_audit_occupied', 'status_after_no_show'], 'none');
        $this->put('/settings/reservation-options', ['tab' => 'guests', 'multiple_guest_profile' => '1', 'calculate_share_price_together' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse(ReservationOptions::get($this->property)['calculate_share_price_together']);
    }

    private function refreshInventory(): void
    {
        DB::table('pms_reservation_nights')->update(['status' => 'cancelled']);
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, \Carbon\CarbonImmutable::parse('2026-12-01'), \Carbon\CarbonImmutable::parse('2026-12-05'));
    }
}
