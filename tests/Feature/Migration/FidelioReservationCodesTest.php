<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Migration\FidelioCurrency;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\Database\ColumnLengths;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Rezervasyon aktarımı: tek para birimi eşlemesi (TRL yerel, SFR / CDN, EUP / USP ayrı birim, bilinmeyen rapora), Fidelio yer tutucu
 * kodları boş, eksik kodlar Geçiş Merkezi'nden açılır (fiyatsız fiyat kodu: gece tutarı Fidelio'dan). Birleşimler otelin verisinden
 * (kodlar gerçek, kişi ve tutarlar uydurma).
 */
class FidelioReservationCodesTest extends DomainTestCase
{
    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
        // Oda tipleri (EMF / YMF / YMT), fiyat kodları (27AGY/A, 27BOOKING, 27PRO, 27IND), pazarlar (AGI, IND, CAS), kaynak DIR, VIP 1–6 / 11:
        // otelin tanımları (RocksHotelReferenceSeeder; CHF, CAD, EUP / USP ve kur kuralındaki EUR / USD karşılığı dahil).
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE',
            'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00']], 'test:profiles');
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    /**
     * @param  list<array<string, mixed>>  $nights  gece başına değişen kolonlar (sırayla)
     * @return list<array<string, mixed>>
     */
    private function rows(string $id, string $type, string $rate, string $market, string $source, string $currency, array $extra = [], array $nights = [[]]): array
    {
        $out = [];
        foreach (array_values($nights) as $i => $night) {
            $date = $this->d(5 + $i);
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + $i, 'DETAIL_DATE' => $date, 'ARRIVALDATE' => $this->d(5),
                'DEPARTUREDATE' => $this->d(5 + count($nights)), 'ROOMTYPE' => $type, 'RATEROOMTYPE' => $type, 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                'RATECODE' => $rate, 'MARKETCODE' => $market, 'SOURCECODE' => $source, 'CURRENCY' => $currency, 'EXCHANGERATE' => '1',
                'RATECODEAMOUNT' => '4500', 'FOREIGNRATECODEAMOUNT' => '', 'PROFILE_ID' => 1002, 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 0,
                'CHANNELCODE' => ' No Channel Code', 'GUARANTEECODE' => 'Not selected'], $extra, $night);
        }

        return $out;
    }

    private function import(array ...$groups): array
    {
        return app(FidelioImporter::class)->importFrom('reservations', $this->property, array_merge(...$groups), 'test', ['from' => $this->d(-60)]);
    }

    private function res(string $legacy): ?Reservation
    {
        return Reservation::query()->where('property_id', $this->property)->where('legacy_id', $legacy)->first();
    }

    public function test_one_currency_mapping_trl_is_local_and_unknown_codes_are_reported_not_guessed(): void
    {
        $stats = $this->import(
            $this->rows('801', 'EMF', '27AGY/A', 'AGI', 'DIR', 'TRL'),   // bugün TRL ≠ TRY yüzünden yabancı sayılıp FK'ya takılıyordu
            $this->rows('802', 'YMT', '27BOOKING', 'IND', 'DIR', 'EUP', ['EXCHANGERATE' => '38.75', 'RATECODEAMOUNT' => '7750', 'FOREIGNRATECODEAMOUNT' => '200']),
            $this->rows('803', 'YMT', '27BOOKING', 'IND', 'DIR', 'USP', ['EXCHANGERATE' => '34.10', 'FOREIGNRATECODEAMOUNT' => '150']),
            $this->rows('804', 'YMT', '27BOOKING', 'IND', 'DIR', 'SFR', ['EXCHANGERATE' => '40.00', 'FOREIGNRATECODEAMOUNT' => '120']),
            $this->rows('805', 'YMT', '27BOOKING', 'IND', 'DIR', 'CDN', ['EXCHANGERATE' => '25.00', 'FOREIGNRATECODEAMOUNT' => '110']),
            $this->rows('806', 'YMT', '27BOOKING', 'IND', 'DIR', 'XYZ', ['FOREIGNRATECODEAMOUNT' => '99']),
        );

        $this->assertSame(['TRY', 'EUP', 'USP', 'CHF', 'CAD'], array_map(fn ($id) => $this->res($id)->currency_code, ['801', '802', '803', '804', '805']));
        $night = fn ($id) => DB::table('pms_reservation_nights')->where('reservation_id', $this->res($id)->id)->first();
        $this->assertSame([4500.0, null], [(float) $night('801')->amount, $night('801')->foreign_amount]);   // yerel: TL tutarı, döviz yok
        $this->assertSame([200.0, 200.0, 38.75], [(float) $night('802')->amount, (float) $night('802')->foreign_amount, (float) $night('802')->exchange_rate]);
        $this->assertSame(34.1, (float) $night('803')->exchange_rate);   // kur rezervasyonun kendisinden
        // Oda geliri toplamı para birimine göre ayrı (TL ile EUP / USP toplanmaz; Yazılımcı 1 bulgu 4)
        $this->assertEquals(['TRY' => 4500.0, 'EUP' => 200.0, 'USP' => 150.0, 'CHF' => 120.0, 'CAD' => 110.0], $stats['room_amount']);

        // Bilinmeyen para birimi: tahmin yok, rezervasyon aktarılmaz, hata ve eksik kod listesinde
        $this->assertNull($this->res('806'));
        $this->assertSame(1, $stats['failed'], json_encode($stats));
        $this->assertStringContainsString('currency_unknown', (string) DB::table('pms_legacy_import_errors')->where('legacy_id', '806')->value('error'));
        $this->assertSame(['currencies:XYZ'], LegacyMissingCodes::pending($this->property)->map(fn ($m) => $m->kind.':'.$m->code)->all());

        // Logo (ISO isteyen dış çıkış): EUP kur kuralındaki bankadaki karşılığıyla
        $this->assertSame(['EUR', 'USD', 'TRY'], [FidelioCurrency::iso('EUP', $this->property), FidelioCurrency::iso('USP', $this->property), FidelioCurrency::iso('TRY', $this->property)]);
        $this->assertSame(['TRY', 'CHF', 'CAD', 'EUP', null], array_map(fn ($c) => (new FidelioCurrency)->code($c), ['trl ', 'SFR', 'CDN', 'EUP', 'XYZ']));
    }

    public function test_fidelio_placeholders_are_empty_codes(): void
    {
        $this->import($this->rows('811', 'EMF', '27AGY/A', 'AGI', 'DIR', 'TRL'));
        $r = $this->res('811');
        $this->assertNull($r->channel_code_id);
        $this->assertSame((int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('id', $r->reservation_type_id)->value('id'), (int) $r->reservation_type_id);
        $this->assertSame(0, DB::table('pms_legacy_missing_codes')->whereIn('kind', ['channel_codes', 'reservation_types'])->count());
    }

    /** Otelin gerçek birleşimleri; eksikler listelenir, açılır, sonra rezervasyon aktarılır ve gece tutarı Fidelio'dan kalır. */
    public function test_missing_codes_are_listed_opened_from_the_migration_center_and_keep_fidelio_night_amounts(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $groups = [
            $this->rows('821', 'EMF', '27AGY/A', 'AGI', 'AGT', 'TRL'),
            $this->rows('822', 'YMF', 'DAV CASINO', 'CAS', 'CAS', 'USP', ['VIPCODE' => '11', 'FOREIGNRATECODEAMOUNT' => '180']),
            $this->rows('823', 'YMT', '27BOOKING', 'IND', 'DIR', 'EUP', ['FOREIGNRATECODEAMOUNT' => '95']),
            // tek rezervasyonda gece gece fiyat kodu ve pazar değişir
            $this->rows('824', 'YMT', '27PRO', 'AGI', 'DIR', 'TRL', [], [['RATECODE' => '27PRO', 'MARKETCODE' => 'AGI', 'RATECODEAMOUNT' => '4000'],
                ['RATECODE' => '27IND', 'MARKETCODE' => 'IND', 'RATECODEAMOUNT' => '4200'], ['RATECODE' => 'INDNY26', 'MARKETCODE' => 'IND', 'RATECODEAMOUNT' => '9000']]),
            $this->rows('825', 'XYZ', '27PRO', 'AGI', 'DIR', 'TRL'),   // oda tipi elle tanımlanır (uydurma kod)
            $this->rows('826', 'YMT', '27PRO', 'NWM', 'DIR', 'TRL', ['MARKETCODE_LONG' => 'Yeni Pazar']),   // uydurma pazar, açıklamalı
        ];
        DB::table('pms_vip_levels')->where('property_id', $this->property)->where('code', '11')->delete();   // VIP açılışı da denensin
        $stats = $this->import(...$groups);
        $this->assertSame(4, $stats['failed'], json_encode($stats));
        $this->assertSame(['821', '822', '825', '826'], DB::table('pms_legacy_import_errors')->orderBy('legacy_id')->pluck('legacy_id')->unique()->values()->all());
        $this->assertNotNull($this->res('823'));
        $this->assertNotNull($this->res('824'));   // gece fiyat kodu (INDNY26) yoksa başlığınki: rezervasyon geçer, kod listede

        $pending = LegacyMissingCodes::pending($this->property)->keyBy(fn ($m) => $m->kind.':'.$m->code);
        $this->assertEqualsCanonicalizing(['source_codes:AGT', 'rate_codes:DAV CASINO', 'source_codes:CAS', 'vip_levels:11', 'rate_codes:INDNY26',
            'room_types:XYZ', 'market_segments:NWM'], $pending->keys()->all());
        $this->assertSame('Yeni Pazar', $pending['market_segments:NWM']->description);
        $this->assertSame('USP', $pending['rate_codes:DAV CASINO']->currency_code);
        $this->assertFalse($pending['room_types:XYZ']->openable);

        // Ekran: liste, düğmeler; rezervasyon kartında açık uyarı
        $this->actingAs($admin)->get(route('setup.migration'))->assertOk()->assertSee('data-missing-code="rate_codes:DAV CASINO"', false)
            ->assertSee('data-missing-open-all', false)->assertSee(__('pms.migration.missing.manual'));
        // Prova bulgusu: VIP / kanal / rezervasyon tipi rezervasyonu durdurmaz (alan boş ya da varsayılan tip); uyarı "aktarılmaz" demez
        $sync = $this->actingAs($admin)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-missing-codes="6"', false)
            ->assertSee('data-sync-missing-optional="1"', false)->getContent();
        preg_match('/data-sync-missing-codes="6">(.*?)<\/div>/s', $sync, $blocking);
        $this->assertStringNotContainsString(__('pms.migration.missing.kinds.vip_levels').' 11', $blocking[1]);
        preg_match('/data-sync-missing-optional="1">(.*?)<\/div>/s', $sync, $optional);
        $this->assertStringContainsString(__('pms.migration.missing.kinds.vip_levels').' 11', $optional[1]);

        // Oda tipi buradan açılmaz
        $this->actingAs($admin)->post(route('setup.migration.missing.open', $pending['room_types:XYZ']->id))->assertSessionHas('error');
        // Tek kod, sonra hepsi
        $this->actingAs($admin)->post(route('setup.migration.missing.open', $pending['market_segments:NWM']->id))->assertSessionHas('status');
        $this->actingAs($admin)->post(route('setup.migration.missing.open-all'))->assertSessionHas('status');
        $this->assertSame(['room_types:XYZ'], LegacyMissingCodes::pending($this->property)->map(fn ($m) => $m->kind.':'.$m->code)->all());

        $rate = DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAV CASINO')->first();
        $this->assertSame([false, false, 'USP', 'DAV CASINO'], [(bool) $rate->is_active, (bool) $rate->is_public, $rate->currency_code, $rate->legacy_id]);
        $this->assertNotNull($rate->legacy_opened_at);
        $this->assertSame(0, DB::table('pms_rate_amounts')->where('rate_code_id', $rate->id)->count());   // fiyatsız
        $market = DB::table('pms_market_segments')->where('property_id', $this->property)->where('code', 'NWM')->first();
        $this->assertSame(['Yeni Pazar', true, 'NWM'], [$market->name, (bool) $market->is_active, $market->legacy_id]);
        $this->assertNotNull(DB::table('pms_vip_levels')->where('property_id', $this->property)->where('code', '11')->value('legacy_opened_at'));
        $this->assertSame('AGT', DB::table('pms_source_codes')->where('property_id', $this->property)->where('code', 'AGT')->value('name'));   // açıklama yok: kod
        $this->assertSame(6, DB::table('pms_audit_logs')->where('action', 'legacy_opened')->count());
        $this->assertSame($admin->id, (int) DB::table('pms_legacy_missing_codes')->where('code', 'NWM')->where('kind', 'market_segments')->value('opened_by'));

        // Yeniden aktarım: hepsi geçer; açılan koddaki gece tutarı Fidelio'dan, "eski PMS fiyatı"
        $stats = $this->import(...array_merge(array_slice($groups, 0, 4), [$groups[5]]));
        $this->assertSame(0, $stats['failed'], json_encode($stats));
        $casino = $this->res('822');
        $this->assertSame('USP', $casino->currency_code);
        $n = DB::table('pms_reservation_nights')->where('reservation_id', $casino->id)->first();
        $this->assertSame([180.0, true, 'legacy'], [(float) $n->amount, (bool) $n->is_overridden, $n->override_source]);
        $mixed = DB::table('pms_reservation_nights')->where('reservation_id', $this->res('824')->id)->orderBy('stay_date')->get();
        $this->assertSame([4000.0, 4200.0, 9000.0], $mixed->pluck('amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([false, false, true], $mixed->pluck('is_overridden')->map(fn ($v) => (bool) $v)->all());   // yalnız INDNY26 gecesi
        $this->assertSame(['AGI', 'IND', 'IND'], $mixed->map(fn ($x) => DB::table('pms_market_segments')->where('id', $x->market_segment_id)->value('code'))->all());

        // Yeni satışa kapalı: personel tarih değiştirirken fiyat kodu kuralı (pasif kod) yetkili onayı ister (Suite8, HATA-141)
        $svc = app(ReservationService::class);
        try {
            $svc->changeDates($casino->fresh(), $this->d(5), $this->d(7), $admin->id);
            $this->fail('pasif fiyat koduyla tarih değişikliği onaysız geçmemeli');
        } catch (ReservationException $e) {
            $this->assertStringContainsString('DAV CASINO', $e->getMessage());
        }
        // Fiyat motoru yeniden hesaplamaz: eşitlemeyle uzayınca geceler Fidelio tutarında kalır, yeni gece aynı tutarla (fiyatsız kodda no_rate yok)
        SyncContext::run('fidelio', fn () => $svc->changeDates($casino->fresh(), $this->d(5), $this->d(7), $admin->id));
        $this->assertSame([180.0, 180.0], DB::table('pms_reservation_nights')->where('reservation_id', $casino->id)->where('status', '<>', 'cancelled')
            ->orderBy('stay_date')->pluck('amount')->map(fn ($v) => (float) $v)->all());
    }

    /**
     * eslesme.json Fidelio kodunu RS PMS koduna çevirdiyse (DAV CASINO → DAVC) eksik olan RS PMS'te aranan koddur: liste, hata notu,
     * "Tanımı aç" ve pending() eşlenmiş kodu kullanır; ekran ikisini birlikte gösterir (Yazılımcı 1 incelemesi, bulgu 2).
     */
    public function test_mapped_missing_code_uses_the_rs_pms_code_and_shows_the_fidelio_code(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $dir = sys_get_temp_dir().'/fidelio-map-'.uniqid();
        mkdir($dir);
        $rows = $this->rows('831', 'YMF', 'DAV CASINO', 'CAS', 'DIR', 'USP', ['FOREIGNRATECODEAMOUNT' => '180']);
        $h = fopen($dir.'/PRO_ISV_RESERVATIONINFO.csv', 'w');
        fputcsv($h, array_keys($rows[0]), ';', '"', '');
        foreach ($rows as $r) {
            fputcsv($h, array_values($r), ';', '"', '');
        }
        fclose($h);
        file_put_contents($dir.'/eslesme.json', json_encode(['rate_codes' => ['DAV CASINO' => 'DAVC']]));
        $run = fn () => app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['reservations'], 'from' => $this->d(-60)], $admin->id);

        try {
            $report = $run();
            $this->assertNull($this->res('831'));
            $this->assertSame(['DAV CASINO → DAVC'], array_keys($report['missing_codes']['rate_codes'] ?? []), json_encode($report['missing_codes']));
            $note = MigrationNote::render((string) DB::table('pms_legacy_import_errors')->where('legacy_id', '831')->value('error'));
            $this->assertStringContainsString('DAV CASINO → DAVC', (string) $note);

            $pending = LegacyMissingCodes::pending($this->property)->keyBy(fn ($m) => $m->kind.':'.$m->code);
            $this->assertSame(['rate_codes:DAVC'], $pending->keys()->all());
            $this->assertSame(['DAV CASINO', 'DAV CASINO → DAVC'], [$pending['rate_codes:DAVC']->source_code, $pending['rate_codes:DAVC']->label]);
            $this->actingAs($admin)->get(route('setup.migration'))->assertOk()->assertSee('data-missing-code="rate_codes:DAVC"', false)
                ->assertSee('data-missing-source="DAV CASINO"', false)->assertSee('DAV CASINO → DAVC');

            // "Tanımı aç" eşlenmiş kodu açar (Fidelio kodu legacy_id'de); liste boşalır, yeniden aktarım geçer
            $this->actingAs($admin)->post(route('setup.migration.missing.open', $pending['rate_codes:DAVC']->id))->assertSessionHas('status');
            $this->assertSame('DAV CASINO', DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAVC')->value('legacy_id'));
            $this->assertFalse(DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAV CASINO')->exists());
            $this->assertCount(0, LegacyMissingCodes::pending($this->property));
            $run();
            $this->assertSame('DAVC', DB::table('pms_rate_codes')->where('id', $this->res('831')?->rate_code_id)->value('code'));
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
    }

    public function test_reservation_raw_record_keeps_every_read_column_with_night_changes_apart(): void
    {
        $rows = $this->rows('851', 'YMT', '27PRO', 'AGI', 'DIR', 'TRL', ['GUESTNAME' => 'Örnek', 'BOOKER' => '  ', 'COMMENTS' => 'NULL'],
            [['RATECODE' => '27PRO', 'RATECODEAMOUNT' => '4000'], ['RATECODE' => '27IND', 'MARKETCODE' => 'IND', 'RATECODEAMOUNT' => '4200']]);
        $this->import($rows, $this->rows('852', 'YMT', 'NOPE26', 'AGI', 'DIR', 'TRL'));   // 852 eksik fiyat koduyla yazılmaz

        $raw = LegacyRawRecords::get($this->property, 'reservations', '851');
        $this->assertSame('PRO_ISV_RESERVATIONINFO', $raw['view']);
        $this->assertSame(['851', 'Örnek', 'TRL', 'YMT'], [$raw['common']['RESERVATION_ID'], $raw['common']['GUESTNAME'], $raw['common']['CURRENCY'], $raw['common']['ROOMTYPE']]);
        $this->assertArrayNotHasKey('BOOKER', $raw['common']);   // boş ve "NULL" yazılmaz
        $this->assertArrayNotHasKey('COMMENTS', $raw['common']);
        $this->assertCount(2, $raw['rows']);
        $this->assertSame(['27PRO', '27IND'], array_column($raw['rows'], 'RATECODE'));
        $this->assertSame(['AGI', 'IND'], array_column($raw['rows'], 'MARKETCODE'));
        $this->assertArrayNotHasKey('RATECODE', $raw['common']);
        $this->assertNotNull(LegacyRawRecords::get($this->property, 'reservations', '852'));   // yazılamayan rezervasyonun da ham kaydı var

        // KVKK: anonimleştirilen misafirin rezervasyonu yeniden okununca ham kaydı yazılmaz
        DB::table('pms_profiles')->where('id', $this->res('851')->profile_id)->update(['anonymized_at' => now()]);
        DB::table(LegacyRawRecords::TABLE)->where('entity', 'reservations')->where('legacy_id', '851')->delete();
        $this->import($rows);
        $this->assertNull(LegacyRawRecords::get($this->property, 'reservations', '851'));
    }

    public function test_live_sync_reads_foreign_night_prices_for_foreign_reservations(): void
    {
        $this->import($this->rows('831', 'YMT', '27BOOKING', 'IND', 'DIR', 'EUP', ['FOREIGNRATECODEAMOUNT' => '95', 'RATECODEAMOUNT' => '3700']));
        $this->import($this->rows('832', 'YMT', '27BOOKING', 'IND', 'DIR', 'TRL', ['RATECODEAMOUNT' => '3700', 'FOREIGNRATECODEAMOUNT' => '95']));
        $m = new \ReflectionMethod(LiveSyncService::class, 'sourcePrices');
        $live = app(LiveSyncService::class);
        $rec = fn ($id) => ['raw' => $this->rows($id, 'YMT', '27BOOKING', 'IND', 'DIR', $id === '831' ? 'EUP' : 'TRL', ['FOREIGNRATECODEAMOUNT' => '95', 'RATECODEAMOUNT' => '3700'])];
        $this->assertSame([$this->d(5) => 95.0, $this->d(6) => 95.0], $m->invoke($live, $rec('831'), $this->d(5), $this->d(7), $this->res('831')));
        $this->assertSame([$this->d(5) => 3700.0, $this->d(6) => 3700.0], $m->invoke($live, $rec('832'), $this->d(5), $this->d(7), $this->res('832')));
    }

    /** Folyo devri: tutar Fidelio'nun yerel biriminde (BASECURRENCY TRL = TRY); yerel birimi tutmayan rezervasyon devir almaz, rapora. */
    public function test_balances_need_the_local_currency_to_match(): void
    {
        $rooms = DB::table('pms_rooms')->where('property_id', $this->property)->where('room_type_id', DB::table('pms_room_types')->where('property_id', $this->property)
            ->where('code', 'EMF')->value('id'))->whereNull('current_reservation_id')->orderBy('id')->limit(2)->pluck('number')->all();
        $this->assertCount(2, $rooms);
        $inHouse = fn ($id) => $this->rows($id, 'EMF', '27AGY/A', 'AGI', 'DIR', 'TRL', ['CALCULATEDSTATUS' => 3, 'ROOMNUMBER' => $id === '841' ? $rooms[0] : $rooms[1],
            'ARRIVALDATE' => $this->d(-1), 'DETAIL_DATE' => $this->d(-1)]);
        $this->import($inHouse('841'), $inHouse('842'));
        $this->assertSame('in_house', $this->res('841')?->status);
        $row = fn ($res, $base, $amount) => ['POSTING_RES_ID' => $res, 'POSTING_ID' => random_int(1, 999999), 'POSTING_LEDGERSTATUS' => '0', 'POSTING_SUMUPAMOUNT' => $amount,
            'POSTING_DC_NUMBER' => '200', 'POSTING_WINDOW_ID' => '1', 'BASECURRENCY' => $base, 'POSTING_CURRENCY' => 'EUP'];
        $stats = app(FidelioImporter::class)->importFrom('balances', $this->property, [$row('841', 'TRL', '1500'), $row('842', 'XYZ', '900')], 'test:balances');
        $this->assertSame(1, $stats['posted'], json_encode($stats));
        $this->assertSame(1, $stats['currency_skipped']);
        $this->assertStringContainsString('base_currency_mismatch', (string) DB::table('pms_legacy_import_errors')->where('legacy_id', '842')->value('error'));
        $this->assertSame(1500.0, (float) DB::table('pms_folios')->where('reservation_id', $this->res('841')->id)->sum('balance'));
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('reservation_id', $this->res('842')->id)->sum('balance'));
    }

    /**
     * Fidelio kod genişliği belgede yok (docs/fidelio yalnız kolon adları); RS PMS kanal / VIP / pazar / kaynak kodu 3 karakter. Uzun kod
     * kırpılmaz: rezervasyon gelir (kanal ve VIP isteğe bağlı), alan boş kalır, eksik kod satırı ve ham kayıt Fidelio kodunu tam tutar.
     * "Tanımı aç" / "Hepsini aç" uzun kodu açmaz (kırpıp yanlış koda bağlamaz); satır sınırı ve eslesme.json satırını söyler.
     */
    public function test_fidelio_code_longer_than_the_rs_pms_code_is_kept_whole_and_not_opened(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->import($this->rows('841', 'YMF', '27IND', 'IND', 'DIR', 'TRL', ['CHANNELCODE' => 'BOOKINGCOM', 'VIPCODE' => 'PLATIN']));
        $res = $this->res('841');
        $this->assertNotNull($res, 'kanal ve VIP isteğe bağlı: rezervasyon gelir');
        $this->assertNull($res->channel_code_id);
        $this->assertSame('BOOKINGCOM', LegacyRawRecords::get($this->property, 'reservations', '841')['common']['CHANNELCODE'] ?? null, 'ham kayıt tam');

        if (DB::getDriverName() === 'sqlite') {   // SQLite kolon uzunluğu saklamaz: MariaDB'deki genişlikler (MariaDB'de gerçeği okunur)
            ColumnLengths::fake(['pms_vip_levels' => ['code' => 3, 'name' => 100], 'pms_channel_codes' => ['code' => 3, 'name' => 100]]);
        }
        try {
            $this->assertLongCodesWaitForAMapping($admin);
        } finally {
            ColumnLengths::fake(null);
        }
    }

    private function assertLongCodesWaitForAMapping(User $admin): void
    {
        $pending = LegacyMissingCodes::pending($this->property)->keyBy(fn ($m) => $m->kind.':'.$m->code);
        $this->assertSame(['channel_codes:BOOKINGCOM', 'vip_levels:PLATIN'], $pending->keys()->sort()->values()->all(), 'eksik kod satırı kırpılmadan');
        $this->assertSame([true, false, 3], [$pending['vip_levels:PLATIN']->too_long, $pending['vip_levels:PLATIN']->openable, $pending['vip_levels:PLATIN']->max_length]);
        $this->assertTrue($pending['channel_codes:BOOKINGCOM']->too_long);

        $this->actingAs($admin)->post(route('setup.migration.missing.open-all'))->assertRedirect();
        $this->assertSame(0, DB::table('pms_vip_levels')->where('property_id', $this->property)->whereIn('code', ['PLA', 'PLATIN'])->count(), 'kırpıp açmaz');
        $html = $this->actingAs($admin)->get(route('setup.migration'))->assertOk()->assertSee('data-missing-too-long="3"', false)->getContent();
        $this->assertStringContainsString(e(__('pms.migration.missing.too_long', ['code' => 'BOOKINGCOM', 'max' => 3])), $html);
        $this->assertStringContainsString('"channel_codes": { "BOOKINGCOM": "', $html);
    }
}
