<?php

namespace Tests\Feature\Migration;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * HATA-154: RS PMS'te tarihi elle değişmiş Fidelio rezervasyonunda Fidelio'nun elle değişmeyen alanları (oda tipi, fiyat kodu, gece fiyatı,
 * kişi) korunan tarihlerin gecelerine de yazılır; elle değişen alan başlıkta da gecede de korunur. Başlık ile geceler ayrışmaz. Veriler uydurmadır.
 */
class ManualDatesNightsTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private User $user;

    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([
            ['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-01-15 10:00:00',
                'NATION' => 'TR', 'COUNTRY' => 'TR', 'EMAIL' => 'kaya@example.test', 'ACTIVE_STATUS' => '1', 'MERGEDTO_PROFILE_ID' => null],
        ]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->roomType('ZMT', 8);
        $this->roomType('ZMF', 8);
        $this->rateCode('ZIND');
        $this->rateCode('ZBOOK');
        $this->rateCode('ZSTF');
        $this->flatRate('ZIND', 2000);
        $this->flatRate('ZBOOK', 3000);
        $this->flatRate('ZSTF', 1500);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function rows(string $id, string $arr, string $dep, string $type, string $rate, string $amount, int $adults): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arr; $n < $dep; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = ['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arr,
                'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => '', 'ROOMTYPE' => $type, 'RATEROOMTYPE' => $type, 'NOOFROOMS' => 1, 'NOOFADULTS' => $adults, 'CHILDREN' => 0,
                'RATECODE' => $rate, 'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY',
                'RATECODEAMOUNT' => $amount, 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 0, 'GUESTNAME' => 'KAYA AYSE'];
        }

        return $out;
    }

    private function sync(array $rows): void
    {
        $this->source->live = $rows;
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));
    }

    /** Başlık ile iptal olmayan geceler: oda tipi, kişi, fiyat kodu (elle fiyatlı gece hariç), toplam, tarih aralığı aynı. */
    private function assertConsistent(Reservation $r, string $case): void
    {
        $r->refresh();
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')->get();
        $this->assertSame([$r->arrival_date->toDateString(), $r->departure_date->subDay()->toDateString()],
            [substr((string) $nights->first()->stay_date, 0, 10), substr((string) $nights->last()->stay_date, 0, 10)], $case.': tarih aralığı');
        $this->assertCount($r->arrival_date->diffInDays($r->departure_date), $nights, $case.': gece sayısı');
        $this->assertSame([(int) $r->room_type_id], $nights->pluck('room_type_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), $case.': oda tipi');
        $this->assertSame([(int) $r->adults], $nights->pluck('adults')->map(fn ($v) => (int) $v)->unique()->values()->all(), $case.': kişi');
        $priced = $nights->filter(fn ($n) => ! $n->is_overridden || $n->override_source === 'legacy');
        $this->assertSame([(int) $r->rate_code_id], $priced->pluck('rate_code_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), $case.': fiyat kodu');
        $this->assertEqualsWithDelta((float) $nights->sum('amount'), (float) $r->total_room_amount, 0.001, $case.': toplam');
    }

    /** @return array<string, float> tarih → gece tutarı */
    private function amounts(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')
            ->pluck('amount', 'stay_date')->mapWithKeys(fn ($v, $k) => [substr((string) $k, 0, 10) => (float) $v])->all();
    }

    public function test_fidelio_room_type_and_rate_reach_the_nights_of_manually_changed_dates(): void
    {
        $this->sync($this->rows('9101', $this->d(2), $this->d(5), 'ZMF', 'ZIND', '2500', 2));
        $r = Reservation::query()->where('legacy_id', '9101')->firstOrFail();
        $this->actingAs($this->user);
        app(ReservationService::class)->changeDates($r, $this->d(2), $this->d(6), $this->user->id);   // personel: +1 gece (yalnız RS PMS'te)

        // Fidelio: oda tipi YMT, fiyat kodu ZBOOK, gece 2600; tarihler Fidelio'da eski hâliyle
        $this->sync($this->rows('9101', $this->d(2), $this->d(5), 'ZMT', 'ZBOOK', '2600', 2));
        $r->refresh();
        $this->assertSame([$this->d(6), $this->id('pms_room_types', 'ZMT'), $this->id('pms_rate_codes', 'ZBOOK')],
            [$r->departure_date->toDateString(), (int) $r->room_type_id, (int) $r->rate_code_id], 'tarih RS PMS\'te, oda tipi ve fiyat Fidelio\'dan');
        // Ortak gecelerde Fidelio'nun gece fiyatı, yalnız RS PMS'te olan gecede yeni koda göre RS PMS fiyatı
        $this->assertSame([$this->d(2) => 2600.0, $this->d(3) => 2600.0, $this->d(4) => 2600.0, $this->d(5) => 3000.0], $this->amounts($r));
        $this->assertConsistent($r, '9101');
        $this->assertEqualsWithDelta(10800.0, (float) $r->total_room_amount, 0.001);
    }

    public function test_header_and_nights_never_diverge_for_any_combination_of_manual_changes(): void
    {
        $cases = [
            'yalnız tarih' => ['dates'], 'tarih + kişi' => ['dates', 'pax'], 'tarih + fiyat' => ['dates', 'rate'], 'tarih + kişi + fiyat' => ['dates', 'pax', 'rate'],
            'yalnız kişi' => ['pax'], 'yalnız fiyat' => ['rate'], 'kişi + fiyat' => ['pax', 'rate'], 'elle değişiklik yok' => [],
        ];
        $this->actingAs($this->user);
        foreach (array_values(array_keys($cases)) as $i => $case) {
            $groups = $cases[$case];
            $legacy = (string) (9200 + $i);
            $this->sync($this->rows($legacy, $this->d(2), $this->d(5), 'ZMF', 'ZIND', '2500', 2));
            $r = Reservation::query()->where('legacy_id', $legacy)->firstOrFail();
            $service = app(ReservationService::class);
            if (in_array('dates', $groups, true)) {
                $r = $service->changeDates($r, $this->d(2), $this->d(6), $this->user->id);
            }
            if (in_array('pax', $groups, true)) {
                $r = $service->update($r->fresh(), ['adults' => 3], $this->user->id);
            }
            if (in_array('rate', $groups, true)) {
                $r = $service->update($r->fresh(), ['rate_code_id' => $this->id('pms_rate_codes', 'ZSTF')], $this->user->id);
            }
            $before = $this->amounts($r->fresh());

            $this->sync($this->rows($legacy, $this->d(2), $this->d(5), 'ZMT', 'ZBOOK', '2600', 1));
            $r = $r->fresh();
            $this->assertConsistent($r, $case);
            $this->assertSame($this->id('pms_room_types', 'ZMT'), (int) $r->room_type_id, $case.': oda tipi elle değişmedi, Fidelio\'dan');
            $this->assertSame(in_array('pax', $groups, true) ? 3 : 1, (int) $r->adults, $case.': kişi');
            $this->assertSame($this->id('pms_rate_codes', in_array('rate', $groups, true) ? 'ZSTF' : 'ZBOOK'), (int) $r->rate_code_id, $case.': fiyat kodu');
            $this->assertSame(in_array('dates', $groups, true) ? $this->d(6) : $this->d(5), $r->departure_date->toDateString(), $case.': çıkış');
            if (in_array('rate', $groups, true)) {
                $this->assertSame($before, $this->amounts($r), $case.': elle değişen fiyat gecelerde korunur');
            } else {
                $expected = [$this->d(2) => 2600.0, $this->d(3) => 2600.0, $this->d(4) => 2600.0] + (in_array('dates', $groups, true) ? [$this->d(5) => 3000.0] : []);
                $this->assertSame($expected, $this->amounts($r), $case.': gece fiyatı');
            }
        }
    }

    public function test_manually_priced_and_posted_nights_do_not_change(): void
    {
        $this->sync($this->rows('9301', $this->d(-1), $this->d(4), 'ZMF', 'ZIND', '2500', 2));
        $r = Reservation::query()->where('legacy_id', '9301')->firstOrFail();
        $this->actingAs($this->user);
        $r = app(ReservationService::class)->changeDates($r, $this->d(-1), $this->d(5), $this->user->id, null, true);
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('id', 'stay_date')
            ->mapWithKeys(fn ($v, $k) => [substr((string) $k, 0, 10) => (int) $v]);
        // Elle fiyatlı gece (kart) ve folyoya işlenmiş gece (dün)
        DB::table('pms_reservation_nights')->where('id', $nights[$this->d(2)])->update(['amount' => 1999, 'manual_amount' => 1999, 'is_overridden' => true, 'override_source' => 'card']);
        $folio = app(FolioService::class)->window($r, 1);
        $posting = DB::table('pms_postings')->insertGetId(['property_id' => $this->property, 'business_date' => $this->d(-1), 'folio_id' => $folio->id, 'reservation_id' => $r->id,
            'transaction_code_id' => $this->code('100'), 'ledger' => 'guest', 'kind' => 'charge', 'description' => 'Oda', 'quantity' => 1, 'unit_price' => 2000,
            'net_amount' => 2000, 'tax_amount' => 0, 'amount' => 2000, 'source' => 'import']);   // Fidelio'dan devralınan gece kaydı
        DB::table('pms_reservation_nights')->where('id', $nights[$this->d(-1)])->update(['posted_posting_id' => $posting]);
        $kept = fn (int $id) => (array) DB::table('pms_reservation_nights')->where('id', $id)->first(['room_type_id', 'rate_code_id', 'amount', 'adults', 'manual_amount', 'is_overridden']);
        [$manual, $posted] = [$kept($nights[$this->d(2)]), $kept($nights[$this->d(-1)])];

        $this->sync($this->rows('9301', $this->d(-1), $this->d(4), 'ZMT', 'ZBOOK', '2600', 2));
        $this->assertSame($posted, $kept($nights[$this->d(-1)]), 'folyoya işlenmiş gece değişmez');
        $this->assertSame(['amount' => 1999.0, 'manual' => 1999.0, 'rate' => $manual['rate_code_id']],
            ['amount' => (float) $kept($nights[$this->d(2)])['amount'], 'manual' => (float) $kept($nights[$this->d(2)])['manual_amount'], 'rate' => $kept($nights[$this->d(2)])['rate_code_id']],
            'elle fiyatlı gecenin fiyatı değişmez');
        $this->assertSame([2600.0, 2600.0, 3000.0], [$this->amounts($r)[$this->d(0)], $this->amounts($r)[$this->d(3)], $this->amounts($r)[$this->d(4)]]);
        $this->assertEqualsWithDelta(array_sum($this->amounts($r)), (float) $r->fresh()->total_room_amount, 0.001);
    }

    /** İş gününden önceki gece: Fidelio'da karşılığı varsa Fidelio'ya uyar; yalnız RS PMS'te olan geçmiş gece hiç değişmez. */
    public function test_past_rs_only_nights_stay_as_they_are_and_past_common_nights_follow_fidelio(): void
    {
        $this->sync($this->rows('9501', $this->d(-3), $this->d(2), 'ZMF', 'ZIND', '2500', 2));
        $r = Reservation::query()->where('legacy_id', '9501')->firstOrFail();
        $this->actingAs($this->user);
        $r = app(ReservationService::class)->changeDates($r, $this->d(-3), $this->d(3), $this->user->id, null, true);   // personel: +1 gece
        $night = fn (string $date) => (array) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $date)
            ->first(['room_type_id', 'rate_code_id', 'amount', 'adults', 'status']);
        $past = $night($this->d(-3));

        // Fidelio: giriş bir gün sonra, oda tipi / fiyat / kişi değişti; 27.. geçmiş gece (d-3) artık yalnız RS PMS'te
        $this->sync($this->rows('9501', $this->d(-2), $this->d(2), 'ZMT', 'ZBOOK', '2600', 1));
        $this->assertSame($past, $night($this->d(-3)), 'yalnız RS PMS\'te olan geçmiş gece yeniden fiyatlanmaz, oda tipi / kişi değişmez');
        $zmt = $this->id('pms_room_types', 'ZMT');
        foreach ([$this->d(-2), $this->d(-1)] as $date) {
            $this->assertSame([$zmt, 2600.0, 1], [(int) $night($date)['room_type_id'], (float) $night($date)['amount'], (int) $night($date)['adults']], $date.': Fidelio\'ya uyar');
        }
        $this->assertSame([$zmt, 3000.0, 1], [(int) $night($this->d(2))['room_type_id'], (float) $night($this->d(2))['amount'], (int) $night($this->d(2))['adults']],
            'iş günü ve sonrasındaki yalnız RS PMS gecesi yeni koda göre');
        $this->assertEqualsWithDelta(array_sum($this->amounts($r)), (float) $r->fresh()->total_room_amount, 0.001);
    }

    /** Yalnız RS PMS'te olan gece yeniden fiyatlanırken para birimi değişirse eski kur ve döviz tutarları kalmaz (staleForeign gibi). */
    public function test_repriced_rs_only_night_drops_the_old_exchange_rate_and_foreign_amounts(): void
    {
        $this->sync($this->rows('9601', $this->d(2), $this->d(5), 'ZMF', 'ZIND', '2500', 2));
        $r = Reservation::query()->where('legacy_id', '9601')->firstOrFail();
        $this->actingAs($this->user);
        app(ReservationService::class)->changeDates($r, $this->d(2), $this->d(6), $this->user->id);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $this->d(5))
            ->update(['currency_code' => 'EUR', 'exchange_rate' => 40, 'foreign_amount' => 62.5, 'foreign_net_amount' => 55, 'package_foreign_amount' => 5]);

        $this->sync($this->rows('9601', $this->d(2), $this->d(5), 'ZMT', 'ZBOOK', '2600', 2));
        $n = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $this->d(5))->first();
        $this->assertSame(['TRY', 3000.0, null, null, null, null],
            [$n->currency_code, (float) $n->amount, $n->exchange_rate, $n->foreign_amount, $n->foreign_net_amount, $n->package_foreign_amount]);
    }
}
