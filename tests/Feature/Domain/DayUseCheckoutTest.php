<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;

/** HATA-116: günübirlik çıkışta oda ücreti yazılır (ön faturası geri alınmaz), oda geliri ve günübirlik oda istatistiğinde sayılır. */
class DayUseCheckoutTest extends DomainTestCase
{
    private ReservationService $service;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ReservationService::class);
        $this->type = $this->roomType('DUS', 2);
        $this->rateCode('DAY');
        $this->flatRate('DAY', 1500, '2026-12-01', '2026-12-31');
    }

    private function dayUse(string $room): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Gunubirlik, Misafir', 'nationality_code' => 'TR']);
        $r = $this->service->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'adults' => 2, 'is_day_use' => true,
            'rate_code_id' => (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAY')->value('id'),
            'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-01',
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'IND', 'name' => 'Bireysel']),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'DIR', 'name' => 'Doğrudan']),
        ]);
        $this->service->assignRoom($r, Room::query()->where('number', $room)->firstOrFail());

        return $this->service->checkIn($r->fresh());
    }

    private function pay(Reservation $r): Folio
    {
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->payment($folio, TransactionCode::find($this->code('910')), (float) $folio->fresh()->balance);

        return $folio;
    }

    public function test_day_use_room_charge_is_posted_at_check_out_and_counted(): void
    {
        $r = $this->dayUse('DUS1');
        try {
            $this->service->checkOut($r->fresh());
            $this->fail('Ödenmemiş günübirlik ücretiyle çıkış yapıldı');
        } catch (ReservationException) {
        }
        // Ücret çıkış denemesinde yazıldı ve kaldı; ödeme sonrası çıkış
        $folio = $this->pay($r);
        $this->assertSame(1500.0, (float) DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'charge')->sum('amount'));
        $this->service->checkOut($r->fresh());
        $this->assertSame(['checked_out', 'posted'], [$r->fresh()->status, $r->nightRows()->value('status')]);
        $this->assertSame(1, DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'charge')->count());

        // Ön faturalı günübirlik: çıkışta ön fatura geri alınmaz
        $b = $this->dayUse('DUS2');
        app(AdvanceBillService::class)->post($b->fresh());
        $folioB = $this->pay($b);
        $this->service->checkOut($b->fresh());
        $this->assertSame(['checked_out', 'posted', 0.0], [$b->fresh()->status, $b->nightRows()->value('status'), (float) $folioB->fresh()->balance]);
        $this->assertSame(0, DB::table('pms_postings')->where('folio_id', $folioB->id)->whereNotNull('reversal_of_id')->count());

        app(NightAuditService::class)->run($this->property);
        $stats = DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertSame([0, 2], [(int) $stats->rooms_sold, (int) $stats->rooms_day_use]);
        $typeRevenue = (float) DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')->where('dimension_key', 'DUS')->value('room_revenue');
        $this->assertGreaterThan(0, $typeRevenue);   // günübirlik net oda geliri oda tipinde
        $this->assertGreaterThan(0, (float) $stats->room_revenue);
    }
}
