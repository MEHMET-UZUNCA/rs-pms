<?php

namespace Tests\Feature\Domain;

use App\Domain\Housekeeping\Services\HouseStatusService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\MealPlanService;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Reservations\Support\ReservationOptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Suite8 (Reservation Manual 8.9, s. 233 ve 240–241): çift fiyatı ikiye bölmek — 2 yetişkin + 0 yetişkin + Spread Price; toplam kaybolmaz. */
class ShareZeroAdultsTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pms_rate_amounts')->where('rate_code_id', $this->rate)->update(['price_1' => 100, 'price_2' => 150.01, 'price_3' => 200, 'child_band_1' => 30]);
        $this->assertFalse(ReservationOptions::get($this->property)['calculate_share_price_together']);   // otelin Fidelio ayarı: kapalı
    }

    /** İki kayıt paylaşır, ikincisi 0 yetişkin olur. */
    private function pair(?string $price = 'split', array $extraA = [], array $datesB = ['2026-12-01', '2026-12-03']): array
    {
        $a = $this->book('2026-12-01', '2026-12-03', $extraA);
        $b = $this->book(...[...$datesB, ['adults' => 1]]);
        $this->svc->share($a, $b);
        $this->svc->update($b->fresh(), ['adults' => 0]);
        if ($price) {
            $this->svc->changeShareRate($a->fresh(), $price);
        }
        $this->svc->takeWarnings();

        return [$a->fresh(), $b->fresh()];
    }

    /** @return list<float> */
    private function amounts(array $all, string $date = '2026-12-01'): array
    {
        return array_map(fn ($r) => (float) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $date)->where('status', '<>', 'cancelled')->value('amount'), $all);
    }

    private function reason(): int
    {
        return (int) DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'CXX', 'name' => 'İptal', 'is_active' => true]);
    }

    public function test_double_rate_is_split_equally_and_nothing_is_lost(): void
    {
        $all = $this->pair(null);
        $this->assertSame([150.01, 0.0], $this->amounts($all));   // kılavuz: 0 yetişkinde fiyat 0
        $this->svc->changeShareRate($all[1], 'split');   // hangi kayıttan seçilirse seçilsin
        $this->assertSame([75.01, 75.0], $this->amounts($all));
        $this->assertSame([75.01, 75.0], $this->amounts($all, '2026-12-02'));
        $this->assertEquals(150.02, (float) $all[0]->fresh()->total_room_amount);
        $this->svc->changeShareRate($all[0]->fresh(), 'full');
        $this->assertSame([150.01, 0.0], $this->amounts($all));
        $this->svc->changeShareRate($all[1]->fresh(), 'full');   // tam fiyat 0 yetişkinli kayda da yazılabilir
        $this->assertSame([0.0, 150.01], $this->amounts($all));
        $this->svc->changeShareRate($all[1]->fresh(), 'own');
        $this->assertSame([150.01, 0.0], $this->amounts($all));
    }

    public function test_night_audit_posts_the_whole_double_rate_and_counts_one_room_two_persons(): void
    {
        $board = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'QBB', 'name' => 'Kahvaltı', 'type' => 'board', 'posting_rhythm' => 'every_night',
            'is_included_in_rate' => true, 'includes_breakfast' => true]);
        DB::table('pms_package_elements')->insert(['package_id' => $board, 'transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => 10, 'amount_child' => 5]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['package_id' => $board]);
        [$a, $b] = $all = $this->pair();
        $this->checkIn($a, 'DBL1');
        $this->svc->checkIn($b->fresh());
        $meals = app(MealPlanService::class)->forecast($this->property, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-03'));
        $this->assertSame(2, array_sum(array_column($meals['2026-12-02'], 'adults')));
        $house = app(HouseStatusService::class)->compute($this->property);
        $this->assertEquals([150.01, 75.01], [$house['end_of_day']['adr_gross'], $house['end_of_day']['adr_gross_pp']]);
        $this->assertSame([1, 2], [$house['end_of_day']['in_house_tonight']['rooms'], $house['end_of_day']['in_house_tonight']['pax']]);
        app(NightAuditService::class)->run($this->property);
        $posted = array_map(fn ($r) => round((float) DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')
            ->where('f.reservation_id', $r->id)->where('p.stay_date', '2026-12-01')->sum('p.amount'), 2), $all);
        $this->assertSame([75.01, 75.0], $posted);
        $this->assertEquals(20, (float) DB::table('pms_postings')->where('transaction_code_id', $this->code('110'))->sum('amount'));   // 2 kahvaltı
        $stats = DB::table('pms_daily_statistics')->where('property_id', $this->property)->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertSame([1, 2], [(int) $stats->rooms_sold, (int) $stats->adults]);
    }

    public function test_share_follows_the_paying_reservation(): void
    {
        DB::table('pms_child_age_bands')->update(['free_of_charge' => false]);
        [$a, $b] = $all = $this->pair();
        $this->svc->update($a, ['adults' => 3]);
        $this->assertSame([100.0, 100.0], $this->amounts($all));
        $this->svc->update($b->fresh(), ['child_bands' => [1 => 1]]);   // 0 yetişkin + çocuk: çocuk tutarı odaya eklenir
        $this->assertSame([115.0, 115.0], $this->amounts($all));
        $this->svc->update($b->fresh(), ['child_bands' => [1 => 0]]);
        $this->assertSame([100.0, 100.0], $this->amounts($all));
        $other = $this->rateCode('QOTH');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $other, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 200, 'price_3' => 500]);
        $this->svc->update($a->fresh(), ['rate_code_id' => $other]);
        $this->assertSame([250.0, 250.0], $this->amounts($all));   // payın kaynağı ödeyenin fiyat kodu
        $this->svc->update($b->fresh(), ['adults' => 1]);   // artık kendi fiyatı var: iki taraf kendi fiyatının yarısı
        $this->assertSame([250.0, 50.0], $this->amounts($all));
    }

    public function test_third_reservation_without_adults_does_not_change_the_room_total(): void
    {
        [$a, $b] = [$this->book('2026-12-01', '2026-12-02'), $this->book('2026-12-01', '2026-12-02', ['adults' => 1])];
        $this->svc->share($a, $b, null, 'split');
        $c = $this->book('2026-12-01', '2026-12-02', ['adults' => 1]);
        $total = array_sum($this->amounts([$a, $b]));
        $this->svc->share($c, $a->fresh());
        $this->svc->update($c->fresh(), ['adults' => 0]);
        $this->assertEqualsWithDelta($total, array_sum($this->amounts([$a, $b, $c])), 0.011);
    }

    public function test_price_entered_by_hand_is_spread_once(): void
    {
        [$a, $b] = $all = $this->pair(null);
        app(NightPriceService::class)->change($a, ['2026-12-01' => 200], $this->rateReason());
        $this->svc->changeShareRate($a->fresh(), 'split');
        $this->assertSame([100.0, 100.0], $this->amounts($all));   // kılavuz s. 241: 200 → 100 + 100
        $this->assertSame([75.01, 75.0], $this->amounts($all, '2026-12-02'));
        $this->assertEquals(175.0, (float) $b->fresh()->total_room_amount);
        $this->svc->changeShareRate($b->fresh(), 'split');   // yeniden uygulamak toplamı değiştirmez
        $this->assertSame([100.0, 100.0], $this->amounts($all));
        $this->svc->update($a->fresh(), ['adults' => 3]);
        $this->assertSame([100.0, 100.0], $this->amounts($all));   // elle fiyat korunur
        app(NightPriceService::class)->change($a->fresh(), ['2026-12-01' => 120], $this->rateReason());
        $this->assertSame([120.0, 100.0], $this->amounts($all));
    }

    public function test_together_setting_keeps_the_room_total(): void
    {
        ReservationOptions::save($this->property, ['calculate_share_price_together' => true], null);
        $this->assertSame([150.01, 0.0], $this->amounts($this->pair()));   // kişi başına: 0 kişi 0 öder, oda toplamı aynı
    }

    public function test_zero_adults_only_in_a_share_with_an_adult(): void
    {
        $this->assertRefused(fn () => $this->svc->update($this->book('2026-12-10', '2026-12-12'), ['adults' => 0]), '0 adults');
        [$a, $b] = $this->pair();
        $this->assertRefused(fn () => $this->svc->update($a->fresh(), ['adults' => 0]), '0 adults');
        $this->assertRefused(fn () => $this->svc->unshare($a->fresh()), '0 adults');
        $this->assertRefused(fn () => $this->svc->unshare($b->fresh()), '0 adults');
        $this->svc->cancel($a->fresh(), $this->reason());
        $this->assertStringContainsString('01.12.2026, 02.12.2026', implode(' ', $this->svc->takeWarnings()));   // odada yetişkin kalmadı
        $this->svc->update($b->fresh(), ['adults' => 1]);
        $this->assertSame([100.0], $this->amounts([$b]));
        $this->svc->unshare($b->fresh());
        $this->assertNull($b->fresh()->share_group_id);
    }

    public function test_card_accepts_zero_adults_only_when_shared(): void
    {
        [$a, $b] = [$this->book('2026-12-01', '2026-12-03'), $this->book('2026-12-01', '2026-12-03', ['adults' => 1])];
        $this->actingAs($this->user());
        $this->put("/reservations/{$b->id}", $this->cardPayload($b, ['adults' => 0]))->assertSessionHasErrors('adults');
        $this->get("/reservations/{$b->id}")->assertOk()->assertSee('type="number" min="1"', false);
        $this->post("/reservations/{$a->id}/share", ['partner' => $b->confirmation_number, 'share_price' => 'split'])->assertSessionHas('status');
        $this->get("/reservations/{$b->id}")->assertOk()->assertSee('type="number" min="0"', false)->assertSee('data-share-zero-hint', false);
        $this->put("/reservations/{$b->id}", $this->cardPayload($b->fresh(), ['adults' => 0]))->assertSessionHasNoErrors();
        $this->assertSame([75.01, 75.0], $this->amounts([$a, $b]));
        $this->get("/reservations/new?copy={$b->id}")->assertOk()->assertSee('min="1" max="20" value="1"', false);
    }
}
