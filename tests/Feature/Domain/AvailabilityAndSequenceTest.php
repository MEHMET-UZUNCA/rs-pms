<?php

namespace Tests\Feature\Domain;

use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AvailabilityAndSequenceTest extends DomainTestCase
{
    public function test_inventory_counts_rooms_outages_sales_and_blocks(): void
    {
        $type = $this->roomType('DBL', 5);
        $rate = $this->rateCode();
        $this->reservation($type, $rate, '2026-12-01', 2, 'confirmed');
        $this->reservation($type, $rate, '2026-12-02', 1, 'in_house');
        $this->reservation($type, $rate, '2026-12-01', 1, 'cancelled');
        $this->reservation($type, $rate, '2026-12-01', 1, 'tentative', false);
        $room = DB::table('pms_rooms')->where('room_type_id', $type)->value('id');
        $reason = DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'outage', 'code' => 'AC', 'name' => 'Klima']);
        DB::table('pms_room_outages')->insert(['property_id' => $this->property, 'room_id' => $room, 'type' => 'ooo', 'date_from' => '2026-12-02', 'date_to' => '2026-12-03', 'reason_code_id' => $reason]);
        $agent = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'display_name' => 'Örnek Acente']);
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'code' => 'ALT1', 'name' => 'Allotman', 'status' => 'definite', 'profile_id' => $agent, 'start_date' => '2026-12-01', 'end_date' => '2026-12-03']);
        DB::table('pms_block_inventory')->insert(['block_id' => $block, 'room_type_id' => $type, 'date' => '2026-12-01', 'allotted' => 2, 'picked_up' => 1]);

        (new AvailabilityService)->rebuild($this->property, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02'));

        $d1 = DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', '2026-12-01')->first();
        $this->assertSame(5, (int) $d1->physical_rooms);
        $this->assertSame(1, (int) $d1->sold_definite);        // iptal sayılmaz
        $this->assertSame(1, (int) $d1->sold_tentative);       // opsiyon envanterden düşmez
        $this->assertSame(1, (int) $d1->block_remaining_definite);
        $this->assertSame(3, (int) $d1->available);            // 5 − 1 satış − 1 blok

        $d2 = DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', '2026-12-02')->first();
        $this->assertSame(1, (int) $d2->out_of_order);
        $this->assertSame(2, (int) $d2->sold_definite);
        $this->assertSame(2, (int) $d2->available);            // 5 − 1 arızalı − 2 satış
    }

    public function test_number_sequence_is_gapless_and_invoice_never_resets_yearly(): void
    {
        $seq = new NumberSequenceService;
        // SORU-10: fatura serisi reset_yearly işaretli olsa bile yıl dönümünde sıfırlanmaz
        DB::table('pms_number_sequences')->insert(['property_id' => $this->property, 'type' => 'invoice', 'prefix' => 'RCK', 'next_number' => 41, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2026]);
        DB::table('pms_number_sequences')->insert(['property_id' => $this->property, 'type' => 'credit_note', 'prefix' => 'IF', 'next_number' => 7, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2026]);
        DB::table('pms_number_sequences')->insert(['property_id' => $this->property, 'type' => 'lost_found_lost', 'next_number' => 9, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2026]);

        $this->assertSame('RCK000041', $seq->next($this->property, 'invoice', 2026));
        $this->assertSame('RCK000042', $seq->next($this->property, 'invoice', 2026));
        $this->assertSame('RCK000043', $seq->next($this->property, 'invoice', 2027));
        $this->assertSame('IF000007', $seq->next($this->property, 'credit_note', 2027));
        $this->assertSame('000001', $seq->next($this->property, 'lost_found_lost', 2027));   // fatura dışı seri ayara göre sıfırlanabilir
        $this->assertSame('000001', $seq->next($this->property, 'folio'));
    }

    public function test_migration_continues_invoice_series_from_current_max(): void
    {
        DB::table('pms_number_sequences')->insert(['property_id' => $this->property, 'type' => 'invoice', 'next_number' => 3, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2027]);
        $folio = DB::table('pms_folios')->insertGetId(['property_id' => $this->property, 'folio_number' => 'MIGT1', 'type' => 'passer_by', 'window' => 1, 'status' => 'open', 'opened_business_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['000120', '000121', '000002'] as $n) {   // 2026'da 121'e gelmiş, sonra yanlışlıkla sıfırlanmış seri
            DB::table('pms_invoices')->insert(['property_id' => $this->property, 'invoice_number' => $n, 'type' => 'invoice', 'status' => 'issued', 'folio_id' => $folio,
                'bill_to_name' => 'X', 'business_date' => '2026-12-31', 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        }
        (require base_path('database/migrations/2026_12_16_120000_continuous_invoice_sequences.php'))->up();
        $row = DB::table('pms_number_sequences')->where('property_id', $this->property)->where('type', 'invoice')->first();
        $this->assertSame([122, false], [(int) $row->next_number, (bool) $row->reset_yearly]);
        $this->assertSame('000122', (new NumberSequenceService)->next($this->property, 'invoice', 2027));
        $this->assertSame(['000120', '000121', '000002'], DB::table('pms_invoices')->orderBy('id')->pluck('invoice_number')->all());   // var olanlar değişmez
    }

    /**
     * HATA-153: iş gününden (01.12) önceki günlerde çıkış yapmış misafirin kalınan gecesi satıştır; erken çıkışın çıkış tarihinden sonraki
     * gecesi, bugün ve sonrası, no-show ve iptal gece satış değildir. Paylaşımlı oda tek oda.
     */
    public function test_past_nights_of_checked_out_guests_stay_sold(): void
    {
        $type = $this->roomType('ZZZ', 5);
        $rate = $this->rateCode();
        $out = $this->reservation($type, $rate, '2026-11-27', 3, 'checked_out');                      // 27, 28, 29
        $sharer = $this->reservation($type, $rate, '2026-11-27', 3, 'checked_out');                   // aynı oda (paylaşım)
        DB::table('pms_reservations')->whereIn('id', [$out, $sharer])->update(['share_group_id' => 9001]);
        $early = $this->reservation($type, $rate, '2026-11-29', 4, 'checked_out');                    // 29 .. 02.12 planlandı, 30'unda çıktı
        DB::table('pms_reservations')->where('id', $early)->update(['departure_date' => '2026-11-30']);
        DB::table('pms_reservation_nights')->where('reservation_id', $early)->where('stay_date', '2026-12-01')->update(['status' => 'cancelled']);
        $this->reservation($type, $rate, '2026-11-28', 1, 'no_show');
        $this->reservation($type, $rate, '2026-12-01', 1, 'in_house');
        app(AvailabilityService::class)->rebuild($this->property, CarbonImmutable::parse('2026-11-26'), CarbonImmutable::parse('2026-12-02'));
        $sold = DB::table('pms_inventory_daily')->where('room_type_id', $type)->orderBy('date')->pluck('sold_definite', 'date')
            ->mapWithKeys(fn ($v, $d) => [substr((string) $d, 0, 10) => (int) $v])->all();
        $this->assertSame(['2026-11-26' => 0, '2026-11-27' => 1, '2026-11-28' => 1, '2026-11-29' => 2, '2026-11-30' => 0, '2026-12-01' => 1, '2026-12-02' => 0], $sold);
        $this->assertSame(3, (int) DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', '2026-11-29')->value('available'));
    }
}
