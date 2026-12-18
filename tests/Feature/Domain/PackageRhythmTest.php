<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Services\TaxRateService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** HATA-115: paket yazma ritmi, fiyata dahil olmayan pansiyon ve ek paketler gece kapanışında. */
class PackageRhythmTest extends DomainTestCase
{
    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        app(TaxRateService::class)->importFidelioRates($this->property, ['100' => 10, '110' => 10, '130' => 10], CarbonImmutable::parse('2026-01-01'));
        $this->type = $this->roomType('DBL', 2);
    }

    private function package(string $code, string $rhythm, bool $included, float $adult, string $calc = 'per_person', string $type = 'board', string $tc = '110'): int
    {
        $id = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code, 'type' => $type, 'posting_rhythm' => $rhythm, 'is_included_in_rate' => $included]);
        DB::table('pms_package_elements')->insert(['package_id' => $id, 'transaction_code_id' => $this->code($tc), 'calc' => $calc, 'amount_adult' => $adult, 'amount_child' => 0]);

        return $id;
    }

    private function stay(int $packageId, int $nights = 3): Reservation
    {
        $rate = $this->rateCode('PKG'.$packageId, ['package_id' => $packageId]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_2' => 6000]);
        $service = app(ReservationService::class);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Paket, Misafir', 'nationality_code' => 'TR']);
        $r = $service->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $rate, 'adults' => 2,
            'arrival_date' => '2026-12-01', 'departure_date' => CarbonImmutable::parse('2026-12-01')->addDays($nights)->toDateString(),
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'P'.($packageId % 100), 'name' => 'Paket']),
            'source_code_id' => DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'P'.($packageId % 100), 'name' => 'Paket']),
        ]);
        $service->assignRoom($r, Room::query()->where('number', 'DBL1')->firstOrFail());

        return $service->checkIn($r->fresh());
    }

    /** @return array<string, float> kod => toplam, gece tarihine göre */
    private function posted(Reservation $r, string $date): array
    {
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail();

        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.folio_id', $folio->id)
            ->where('p.stay_date', $date)->groupBy('t.code')->selectRaw('t.code, SUM(p.amount) as total')->orderBy('t.code')->pluck('total', 'code')->map(fn ($a) => (float) $a)->all();
    }

    private function audit(): void
    {
        app(NightAuditService::class)->run($this->property);
        $this->travel(1)->days();
    }

    public function test_arrival_only_board_and_add_on_packages_follow_rhythm(): void
    {
        $hb = $this->package('HBA', 'arrival', true, 900);                                                 // yalnız geliş gecesi, fiyata dahil
        $r = $this->stay($hb);
        $nights = $r->nightRows()->orderBy('stay_date')->get();
        $this->assertSame([1800.0, 0.0, 0.0], $nights->map(fn ($n) => (float) $n->package_included_amount)->all());

        $spa = $this->package('SPA', 'every_night', false, 250, 'per_room', 'addon', '130');                 // ek paket, her gece, fiyata ek
        $wine = $this->package('WINE', 'once', false, 300, 'per_room', 'addon', '130');                     // bir kez
        PackagePosting::attach($r, ['package_id' => $spa, 'quantity' => 2, 'date_from' => '2026-12-01', 'date_to' => '2026-12-02']);
        PackagePosting::attach($r, ['package_id' => $wine, 'quantity' => 1, 'date_from' => '2026-12-02', 'date_to' => '2026-12-03', 'amount_override' => 450]);
        try {
            PackagePosting::attach($r, ['package_id' => $spa, 'date_from' => '2026-12-03', 'date_to' => '2026-12-04']);   // çıkış gecesi konaklama dışında
            $this->fail('Konaklama dışı ek paket eklendi');
        } catch (ReservationException) {
        }

        $this->audit();
        $this->assertSame(['100' => 4200.0, '110' => 1800.0, '130' => 500.0], $this->posted($r, '2026-12-01'));
        $this->audit();
        $this->assertSame(['100' => 6000.0, '130' => 950.0], $this->posted($r, '2026-12-02'));   // pansiyon yok; SPA 2 × 250 + WINE 450 (bir kez)
        $this->audit();
        $this->assertSame(['100' => 6000.0], $this->posted($r, '2026-12-03'));                    // WINE ikinci kez yazılmaz, SPA dönemi bitti
    }

    public function test_not_included_board_is_charged_on_departure_night_only(): void
    {
        $dinner = $this->package('DIN', 'departure', false, 500);                                          // fiyata ek, yalnız son gece
        $r = $this->stay($dinner, 2);
        $this->audit();
        $this->assertSame(['100' => 6000.0], $this->posted($r, '2026-12-01'));
        $this->audit();
        $this->assertSame(['100' => 6000.0, '110' => 1000.0], $this->posted($r, '2026-12-02'));
    }
}
