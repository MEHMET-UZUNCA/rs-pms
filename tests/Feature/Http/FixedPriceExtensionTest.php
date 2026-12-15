<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-2 (otel kararı): sabit fiyatlı rezervasyon uzatılınca yeni geceler aynı fiyatla; hafta sonu kuralı; fiyat kodunda fiyat yoksa da uzar. */
class FixedPriceExtensionTest extends DomainTestCase
{
    private int $bar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->bar = $this->id('pms_rate_codes', 'BAR');
        DB::table('pms_rate_codes')->where('id', $this->bar)->update(['weekend_days' => 16 | 32]);   // Cuma, Cumartesi
        DB::table('pms_rate_amounts')->where('rate_code_id', $this->bar)->delete();                // fiyat kodunda fiyat yok
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function fixedRes(string $arrival, string $departure, float $price): Reservation
    {
        return app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'individual')->value('id'),
            'room_type_id' => $this->id('pms_room_types', 'YMF'), 'rate_code_id' => $this->bar, 'arrival_date' => $arrival, 'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'manual_amount' => $price,
        ]);
    }

    /** @return array<string, array{0: float, 1: bool}> */
    private function nights(Reservation $r): array
    {
        return $r->nightRows()->where('status', '<>', 'cancelled')->orderBy('stay_date')->get()
            ->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => [(float) $n->amount, (bool) $n->is_overridden]])->all();
    }

    public function test_weekday_extension_keeps_fixed_price_without_rate(): void
    {
        $r = $this->fixedRes('2026-12-07', '2026-12-09', 4000);   // Pzt, Sal
        $service = app(ReservationService::class);
        $service->update($r, ['departure_date' => '2026-12-10']);
        $this->assertSame([4000.0, true], $this->nights($r)['2026-12-09']);
        $this->assertSame(['nights' => 1, 'total' => 12000.0], $service->lastFixedExtension);
        app()->setLocale('tr');
        $this->assertSame('Sabit fiyat yeni gecelere taşındı (1 gece); oda toplamı 12.000,00.', __('pms.card.fixed_extended', ['nights' => 1, 'total' => '12.000,00']));
    }

    public function test_extension_across_weekend_uses_last_weekend_price(): void
    {
        $r = $this->fixedRes('2026-12-04', '2026-12-07', 4000);   // Cum, Cmt, Paz
        $r->nightRows()->whereIn('stay_date', ['2026-12-04', '2026-12-05'])->update(['amount' => 5000, 'manual_amount' => 5000]);
        app(ReservationService::class)->update($r->fresh(), ['departure_date' => '2026-12-14']);
        $n = $this->nights($r);
        $this->assertSame([4000.0, true], $n['2026-12-07'], 'hafta içi: son hafta içi gecenin fiyatı');
        $this->assertSame([4000.0, true], $n['2026-12-10']);
        $this->assertSame([5000.0, true], $n['2026-12-11'], 'Cuma: son hafta sonu gecenin fiyatı');
        $this->assertSame([5000.0, true], $n['2026-12-12']);
        $this->assertSame([4000.0, true], $n['2026-12-13'], 'Pazar hafta sonu sayılmaz');
        $this->assertCount(10, $n);
    }

    public function test_weekend_uses_rate_weekend_price_or_fixed_price(): void
    {
        $r = $this->fixedRes('2026-12-07', '2026-12-09', 4000);   // hafta sonu gecesi yok
        app(ReservationService::class)->update($r, ['departure_date' => '2026-12-13']);
        $n = $this->nights($r);
        $this->assertSame([4000.0, true], $n['2026-12-11'], 'fiyat kodunda hafta sonu fiyatı yok: sabit fiyat');

        $r2 = $this->fixedRes('2026-12-14', '2026-12-16', 4000);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->bar, 'room_type_id' => $this->id('pms_room_types', 'YMF'),
            'date_from' => '2026-12-14', 'date_to' => '2026-12-31', 'price_2' => 3000, 'weekend_price_2' => 6000]);
        app(ReservationService::class)->update($r2, ['departure_date' => '2026-12-20']);
        $n = $this->nights($r2);
        $this->assertSame([4000.0, true], $n['2026-12-17'], 'hafta içi: sabit fiyat (fiyat kodununki değil)');
        $this->assertSame([6000.0, false], $n['2026-12-18'], 'Cuma: fiyat kodunun hafta sonu fiyatı');
        $this->assertSame([6000.0, false], $n['2026-12-19']);
    }
}
