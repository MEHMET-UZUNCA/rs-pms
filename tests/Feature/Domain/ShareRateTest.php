<?php

namespace Tests\Feature\Domain;

use App\Domain\Migration\Center\ManualChanges;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\NightPriceService;
use Illuminate\Support\Facades\DB;

/** SORU-49 — Varsayılan (Suite8): paylaşımlı odada fiyat seçimi (Shares → Price: kendi fiyatı / Spread Price / Full Price). */
class ShareRateTest extends ReservationFixtureTestCase
{
    /** @return array<string, float> iptal olmayan geceler: gg => tutar */
    private function amounts(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')->pluck('amount', 'stay_date')
            ->mapWithKeys(fn ($a, $d) => [substr((string) $d, 8, 2) => (float) $a])->all();
    }

    private function pair(?string $price, array $a = ['2026-12-10', '2026-12-12'], array $b = ['2026-12-10', '2026-12-12'], array $extraA = [], array $extraB = []): array
    {
        [$x, $y] = [$this->book(...$a, extra: $extraA), $this->book(...$b, extra: $extraB)];
        $this->svc->share($x, $y, null, $price);

        return [$x->fresh(), $y->fresh()];
    }

    private function assertAmounts(array $expected, Reservation $r, string $message = ''): void
    {
        $this->assertEquals($expected, $this->amounts($r), $message);
        $this->assertEqualsWithDelta(array_sum($expected), (float) $r->fresh()->total_room_amount, 0.001, 'başlık toplamı');
    }

