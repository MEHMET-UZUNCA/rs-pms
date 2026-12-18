<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Services\ReservationService;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Ön faturadan sonra kısaltma: geri alınan geceler (HATA-102) satılmış sayılmaz, odayı bloke etmez. */
class AdvanceBillShortenTest extends DomainTestCase
{
    private Reservation $res;

    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->type = $this->roomType('DBL', 1);
        $this->rate = $this->rateCode('ADV');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 800, 'price_2' => 1000]);
        $this->res = $this->book('2026-12-01', '2026-12-05');
        app(ReservationService::class)->assignRoom($this->res->fresh(), Room::query()->where('number', 'DBL1')->firstOrFail());
        $this->res = app(ReservationService::class)->checkIn($this->res->fresh());
    }

    private function book(string $arrival, string $departure): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Kısa, Kalış', 'nationality_code' => 'TR']);

        return app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $this->rate, 'arrival_date' => $arrival,
            'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ]);
    }

    private function sold(string $date): int
    {
        return (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', $date)->value('sold_definite');
    }

    public function test_released_nights_free_the_room_and_inventory(): void
    {
        app(AdvanceBillService::class)->post($this->res->fresh());
        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-12-01', '2026-12-03');
        $this->assertSame(2, DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('status', 'cancelled')->count());
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('status', 'cancelled')->whereNotNull('room_id')->count());

        // Fidelio uyumlu görünüm (pro_isv_reservationinfo) geri alınan geceleri vermez
        $this->assertSame(['2026-12-01', '2026-12-02'], DB::table('pro_isv_reservationinfo')->where('RESERVATION_ID', $this->res->id)->orderBy('DETAIL_DATE')
            ->pluck('DETAIL_DATE')->map(fn ($d) => substr((string) $d, 0, 10))->all());

        // Envanter: 03 ve 04 boş; 02 dolu
        $this->assertSame([1, 0, 0], [$this->sold('2026-12-02'), $this->sold('2026-12-03'), $this->sold('2026-12-04')]);
        // Oda: yeni rezervasyon 03–05 için DBL1 seçilebilir ve atanabilir
        $this->assertContains('DBL1', app(ReservationExtrasService::class)->matchingRooms($this->property, $this->type, '2026-12-03', '2026-12-05', [])->pluck('number')->all());
        $next = $this->book('2026-12-03', '2026-12-05');
        app(ReservationService::class)->assignRoom($next->fresh(), Room::query()->where('number', 'DBL1')->firstOrFail());
        $this->assertSame('DBL1', Room::query()->find($next->fresh()->room_id)?->number);

    }

    /** HATA-101: kısalt → uzat sonrası kart (fiyatı değiştiren düzenleme, yeni tarih) 500 vermez; ters kayıtlı geceler silinmez. */
    public function test_shorten_extend_then_edit_keeps_nights_with_postings(): void
    {
        $svc = app(ReservationService::class);
        app(AdvanceBillService::class)->post($this->res->fresh());
        $svc->changeDates($this->res->fresh(), '2026-12-01', '2026-12-03');
        $svc->changeDates($this->res->fresh(), '2026-12-01', '2026-12-05');   // 03, 04 yeniden canlanır (ters kayıtlar bağlı)
        $svc->update($this->res->fresh(), ['adults' => 1]);
        $svc->changeDates($this->res->fresh(), '2026-12-01', '2026-12-04');
        $statuses = DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->orderBy('stay_date')->pluck('status', 'stay_date')
            ->mapWithKeys(fn ($v, $d) => [substr($d, 0, 10) => $v])->all();
        $this->assertSame(['2026-12-01' => 'posted', '2026-12-02' => 'posted', '2026-12-03' => 'expected', '2026-12-04' => 'cancelled'], $statuses);
        $this->assertSame([0, 1, 0], [$this->sold('2026-12-04'), $this->sold('2026-12-03'), $this->sold('2026-12-05')]);
    }

    /** HATA-101: erken check-out geri alındıktan sonra kart düzenlenir. */
    public function test_undo_check_out_then_edit(): void
    {
        $svc = app(ReservationService::class);
        app(AdvanceBillService::class)->post($this->res->fresh());
        app(NightAuditService::class)->run($this->property);   // iş günü 02.12
        $svc->changeDates($this->res->fresh(), '2026-12-01', '2026-12-02');
        $folio = Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->payment($folio, TransactionCode::query()->findOrFail($this->code('910')), (float) $folio->fresh()->balance);
        $svc->checkOut($this->res->fresh());
        $svc->undoCheckOut($this->res->fresh());
        $svc->changeDates($this->res->fresh(), '2026-12-01', '2026-12-04');
        $svc->update($this->res->fresh(), ['adults' => 1]);
        $this->assertSame(3, DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('status', '<>', 'cancelled')->count());
    }
}
