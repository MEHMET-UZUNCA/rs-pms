<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\MealPlanService;
use App\Domain\Reservations\Services\NightPriceService;
use Illuminate\Support\Facades\DB;

/** SORU-49 × HATA-159: paylaşım fiyatı (bölüşme / tam / sıfır) ile kendi para birimindeki dahil paket (EUR fiyat, TRY kahvaltı). */
class SharePackageCurrencyTest extends ReservationFixtureTestCase
{
    private int $board;

    /** @return list<Reservation> aynı odada, içeride, tek kişilik paylaşanlar */
    private function sharers(?string $price, float $rate = 100, int $count = 2, ?string $currency = 'TRY', float $breakfast = 500, float $fx = 37): array
    {
        DB::table('pms_currencies')->insertOrIgnore(['code' => 'EUR', 'name' => 'Euro', 'is_active' => true]);
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day', 'ratecode_rate' => $fx, 'posting_rate' => $fx]);
        $this->board = $this->board('QBB', $currency, $breakfast);
        $code = $this->rateCode('QEUR', ['package_id' => $this->board, 'currency_code' => 'EUR']);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $code, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_default' => $rate]);
        $all = [];
        for ($i = 0; $i < $count; $i++) {
            $all[] = $r = $this->book('2026-12-01', '2026-12-03', ['adults' => 1, 'rate_code_id' => $code]);
            if ($i > 0) {
                $this->svc->share($r, $all[0]->fresh(), null, $i === 1 && $price === 'split' ? 'split' : null);
            }
        }
        if ($price === 'full') {
            $this->svc->changeShareRate($all[0]->fresh(), 'full');
        }
        $this->checkIn($all[0], $this->firstRoom());
        foreach (array_slice($all, 1) as $r) {
            $this->svc->checkIn($r->fresh());
        }

        return array_map(fn ($r) => $r->fresh(), $all);
    }