    public function test_default_keeps_each_price_and_marks_the_double_charge(): void
    {
        [$a, $b] = $this->pair(null);
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $a);
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $b);
        $this->assertNull($a->share_rate_mode);
        $this->actingAs($this->user())->get("/reservations/{$a->id}")->assertOk()->assertSee('data-share-doubled', false)->assertSee('4.000,00')->assertSee('data-share-price', false);
    }

    public function test_split_keeps_every_cent_and_counts_only_shared_nights(): void
    {
        DB::table('pms_rate_amounts')->update(['price_2' => 1000.01]);
        [$a, $b] = $this->pair('split', b: ['2026-12-11', '2026-12-13']);
        $this->assertAmounts([10 => 1000.01, 11 => 500.01], $a);
        $this->assertAmounts([11 => 500.0, 12 => 1000.01], $b);
        $c = $this->book('2026-12-11', '2026-12-12');
        $this->svc->share($c, $a->fresh());   // üçüncü kayıt grubun seçimine uyar
        $this->assertSame('split', $c->fresh()->share_rate_mode);
        $this->assertEqualsWithDelta(1000.01, $this->amounts($a)['11'] + $this->amounts($b)['11'] + $this->amounts($c)['11'], 0.0001);
        $this->assertSame(1000.01, $this->amounts($a)['10']);
        $net = DB::table('pms_reservation_nights')->where('reservation_id', $c->id)->value('net_amount');
        $this->assertLessThanOrEqual($this->amounts($c)['11'], (float) $net);
    }

    public function test_full_price_on_one_and_back_to_own(): void
    {
        [$a, $b] = $this->pair('full');
        $this->assertSame(['full', 'zero'], [$a->share_rate_mode, $b->share_rate_mode]);
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $a);
        $this->assertAmounts([10 => 0.0, 11 => 0.0], $b);
        $this->svc->changeShareRate($b, 'full');
        $this->assertAmounts([10 => 0.0, 11 => 0.0], $a);
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $b);
        $this->svc->changeShareRate($a->fresh(), 'own');
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $a);
        $this->assertSame([null, null], [$a->fresh()->share_rate_mode, $b->fresh()->share_rate_mode]);
        $this->assertTrue(DB::table('pms_audit_logs')->where('action', 'share_price_changed')->where('auditable_id', $a->id)->exists());
        // müsaitlik fiyat seçiminden etkilenmez: oda bir kez sayılır
        $this->assertSame(1, (int) $this->inventory('2026-12-10')->sold_definite);
    }

    public function test_persons_and_hand_priced_nights(): void
    {
        [$a, $b] = $this->pair('split');
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'rate_override')->value('id')
            ?: DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'rate_override', 'code' => 'MNG', 'name' => 'Müdür', 'is_active' => true]);
        app(NightPriceService::class)->change($a->fresh(), ['2026-12-11' => 700], $reason);
        $this->svc->update($a->fresh(), ['adults' => 1]);   // tek kişi 800: payı 400; elle fiyatlı gece ve diğer kayıt değişmez
        $this->assertAmounts([10 => 400.0, 11 => 700.0], $a);
        $this->assertAmounts([10 => 500.0, 11 => 500.0], $b);
        $this->svc->changeShareRate($b->fresh(), 'full');
        $this->assertAmounts([10 => 0.0, 11 => 700.0], $a);
        $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $b);
    }

    public function test_leaving_cancelling_and_reinstating(): void
    {
        [$a, $b] = $this->pair('split');
        $this->svc->unshare($b->fresh());
        foreach ([$a, $b] as $r) {
            $this->assertAmounts([10 => 1000.0, 11 => 1000.0], $r);
            $this->assertNull($r->fresh()->share_rate_mode);
        }
        [$c, $d] = $this->pair('full', ['2026-12-15', '2026-12-17'], ['2026-12-15', '2026-12-17']);
        $cancel = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id')
            ?: DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'CXX', 'name' => 'İptal', 'is_active' => true]);
        $this->svc->cancel($c->fresh(), $cancel);   // tam fiyatı ödeyen iptal: odada kalan öder
        $this->assertAmounts([15 => 1000.0, 16 => 1000.0], $d);
        $this->svc->reinstate($c->fresh());
        $this->assertAmounts([15 => 1000.0, 16 => 1000.0], $c);
        $this->assertAmounts([15 => 0.0, 16 => 0.0], $d);
    }

    public function test_one_side_extends_and_checks_out_early_without_touching_posted_nights(): void
    {
        $this->businessDate('2026-12-10');
        [$a, $b] = $this->pair('split', ['2026-12-10', '2026-12-13'], ['2026-12-10', '2026-12-13']);
        $this->svc->changeDates($a->fresh(), '2026-12-10', '2026-12-14');
        $this->assertAmounts([10 => 500.0, 11 => 500.0, 12 => 500.0, 13 => 1000.0], $a);
        $this->svc->changeDates($b->fresh(), '2026-12-10', '2026-12-14');
        $this->assertAmounts([10 => 500.0, 11 => 500.0, 12 => 500.0, 13 => 500.0], $a);
        $this->checkIn($a, $this->firstRoom());
        $this->svc->checkIn($b->fresh());
        DB::table('pms_reservation_nights')->where('stay_date', '2026-12-10')->update(['status' => 'posted']);
        $this->businessDate('2026-12-11');
        DB::table('pms_rate_amounts')->update(['price_2' => 1200]);   // fiyat sonradan değişti
        $this->svc->changeDates($b->fresh(), '2026-12-10', '2026-12-13');   // yalnız değişen 13'ü yeniden fiyatlanır
        $this->assertAmounts([10 => 500.0, 11 => 500.0, 12 => 500.0, 13 => 1200.0], $a);
        $this->svc->checkOut($b->fresh());
        $this->assertAmounts([10 => 500.0, 11 => 1200.0, 12 => 1200.0, 13 => 1200.0], $a);
        $this->assertSame('posted', $this->nights($a)['2026-12-10']);
        $this->svc->undoCheckOut($b->fresh());
        $this->assertAmounts([10 => 500.0, 11 => 600.0, 12 => 600.0, 13 => 1200.0], $a);
        $this->assertAmounts([10 => 500.0, 11 => 600.0, 12 => 600.0], $b);
    }

    public function test_package_and_promotion_follow_the_share(): void
    {
        $promo = DB::table('pms_promotions')->insertGetId(['property_id' => $this->property, 'code' => 'P10', 'name' => 'Yüzde 10', 'rule_type' => 'percent', 'value' => 10, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now()]);
        [$a, $b] = $this->pair('split', extraA: ['promotion_id' => $promo]);
        $this->assertAmounts([10 => 450.0, 11 => 450.0], $a);   // Suite8: indirim bölünmüş fiyattan düşer
        $this->assertAmounts([10 => 500.0, 11 => 500.0], $b);
        $code = (int) DB::table('pms_rate_codes')->where('id', $this->rate)->value('room_transaction_code_id');
        $package = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'QBB', 'name' => 'Kahvaltı', 'is_included_in_rate' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $code, 'calc' => 'per_adult', 'amount_adult' => 100, 'amount_child' => 0]);
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['package_id' => $package]);
        [$c, $d] = $this->pair('split', ['2026-12-15', '2026-12-16'], ['2026-12-15', '2026-12-16']);
        $row = fn (Reservation $r) => array_map('floatval', (array) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->first(['amount', 'package_included_amount']));
        $this->assertEquals(['amount' => 500, 'package_included_amount' => 200], $row($c));
        $this->svc->changeShareRate($c, 'full');
        $this->assertEquals(['amount' => 1000, 'package_included_amount' => 200], $row($c));
        $this->assertEquals(['amount' => 0, 'package_included_amount' => 0], $row($d));   // oda payı eksi olmaz
    }

    public function test_share_imported_from_fidelio_is_never_repriced(): void
    {
        [$a, $b] = $this->pair(null);
        $group = (int) $a->share_group_id;
        DB::table(FidelioImporter::SHARE_TABLE)->insert(['property_id' => $this->property, 'legacy_system' => 'fidelio', 'share_number' => 77, 'share_group_id' => $group]);
        DB::table('pms_reservation_nights')->where('reservation_id', $a->id)->update(['amount' => 3500, 'legacy_id' => DB::raw('id')]);
        DB::table('pms_reservation_nights')->where('reservation_id', $b->id)->update(['amount' => 0]);
        $this->assertRefused(fn () => $this->svc->changeShareRate($a->fresh(), 'split'), 'Fidelio');
        $this->svc->changeDates($b->fresh(), '2026-12-10', '2026-12-11');
        $this->svc->unshare($b->fresh());
        $this->assertSame([10 => 3500.0, 11 => 3500.0], $this->amounts($a));
        $this->actingAs($this->user())->get("/reservations/{$b->id}")->assertOk();
    }

    public function test_screen_choice_needs_the_rate_right_and_counts_as_manual_price(): void
    {
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-12')];
        $clerk = $this->user('FOA');
        $this->actingAs($clerk)->post("/reservations/{$a->id}/share", ['partner' => $b->confirmation_number, 'share_price' => 'full'])->assertSessionHas('status');
        $this->assertNull($a->fresh()->share_rate_mode);   // yetkisizden gelen seçim yok sayılır, paylaşım kurulur
        $this->actingAs($clerk)->post("/reservations/{$a->id}/share-price", ['share_price' => 'split'])->assertForbidden();
        $this->actingAs($clerk)->get("/reservations/{$a->id}")->assertOk()->assertDontSee('data-share-price', false);
        $this->actingAs($this->user())->post("/reservations/{$a->id}/share-price", ['share_price' => 'x'])->assertSessionHasErrors('share_price');
        $this->post("/reservations/{$a->id}/share-price", ['share_price' => 'split'])->assertSessionHas('status', __('pms.share.price_saved'));
        $this->assertAmounts([10 => 500.0, 11 => 500.0], $b);
        $this->assertTrue(ManualChanges::of($b->id)['rate']);   // paralel dönemde Fidelio eşitlemesi payı ezmez
        $this->get("/reservations/{$a->id}")->assertOk()->assertDontSee('data-share-doubled', false)->assertSee('data-share-price-apply', false);
    }

    private function firstRoom(): string
    {
        return (string) DB::table('pms_rooms')->where('room_type_id', $this->type)->value('number');
    }
}
