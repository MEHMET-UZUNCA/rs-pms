<?php

namespace Tests\Feature\Migration;

use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** QA (tester): parallel period end-to-end — a reservation's whole life in Fidelio, followed run by run in RS PMS. */
class ParallelPeriodScenarioTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

    private int $rate;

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
        $this->type = $this->roomType('DBL', 8);
        $this->rate = $this->rateCode();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->reservation($this->type, $this->rate, $this->bd, 1);   // creates GTD / IND / DIR codes used by the rows
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    /** Full Fidelio RESERVATIONINFO rows (one per night). */
    private function rows(string $id, string $arr, string $dep, int $calc, ?string $room = null, array $extra = []): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arr; $n < $dep; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arr,
                'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => $room ?? '', 'ROOMTYPE' => 'DBL', 'RATEROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                'RATECODE' => 'BAR', 'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY',
                'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => $calc,
                'GUESTNAME' => 'KAYA AYSE'], $extra);
        }

        return $out;
    }

    private function sync(): array
    {
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));

        return $stats;
    }

    private function res(string $legacy): ?Reservation
    {
        return Reservation::query()->where('legacy_id', $legacy)->where('property_id', $this->property)->first();
    }

    private function room(string $number): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $number)->value('id');
    }

    private function changes(string $legacy): array
    {
        return DB::table('pms_migration_changes')->where('legacy_id', $legacy)->orderBy('id')->get()->map(fn ($c) => "{$c->field}:{$c->result}")->all();
    }

    /** 1. A reservation's whole life in Fidelio: new → date change → room → check-in → room move → check-out. */
    public function test_full_life_cycle_from_fidelio(): void
    {
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => $this->d(-30), 'date_to' => $this->d(60),
            'weekdays' => 127, 'price_default' => 4500, 'price_2' => 4500, 'created_at' => now(), 'updated_at' => now()]);
        // New (arrives today, 2 nights)
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(2), 0);
        $this->sync();
        $r = $this->res('8001');
        $this->assertNotNull($r, 'new Fidelio reservation was not imported: '.json_encode($this->changes('8001')));
        $this->assertSame(['confirmed', $this->d(0), $this->d(2)], [$r->status, $r->arrival_date->toDateString(), $r->departure_date->toDateString()]);

        // Date change in Fidelio (3 nights) and room assigned
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(3), 0, 'DBL3');
        $this->sync();
        $r->refresh();
        $this->assertSame([$this->d(3), $this->room('DBL3')], [$r->departure_date->toDateString(), (int) $r->room_id], 'date / room change: '.json_encode($this->changes('8001')));

        // Check-in in Fidelio
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(3), 3, 'DBL3');
        $this->sync();
        $this->assertSame('in_house', $r->fresh()->status);

        // Room move in Fidelio (tonight's row and later rows)
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(3), 3, 'DBL6');
        $this->sync();
        $this->assertSame($this->room('DBL6'), (int) $r->fresh()->room_id);
        $this->assertSame('occupied', DB::table('pms_rooms')->where('id', $this->room('DBL6'))->value('fo_status'));
        $this->assertNotSame('occupied', DB::table('pms_rooms')->where('id', $this->room('DBL3'))->value('fo_status'));

        // Extension of the in-house guest in Fidelio (+1 night)
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(4), 3, 'DBL6');
        $this->sync();
        $this->assertSame($this->d(4), $r->fresh()->departure_date->toDateString(), json_encode(DB::table("pms_migration_changes")->where("legacy_id", "8001")->get(["field","old_value","new_value","result","note"])));

        // Early check-out in Fidelio
        $this->source->live = $this->rows('8001', $this->d(0), $this->d(4), 6, 'DBL6');
        $this->sync();
        $this->assertSame('checked_out', $r->fresh()->status);
        $this->assertNotSame('occupied', DB::table('pms_rooms')->where('id', $this->room('DBL6'))->value('fo_status'));

        $log = $this->changes('8001');
        foreach (['created:applied', 'status:applied', 'room:applied', 'departure:applied'] as $must) {
            $this->assertContains($must, $log, 'change log: '.json_encode($log));
        }
        $this->assertSame([], array_values(array_filter($log, fn ($l) => str_ends_with($l, ':failed'))), 'change log has failures: '.json_encode($log));

        // An unchanged second run writes nothing new
        $n = DB::table('pms_migration_changes')->count();
        $this->sync();
        $this->assertSame($n, DB::table('pms_migration_changes')->count());
    }

    /** 1b. Extension in Fidelio when RS PMS has no price for the rate code: the sync must use Fidelio's amount, not fail. */
    public function test_extension_without_rs_price_uses_fidelio_amount(): void
    {
        $this->source->live = $this->rows('8011', $this->d(0), $this->d(2), 3, 'DBL2');
        $this->sync();
        $this->assertSame('in_house', $this->res('8011')?->status, json_encode($this->changes('8011')));
        $this->source->live = $this->rows('8011', $this->d(0), $this->d(3), 3, 'DBL2');
        $this->sync();
        $this->assertSame($this->d(3), $this->res('8011')->departure_date->toDateString(),
            'extension in Fidelio not applied: '.json_encode(DB::table('pms_migration_changes')->where('legacy_id', '8011')->where('result', 'failed')->pluck('note')));
    }

    /** 1c. Walk-in in Fidelio between two runs (new reservation already in house): room occupied, folio open, Simphony can post. */
    public function test_walk_in_from_fidelio_occupies_room_and_has_folio(): void
    {
        $this->source->live = $this->rows('8021', $this->d(0), $this->d(2), 3, 'DBL7');
        $this->sync();
        $r = $this->res('8021');
        $this->assertSame('in_house', $r?->status, json_encode($this->changes('8021')));
        $room = DB::table('pms_rooms')->where('id', $this->room('DBL7'))->first(['fo_status', 'current_reservation_id']);
        $this->assertSame(['occupied', $r->id], [$room->fo_status, (int) $room->current_reservation_id], 'walk-in room state: '.json_encode($room));
        $this->assertTrue(DB::table('pms_folios')->where('reservation_id', $r->id)->where('status', 'open')->exists(), 'imported in-house guest has no open folio');
    }

    /** 2. Cancel and date change of a future reservation; check-in into a room RS PMS sees dirty (sync skips the dirty rule). */
    public function test_cancel_future_and_check_in_into_dirty_room(): void
    {
        $this->source->live = array_merge($this->rows('8101', $this->d(5), $this->d(7), 0), $this->rows('8102', $this->d(0), $this->d(1), 0, 'DBL2'));
        $this->sync();
        DB::table('pms_rooms')->where('id', $this->room('DBL2'))->update(['hk_status' => 'dirty']);
        $this->source->live = array_merge($this->rows('8101', $this->d(5), $this->d(7), 12, null, ['RESERVATIONSTATUS' => 3]), $this->rows('8102', $this->d(0), $this->d(1), 3, 'DBL2'));
        $this->sync();
        $this->assertSame('cancelled', $this->res('8101')->status, json_encode($this->changes('8101')));
        $this->assertSame('in_house', $this->res('8102')->status, json_encode($this->changes('8102')));
    }

    /**
     * 3. Staff trial: manual check-in in RS PMS is kept while Fidelio still says "reserved" — but once Fidelio checks the guest out
     * (a NEW event, later than the manual one) the room must not stay blocked in RS PMS, otherwise the next Fidelio guest cannot check in.
     */
    public function test_manual_check_in_kept_but_later_fidelio_check_out_is_not_lost(): void
    {
        $this->source->live = $this->rows('8201', $this->d(0), $this->d(1), 0, 'DBL4');
        $this->sync();
        $service = app(ReservationService::class);
        $service->checkIn($this->res('8201'), $this->user->id);   // trial on RS PMS

        $this->sync();   // Fidelio still "reserved"
        $this->assertSame('in_house', $this->res('8201')->status);
        $this->assertContains('status:kept_manual', $this->changes('8201'));

        // Fidelio: guest arrives and leaves the same day (day use) and a new guest checks into DBL4
        $this->source->live = array_merge($this->rows('8201', $this->d(0), $this->d(1), 6, 'DBL4'), $this->rows('8202', $this->d(0), $this->d(2), 3, 'DBL4'));
        $this->sync();
        $this->assertSame('in_house', $this->res('8202')?->status, 'next Fidelio guest in DBL4 could not be checked in, RS PMS still holds the manual trial guest: '
            .json_encode(['8201' => [$this->res('8201')->status, $this->changes('8201')], '8202' => $this->changes('8202')]));
        $inRoom = DB::table('pms_reservations')->where('room_id', $this->room('DBL4'))->where('status', 'in_house')->pluck('legacy_id')->all();
        $this->assertSame(['8202'], $inRoom, 'RS PMS has these in-house reservations in DBL4 (Fidelio has only 8202): '.json_encode($inRoom)
            .'; 8201 log '.json_encode($this->changes('8201')));
        $this->assertSame($this->res('8202')->id, (int) DB::table('pms_rooms')->where('id', $this->room('DBL4'))->value('current_reservation_id'),
            'room DBL4 current_reservation_id does not point to the guest in the room (Simphony / PBX posting by room goes to the wrong guest)');
    }

    /** 4. Both sides change the room of a future reservation: RS PMS (staff) keeps its room; dates still follow Fidelio. */
    public function test_conflicting_room_and_dates(): void
    {
        $this->source->live = $this->rows('8301', $this->d(2), $this->d(4), 0, 'DBL1');
        $this->sync();
        $r = $this->res('8301');
        app(ReservationService::class)->assignRoom($r, Room::query()->findOrFail($this->room('DBL5')), $this->user->id);   // staff in RS
        $this->source->live = $this->rows('8301', $this->d(2), $this->d(5), 0, 'DBL7');   // Fidelio: other room + 1 night
        $this->sync();
        $r->refresh();
        $this->assertSame($this->room('DBL5'), (int) $r->room_id, 'staff room was overwritten: '.json_encode($this->changes('8301')));
        $this->assertContains('room:kept_manual', $this->changes('8301'));
        $this->assertSame($this->d(5), $r->departure_date->toDateString(), 'Fidelio date change not applied when the room was kept: '.json_encode($this->changes('8301')));
    }

    /** 5. Two properties with the same Fidelio id are independent; switches off → nothing happens. */
    public function test_properties_are_separate_and_switch_off_does_nothing(): void
    {
        $other = DB::table('pms_properties')->insertGetId(['code' => 'OTR', 'name' => 'Diğer Otel', 'country_code' => 'CY', 'base_currency' => 'TRY', 'current_business_date' => $this->bd]);
        $otherType = DB::table('pms_room_types')->insertGetId(['property_id' => $other, 'code' => 'DBL', 'name' => 'DBL', 'beds' => 2]);
        DB::table('pms_rooms')->insert(['property_id' => $other, 'room_type_id' => $otherType, 'number' => 'DBL1']);
        $o = $this->reservation($this->type, $this->rate, $this->d(0), 2);
        DB::table('pms_reservations')->where('id', $o)->update(['property_id' => $other, 'room_type_id' => $otherType, 'legacy_system' => 'fidelio', 'legacy_id' => '8401']);

        $this->source->live = $this->rows('8401', $this->d(0), $this->d(2), 12, null, ['RESERVATIONSTATUS' => 3]);   // cancelled in THIS property's Fidelio
        $this->sync();
        $this->assertSame('confirmed', DB::table('pms_reservations')->where('id', $o)->value('status'), 'other property reservation with same legacy id was touched');

        MigrationSettings::for($this->property)->update(['modules' => ['live_sync' => ['enabled' => false]]], null);
        $this->assertNull(app(LiveSyncService::class)->runDue($this->property));
        MigrationSettings::for($this->property)->update(['modules' => ['live_sync' => ['enabled' => true]], 'mode' => 'done'], null);
        $this->assertNull(app(LiveSyncService::class)->runDue($this->property));
        $this->assertNull(app(LiveSyncService::class)->runDue($other));   // other property: mode off
    }

    /** 6. After cutover (mode "done") nothing may come from the legacy PMS any more — also not via `pms:migration-live --now`. */
    public function test_after_cutover_command_with_now_does_not_sync(): void
    {
        $this->source->live = $this->rows('8501', $this->d(1), $this->d(3), 0);
        $this->sync();
        $this->assertSame('confirmed', $this->res('8501')->status);
        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);

        $this->source->live = $this->rows('8501', $this->d(1), $this->d(3), 12, null, ['RESERVATIONSTATUS' => 3]);   // stale / late Fidelio data
        $this->artisan('pms:migration-live --now');
        $this->assertSame('confirmed', $this->res('8501')->status,
            'after cutover `pms:migration-live --now` still synced from Fidelio and cancelled the reservation: '.json_encode($this->changes('8501')));
    }

    /**
     * Fidelio'daki çıkış tarihi iş günümüzden önce: kullanıcıya yasak, eşitleme uygular (kaynakta olmuş). Gelmemiş geceler ve müsaitlik
     * yeni tarihe uyar; kaynağın verisi geçersizse (çıkış ≤ geliş) sessiz kalmaz, fark olarak kaydedilir.
     */
    public function test_departure_before_business_date_is_applied_from_fidelio(): void
    {
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $this->type, 'date_from' => $this->d(-30), 'date_to' => $this->d(60),
            'weekdays' => 127, 'price_default' => 4500, 'price_2' => 4500, 'created_at' => now(), 'updated_at' => now()]);
        $this->source->live = $this->rows('8101', $this->d(0), $this->d(5), 3, 'DBL4');
        $this->sync();
        $r = $this->res('8101');
        $this->assertSame('in_house', $r->status);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => $this->d(3)]);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', $this->d(0))->update(['status' => 'posted']);
        try {
            app(ReservationService::class)->changeDates($r->fresh(), $this->d(0), $this->d(2));
            $this->fail('Kullanıcı yolu geçmiş çıkışı kabul etti');
        } catch (\App\Domain\Reservations\Exceptions\ReservationException) {
        }

        $this->source->live = $this->rows('8101', $this->d(0), $this->d(2), 3, 'DBL4');
        $this->sync();
        $r->refresh();
        $this->assertSame([$this->d(2), 2], [$r->departure_date->toDateString(), (int) $r->nights], json_encode($this->changes('8101')));
        $this->assertContains('departure:applied', $this->changes('8101'));
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->orderBy('stay_date')->pluck('stay_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $this->assertSame([$this->d(0), $this->d(1)], $nights);
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '>=', $this->d(2))->where('status', 'expected')->count());
        $sold = (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', $this->d(3))->value('sold_definite');
        $this->assertSame(0, $sold);
    }

    /** Hedef odada RS PMS'te elle atanmış başka rezervasyon: eşitleme reddi sessiz kalmaz; hata değil "waiting" (oda bekliyor) olarak görünür ve sayılır. */
    public function test_refused_room_change_from_fidelio_is_reported(): void
    {
        $this->source->live = $this->rows('8102', $this->d(0), $this->d(3), 3, 'DBL4');
        $this->sync();
        $other = Reservation::query()->findOrFail($this->reservation($this->type, $this->rate, $this->d(0), 3));
        app(ReservationService::class)->assignRoom($other, Room::query()->findOrFail($this->room('DBL5')));
        app(ReservationService::class)->checkIn($other->fresh());
        $this->source->live = $this->rows('8102', $this->d(0), $this->d(3), 3, 'DBL5');
        $this->sync();
        $this->assertSame($this->room('DBL4'), (int) $this->res('8102')->room_id);
        $this->assertContains('room:waiting', $this->changes('8102'), json_encode($this->changes('8102')));
        $this->assertNotContains('room:failed', $this->changes('8102'));
    }
}