    private function board(string $code, ?string $currency, float $amount): int
    {
        $id = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => 'Kahvaltı', 'type' => 'board', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => true]);
        DB::table('pms_package_elements')->insert(['package_id' => $id, 'transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => $amount, 'amount_child' => 0, 'currency_code' => $currency]);

        return $id;
    }

    private function firstRoom(): string
    {
        return (string) DB::table('pms_rooms')->where('room_type_id', $this->type)->orderBy('id')->value('number');
    }

    /** Proformanın gece tutarını alır, kapanışı koşar; folyoya yazılanın aynı olduğunu denetler. @return list<array<string, float>> kayıt başına departman => TRY */
    private function audited(array $all): array
    {
        $expected = array_map(fn ($r) => app(ProformaService::class)->nightTotals($r)['2026-12-01'] ?? ['amount' => 0.0, 'foreign' => 0.0], $all);
        app(NightAuditService::class)->run($this->property);

        return array_map(function ($r, $e) {
            $rows = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
                ->where('f.reservation_id', $r->id)->where('p.stay_date', '2026-12-01')->orderBy('t.code')->get(['t.code', 'p.amount', 'p.foreign_amount', 'p.exchange_rate']);
            $this->assertEqualsWithDelta((float) $e['amount'], (float) $rows->sum('amount'), 0.001, 'proforma = kapanış (TRY)');
            $this->assertEqualsWithDelta((float) $e['foreign'], (float) $rows->sum('foreign_amount'), 0.001, 'proforma = kapanış (EUR)');
            $night = $r->nightRows()->where('stay_date', '2026-12-01')->first();
            $this->assertSame('posted', $night->status);
            $this->assertEqualsWithDelta((float) $night->amount, (float) $rows->sum('foreign_amount'), 0.001, 'gece = folyo (EUR)');
            $this->assertEqualsWithDelta((float) $night->package_included_amount, (float) $rows->where('code', '110')->sum('foreign_amount'), 0.001, 'gecenin pansiyon payı');

            return $rows->mapWithKeys(fn ($p) => [$p->code => round((float) $p->amount, 2)])->all();
        }, $all, $expected);
    }

    private function clamps(): int
    {
        return DB::table('pms_audit_logs')->where('action', 'room_charge_clamped')->count();
    }

    public function test_split_above_the_breakfast(): void
    {
        $all = $this->sharers('split');
        $this->assertSame([[], []], array_map(fn ($r) => PackagePosting::warnings($r), $all));
        // Her misafirin kahvaltısı kendi folyosunda kesin 500; oda toplamı 100 EUR = 3.700
        $this->assertEquals([['100' => 1350.0, '110' => 500.0], ['100' => 1350.0, '110' => 500.0]], $this->audited($all));
        $this->assertSame(0, $this->clamps());
    }

    public function test_split_below_the_breakfast(): void
    {
        $all = $this->sharers('split', 20);   // pay 10 EUR = 370 TRY, kahvaltı 13,51 EUR
        $this->assertCount(1, PackagePosting::warnings($all[0]));
        $this->assertEquals([['110' => 370.0], ['110' => 370.0]], $this->audited($all));
        $this->assertSame(2, $this->clamps());
    }

    public function test_full_on_one_and_zero_on_the_other(): void
    {
        $all = $this->sharers('full');
        $this->assertSame([], PackagePosting::warnings($all[1]));
        $this->assertEquals([['100' => 3200.0, '110' => 500.0], []], $this->audited($all));
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('reservation_id', $all[1]->id)->sum('balance'));
        $this->assertSame(0, $this->clamps(), 'sıfır fiyat kullanıcının seçimidir; oranlama kaydı yazılmaz');
    }

    public function test_three_sharers_keep_every_cent(): void
    {
        $posted = $this->audited($this->sharers('split', count: 3));
        $this->assertEquals([['100' => 733.58, '110' => 500.0], ['100' => 733.21, '110' => 500.0], ['100' => 733.21, '110' => 500.0]], $posted);   // 33,34 + 33,33 + 33,33 EUR
        $this->assertEqualsWithDelta(3700.0, array_sum(array_map('array_sum', $posted)), 0.001);
    }

    public function test_uneven_rate_rounds_each_folio_only_once(): void
    {
        $posted = $this->audited($this->sharers('split', fx: 37.4567));
        // EUR toplamı tam 100; her folyo kendi 50 EUR'sunun karşılığı (1.872,84), iki ayrı yuvarlamanın farkı en çok 1 kuruş
        $this->assertEqualsWithDelta(1872.84, array_sum($posted[0]), 0.001);
        $this->assertEqualsWithDelta(3745.67, array_sum(array_map('array_sum', $posted)), 0.011);
    }

    public function test_hand_price_must_carry_the_whole_breakfast(): void
    {
        foreach (['TRY' => 500, '' => 13.51] as $currency => $breakfast) {
            DB::beginTransaction();
            [$a, $b] = $this->sharers('split', 20, currency: $currency ?: null, breakfast: $breakfast);
            $price = fn (Reservation $r, float $amount) => app(NightPriceService::class)->change($r->fresh(), ['2026-12-01' => $amount], $this->rateReason(), null);
            $this->assertRefused(fn () => $price($a, 12), '13,51');   // pay 10 EUR'a kırpılmış olsa da elle fiyat kahvaltının altına inemez
            $price($a, 15);
            $this->assertSame('13.51', (string) $a->nightRows()->where('stay_date', '2026-12-01')->value('package_included_amount'));
            $this->svc->changeShareRate($b->fresh(), 'full');   // elle fiyatlı gece kalır; b tam fiyat öder
            $this->assertSame(['15.00', '20.00'], array_map(fn ($r) => (string) $r->nightRows()->where('stay_date', '2026-12-01')->value('amount'), [$a, $b]));
            $this->assertRefused(fn () => app(NightPriceService::class)->change($a->fresh(), ['2026-12-02' => 5], $this->rateReason(), null), '13,51');   // sıfır fiyatlı gece
            $posted = $this->audited([$a->fresh(), $b->fresh()]);
            $this->assertEqualsWithDelta(555.0, array_sum($posted[0]), 0.001);
            $this->assertEqualsWithDelta($currency ? 500.0 : 499.87, $posted[0]['110'], 0.001);
            DB::rollBack();
        }
    }

    public function test_board_change_on_a_zero_night_keeps_the_share_within_the_price(): void
    {
        [$a, $b] = $this->sharers('full');
        $half = $this->board('QHB', null, 30);
        app(MealPlanService::class)->changeBoard($b, '2026-12-01', '2026-12-01', $half);
        $this->assertSame('0.00', (string) $b->nightRows()->where('stay_date', '2026-12-01')->value('package_included_amount'));
        $this->assertSame([], $this->audited([$a, $b->fresh()])[1]);
    }
}
