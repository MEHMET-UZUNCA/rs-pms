<?php

namespace Tests\Feature\Domain;

use Carbon\CarbonImmutable;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Rocks Hotel tanım verileri yüklenmiş, örnek oda tipi/oda/fiyat kodu/rezervasyon üretebilen test tabanı. */
abstract class DomainTestCase extends TestCase
{
    use RefreshDatabase;

    protected int $property;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->property = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);
        // Gece kapanışı iş gününü bugünün ilerisine götürmez: testlerde saat, iş gününden sonraki gece 03:00 (kapanış yapılabilir)
        $this->travelTo(CarbonImmutable::parse('2026-12-02 03:00:00', 'Europe/Nicosia'));
    }

    protected function code(string $code): int
    {
        return (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    protected function roomType(string $code = 'DBL', int $rooms = 2): int
    {
        $type = DB::table('pms_room_types')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code, 'beds' => 2]);
        for ($i = 1; $i <= $rooms; $i++) {
            DB::table('pms_rooms')->insert(['property_id' => $this->property, 'room_type_id' => $type, 'number' => $code.$i]);
        }

        return $type;
    }

    protected function rateCode(string $code = 'BAR', array $extra = []): int
    {
        return DB::table('pms_rate_codes')->insertGetId(array_merge([
            'property_id' => $this->property, 'code' => $code, 'name' => $code, 'currency_code' => 'TRY', 'room_transaction_code_id' => $this->code('100'),
        ], $extra));
    }

    protected function reservation(int $roomType, int $rate, string $arrival, int $nights, string $status = 'confirmed', bool $deducts = true): int
    {
        $type = DB::table('pms_reservation_types')->where('property_id', $this->property)->where('deducts_inventory', $deducts)->value('id')
            ?? DB::table('pms_reservation_types')->insertGetId(['property_id' => $this->property, 'code' => $deducts ? 'GTD' : 'OPT', 'name' => $deducts ? 'Garantili' : 'Opsiyon', 'deducts_inventory' => $deducts]);
        $segment = DB::table('pms_market_segments')->where('property_id', $this->property)->value('id')
            ?? DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'IND', 'name' => 'Bireysel']);
        $source = DB::table('pms_source_codes')->where('property_id', $this->property)->value('id')
            ?? DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'DIR', 'name' => 'Doğrudan']);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Örnek, Misafir', 'nationality_code' => 'TR']);
        $departure = date('Y-m-d', strtotime($arrival." +{$nights} day"));
        $res = DB::table('pms_reservations')->insertGetId([
            'property_id' => $this->property, 'confirmation_number' => 'R-'.uniqid(), 'status' => $status, 'reservation_type_id' => $type,
            'profile_id' => $profile, 'arrival_date' => $arrival, 'departure_date' => $departure, 'original_departure_date' => $departure,
            'nights' => $nights, 'room_type_id' => $roomType, 'charge_room_type_id' => $roomType, 'adults' => 2, 'rate_code_id' => $rate,
            'currency_code' => 'TRY', 'market_segment_id' => $segment, 'source_code_id' => $source,
        ]);
        for ($i = 0; $i < $nights; $i++) {
            DB::table('pms_reservation_nights')->insert([
                'reservation_id' => $res, 'property_id' => $this->property, 'stay_date' => date('Y-m-d', strtotime($arrival." +{$i} day")),
                'room_type_id' => $roomType, 'charge_room_type_id' => $roomType, 'rate_code_id' => $rate, 'adults' => 2,
                'currency_code' => 'TRY', 'market_segment_id' => $segment,
            ]);
        }

        return $res;
    }

    /** HATA-95: kart elle fiyatının zorunlu nedeni (rate_override kategorisi; yoksa oluşturulur). */
    protected function rateReason(): int
    {
        $id = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'rate_override')->orderBy('id')->value('id');

        return $id ?: (int) DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'rate_override', 'code' => 'NEG', 'name' => 'Pazarlık']);
    }

    /** Fiyat kodunun bütün oda tiplerine düz fiyat (HATA-95 sonrası testler kart elle fiyatı yerine fiyat koduyla kayıt açar). */
    protected function flatRate(string $rateCode, float $price, string $from = '2026-11-01', string $to = '2027-03-31'): void
    {
        $rate = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', $rateCode)->value('id');
        foreach (DB::table('pms_room_types')->where('property_id', $this->property)->pluck('id') as $type) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => $from, 'date_to' => $to,
                'price_1' => $price, 'price_2' => $price, 'price_3' => $price, 'price_4' => $price]);
        }
    }
}
