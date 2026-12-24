<?php

namespace Tests\Feature\Migration;

use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Fidelio'dan aktarılmış içerideki dövizli misafirin bütün yolu: aktarım → gece kapanışı → uzatma → gece kapanışı → çıkış.
 * Elle hesap: gece 100 EUR, Fidelio kuru 38,5 → 3.850,00 TRY. İçinde kahvaltı 2 kişi × 10 USD, giriş günü (30.11) kuru 35 → 700,00;
 * oda 3.150,00. Günün kurları (EUR 44 / 46 / 48, USD 36 / 37 / 38) hiçbir gecede kullanılmaz (Setup.txt 25237–25241, Not automatic).
 */
class ImportedForeignStayTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->source = new FakeFidelioSource([['PROFILE_ID' => '1002', 'NAME1' => 'ORNEK', 'NAME2' => 'MISAFIR', 'PROFILE_INTERNALCATEGORY' => '4',
            'CREATIONDATE' => '2024-01-15 10:00:00', 'NATION' => 'TR', 'COUNTRY' => 'TR', 'EMAIL' => null, 'ACTIVE_STATUS' => '1', 'MERGEDTO_PROFILE_ID' => null]]);
        $this->app->instance(FidelioSource::class, $this->source);
        $type = $this->roomType('DBL', 4);
        $board = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'BBU', 'name' => 'Kahvaltı', 'type' => 'board', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => true]);
        DB::table('pms_package_elements')->insert(['package_id' => $board, 'transaction_code_id' => $this->code('110'), 'calc' => 'per_person', 'amount_adult' => 10, 'amount_child' => 0, 'currency_code' => 'USD']);
        $rate = $this->rateCode('EURBB', ['currency_code' => 'EUR', 'package_id' => $board]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 90, 'price_2' => 100]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        foreach (['2026-11-30' => [39, 35], '2026-12-01' => [44, 36], '2026-12-02' => [46, 37], '2026-12-03' => [48, 38]] as $date => [$eur, $usd]) {
            foreach (['EUR' => $eur, 'USD' => $usd] as $currency => $fx) {
                DB::table('pms_currencies')->insertOrIgnore(['code' => $currency, 'name' => $currency, 'is_active' => true]);
                DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => $currency, 'business_date' => $date, 'rate_type' => 'day', 'ratecode_rate' => $fx, 'posting_rate' => $fx]);
            }
        }
        $this->reservation($type, $rate, '2027-01-10', 1);   // segment / kaynak kodları
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $id, string $arrival, string $departure, int $status, string $room, array $extra = []): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arrival; $n < $departure; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = $extra + ['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arrival, 'DEPARTUREDATE' => $departure,
                'ROOMNUMBER' => $room, 'ROOMTYPE' => 'DBL', 'RATEROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0, 'RATECODE' => 'EURBB',
                'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'EUR', 'EXCHANGERATE' => '38.5',
                'RATECODEAMOUNT' => '3850', 'FOREIGNRATECODEAMOUNT' => '100', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1,
                'CALCULATEDSTATUS' => $status, 'GUESTNAME' => 'ORNEK MISAFIR'];
        }

        return $out;
    }

    private function import(array $rows): Reservation
    {
        $this->source->live = $rows;
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));
        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);   // geçiş yapıldı: kapanış RS PMS'te

        return Reservation::query()->where('legacy_id', $rows[0]['RESERVATION_ID'])->sole();
    }

    private function closeDay(string $bd): void
    {
        $this->travelTo(CarbonImmutable::parse($bd, 'Europe/Nicosia')->addDay()->setTime(3, 0));
        app(NightAuditService::class)->run($this->property);
        $this->assertSame(CarbonImmutable::parse($bd)->addDay()->toDateString(), Property::query()->findOrFail($this->property)->current_business_date->toDateString());
    }

    /** @return array<string, float> departman => TRY */
    private function posted(Reservation $r, string $night): array
    {
        return DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('f.reservation_id', $r->id)->whereDate('p.stay_date', $night)->groupBy('t.code')->orderBy('t.code')->selectRaw('t.code, SUM(p.amount) AS a')->pluck('a', 'code')
            ->map(fn ($a) => round((float) $a, 2))->all();
    }

    /** @return array<string, float> gün => tahmin raporunun geliri */
    private function forecast(): array
    {
        $rows = app(ReportBuilder::class)->run('forecast', Property::query()->findOrFail($this->property),
            ['from' => CarbonImmutable::parse('2026-12-01'), 'to' => CarbonImmutable::parse('2026-12-03')])['rows'];

        return collect($rows)->mapWithKeys(fn ($r) => [$r['date'] => (float) $r['revenue']])->all();
    }

    public function test_import_audit_extension_and_check_out_use_one_rate(): void
    {
        $r = $this->import($this->rows('9101', '2026-11-30', '2026-12-03', 3, 'DBL1'));
        $this->assertSame(['in_house', 'EUR', null], [$r->status, $r->currency_code, $r->fx_contract_date]);
        $this->assertSame(3850.0, app(ProformaService::class)->nightTotals($r)['2026-12-01']['amount']);
        $this->closeDay('2026-12-01');
        $this->assertSame(['100' => 3150.0, '110' => 700.0], $this->posted($r, '2026-12-01'));
        $this->assertSame([], $this->posted($r, '2026-11-30'));   // Fidelio'nun yazdığı gece yeniden yazılmaz

        app(ReservationService::class)->changeDates($r->fresh(), '2026-11-30', '2026-12-04');
        $this->assertSame([3850.0, 3850.0], array_map(fn ($d) => app(ProformaService::class)->nightTotals($r->fresh())[$d]['amount'], ['2026-12-02', '2026-12-03']));
        $this->assertSame(['2026-12-01' => 3850.0, '2026-12-02' => 3850.0, '2026-12-03' => 3850.0], $this->forecast());   // kapanıştan önce
        $this->closeDay('2026-12-02');
        $this->closeDay('2026-12-03');
        $this->assertSame([['100' => 3150.0, '110' => 700.0], ['100' => 3150.0, '110' => 700.0]], [$this->posted($r, '2026-12-02'), $this->posted($r, '2026-12-03')]);
        $this->assertSame(['2026-12-01' => 3850.0, '2026-12-02' => 3850.0, '2026-12-03' => 3850.0], $this->forecast());   // kapanıştan sonra aynı

        $folio = $r->folios()->where('window', 1)->sole();
        $this->assertSame(11550.0, round((float) $folio->balance, 2));   // 3 × 3.850
        $cash = TransactionCode::query()->where('property_id', $this->property)->where('type', 'payment')->orderBy('id')->firstOrFail();
        app(PostingService::class)->payment($folio, $cash, 11550.0);
        app(ReservationService::class)->checkOut($r->fresh());
        $this->assertSame(['checked_out', 0.0], [$r->fresh()->status, round((float) $r->folios()->sum('balance'), 2)]);
        $this->assertSame(['2026-12-01' => 3850.0, '2026-12-02' => 3850.0, '2026-12-03' => 3850.0], $this->forecast());   // çıkıştan sonra
    }

    /** Gelmemiş aktarılmış rezervasyon: kur kayıttakidir (sürüm notu 8.9.5.0, TT 18069); uzatılan ve öne alınan gece de aynı kuru alır. */
    public function test_nights_added_before_arrival_take_the_reservations_rate(): void
    {
        $r = $this->import($this->rows('9102', '2026-12-10', '2026-12-12', 0, ''));
        $this->assertSame('confirmed', $r->status);
        app(ReservationService::class)->changeDates($r, '2026-12-09', '2026-12-13');
        $sql = DB::table('pms_reservation_nights as n')->where('n.reservation_id', $r->id)->where('n.status', 'expected')->orderBy('n.stay_date')
            ->selectRaw('('.ContractExchangeRate::nightSql($this->property, 'n').') AS r')->pluck('r')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([38.5, 38.5, 38.5, 38.5], $sql);
        $this->assertSame([3850.0, 3850.0, 3850.0, 3850.0], array_values(array_map(fn ($n) => $n['amount'], app(ProformaService::class)->nightTotals($r->fresh()))));
    }

    /** No contracted rate: "Posting routine does not look at contracted exchange rates on the reservation" (Setup.txt 25261). */
    public function test_no_contracted_rate_ignores_the_imported_rate(): void
    {
        DB::table('pms_rate_codes')->where('code', 'EURBB')->update(['fx_refresh_method' => 'no_contracted_rate']);
        $r = $this->import($this->rows('9103', '2026-12-01', '2026-12-03', 3, 'DBL2'));
        $this->assertSame(4400.0, $this->forecast()['2026-12-01']);   // günün kuru 44
        $this->closeDay('2026-12-01');
        $this->assertSame(['100' => 3680.0, '110' => 720.0], $this->posted($r, '2026-12-01'));   // 20 USD × 36 = 720
        $this->closeDay('2026-12-02');
        $this->assertSame(['100' => 3860.0, '110' => 740.0], $this->posted($r, '2026-12-02'));   // 4.600; 20 USD × 37 = 740
    }

    /** Sabit ücret gecenin dövizindeyse rezervasyonun aktarılmış kuru (38,5), başka dövizdeyse giriş gününün kuru (USD 35). */
    public function test_fixed_charges_of_an_imported_stay_use_its_rate(): void
    {
        $r = $this->import($this->rows('9104', '2026-11-30', '2026-12-03', 3, 'DBL3'));
        foreach (['EUR', 'USD'] as $currency) {
            app(FixedChargeService::class)->add($r->fresh(), ['transaction_code_id' => $this->code('100'), 'description' => $currency, 'quantity' => 1, 'amount' => 10, 'frequency' => 'daily',
                'date_from' => '2026-12-01', 'date_to' => '2026-12-02', 'currency_code' => $currency]);
        }
        $this->closeDay('2026-12-01');
        $this->closeDay('2026-12-02');
        $rows = DB::table('pms_postings')->where('source', 'fixed_charge')->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $this->assertSame([385.0, 350.0, 385.0, 350.0], $rows);
    }
}
