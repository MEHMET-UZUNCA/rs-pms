<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Tester senaryoları: gece kapanışı sınır günlerde — yıl sonu, ay sonu, yaz saati (Asia/Nicosia), işsiz gün. */
class NightAuditEdgeDaysTest extends DomainTestCase
{
    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->roomType('DBL', 2);
        $this->rate = $this->rateCode('EDGE');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => '2026-01-01', 'date_to' => '2027-12-31', 'price_2' => 1000]);
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue', 'departures_pending' => 'continue'], null);
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, 'Asia/Nicosia'));
    }

    private function bd(): string
    {
        return (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
    }

    private function setBd(string $d): void
    {
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $d]);
        DB::table('pms_business_dates')->where('property_id', $this->property)->delete();
    }

    private function inHouse(string $arrival, string $departure): Reservation
    {
        $svc = app(ReservationService::class);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Sınır, Gün', 'nationality_code' => 'TR']);
        $r = $svc->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $this->rate,
            'arrival_date' => $arrival, 'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'E'.random_int(10, 99), 'name' => 'x']),
            'source_code_id' => DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'E'.random_int(10, 99), 'name' => 'x']),
        ]);
        $svc->assignRoom($r, Room::query()->where('number', 'DBL1')->firstOrFail());

        return $svc->checkIn($r->fresh());
    }

    /** @return array<string, float> business_date => toplam */
    private function roomCharges(Reservation $r): array
    {
        return DB::table('pms_postings')->whereIn('folio_id', Folio::query()->where('reservation_id', $r->id)->pluck('id'))
            ->groupBy('business_date')->selectRaw('business_date, SUM(amount) a')->pluck('a', 'business_date')->map(fn ($a) => (float) $a)->all();
    }

    public function test_year_end_31_12_to_01_01(): void
    {
        $this->setBd('2026-12-30');
        $this->at('2026-12-30 14:00');
        $r = $this->inHouse('2026-12-30', '2027-01-02');

        $this->at('2026-12-31 03:00');
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2026-12-31', $this->bd());
        $this->at('2027-01-01 03:00');
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2027-01-01', $this->bd());
        $this->at('2027-01-02 03:00');
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2027-01-02', $this->bd());

        $this->assertSame(['2026-12-30' => 1000.0, '2026-12-31' => 1000.0, '2027-01-01' => 1000.0], $this->roomCharges($r));
        foreach (['2026-12-30', '2026-12-31', '2027-01-01'] as $d) {
            $s = DB::table('pms_daily_statistics')->where('property_id', $this->property)->where('business_date', $d)->where('dimension', 'total')->first();
            $this->assertNotNull($s, "istatistik yok: $d");
            $this->assertSame(1, (int) $s->rooms_sold, $d);
        }
        $this->assertSame(3, DB::table('pms_night_audit_runs')->where('property_id', $this->property)->where('status', 'completed')->count());
    }

    public function test_invoice_after_midnight_before_audit_belongs_to_old_year(): void
    {
        DB::table('pms_number_sequences')->updateOrInsert(['property_id' => $this->property, 'type' => 'invoice'],
            ['next_number' => 57, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2026]);
        $this->setBd('2026-12-31');
        $this->at('2026-12-31 14:00');
        $r = $this->inHouse('2026-12-31', '2027-01-01');
        app(PostingService::class)->charge(Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail(),
            TransactionCode::query()->findOrFail($this->code('100')), 500, 1, 'Oda');

        // 01.01 02:30 (UTC 00:30): iş günü hâlâ 31.12, kapanış yapılmadı — fatura 2026 serisinden ve 31.12 tarihli olmalı
        $this->at('2027-01-01 02:30');
        $id = app(InvoiceService::class)->issue(Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail(), ['name' => 'QA'], null, true);
        $inv = DB::table('pms_invoices')->find($id);
        $this->assertSame('2026-12-31', (string) $inv->business_date);
        $this->assertSame('000057', $inv->invoice_number, 'iş günü 31.12 iken numara yeni yıl serisinden alındı');
    }

    public function test_first_invoice_of_new_business_year_continues_series(): void
    {
        DB::table('pms_number_sequences')->updateOrInsert(['property_id' => $this->property, 'type' => 'invoice'],
            ['next_number' => 57, 'padding' => 6, 'reset_yearly' => true, 'current_year' => 2026]);
        $this->setBd('2027-01-01');
        // SORU-10: fatura numarası yıl başında sıfırlanmaz — yeni iş yılının ilk faturası kaldığı yerden devam eder
        $this->at('2027-01-01 01:30');
        $this->assertSame('000057', app(NumberSequenceService::class)->next($this->property, 'invoice'));
        $this->setBd('2027-01-02');
        $this->assertSame('000058', app(NumberSequenceService::class)->next($this->property, 'invoice'));
    }

    public function test_month_end_30_11_to_01_12_statistics_split_by_month(): void
    {
        $this->setBd('2026-11-30');
        $this->at('2026-11-30 14:00');
        $r = $this->inHouse('2026-11-30', '2026-12-02');
        $this->at('2026-12-01 03:00');
        app(NightAuditService::class)->run($this->property);
        $this->at('2026-12-02 03:00');
        app(NightAuditService::class)->run($this->property);
        $this->assertSame(['2026-11-30' => 1000.0, '2026-12-01' => 1000.0], $this->roomCharges($r));
        $this->assertSame('2026-12-02', $this->bd());
    }

    public function test_dst_spring_forward_28_03_2027(): void
    {
        // 28.03.2027 03:00 → 04:00 (Asia/Nicosia, AB yaz saati). Kapanış tam o saatte.
        $this->setBd('2027-03-27');
        $this->at('2027-03-27 14:00');
        $r = $this->inHouse('2027-03-27', '2027-03-29');
        $this->at('2027-03-28 03:30');   // olmayan saat
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2027-03-28', $this->bd());
        $this->at('2027-03-29 00:30');   // yeni gün başladı (UTC 21:30, 28.03): kapanış yapılabilmeli
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2027-03-29', $this->bd());
        $this->assertSame(['2027-03-27' => 1000.0, '2027-03-28' => 1000.0], $this->roomCharges($r));
    }

    public function test_dst_fall_back_31_10_2027_audit_cannot_run_twice_in_repeated_hour(): void
    {
        $this->setBd('2027-10-30');
        $this->at('2027-10-30 14:00');
        $r = $this->inHouse('2027-10-30', '2027-11-01');
        $this->travelTo(CarbonImmutable::parse('2027-10-31 00:30:00', 'UTC'));   // Lefkoşa 03:30 (yaz saati), birazdan 03:00 tekrar
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2027-10-31', $this->bd());
        $this->travelTo(CarbonImmutable::parse('2027-10-31 01:30:00', 'UTC'));   // Lefkoşa 03:30 (kış saati) — aynı gün
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('aynı takvim gününde ikinci kapanış yapıldı');
        } catch (NightAuditException) {
        }
        $this->assertSame(['2027-10-30' => 1000.0], $this->roomCharges($r));
    }

    public function test_audit_with_no_business_at_all(): void
    {
        DB::table('pms_rooms')->where('property_id', $this->property)->update(['is_active' => false]);   // hiç satılabilir oda yok
        app(NightAuditService::class)->run($this->property);
        $this->assertSame('2026-12-02', $this->bd());
        $s = DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertNotNull($s);
        $this->assertSame(0, (int) $s->rooms_sold);
        $this->assertSame(0.0, (float) $s->occupancy_pct);
        $this->assertNotNull(DB::table('pms_night_audit_runs')->where('business_date', '2026-12-01')->value('report_pack'));
    }
}
