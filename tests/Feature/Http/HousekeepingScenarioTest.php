<?php

namespace Tests\Feature\Http;

use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Kat hizmetleri — QA: OOO/OOS dönemleri iş günü ilerleyince odanın hizmet durumuna yansır; müsaitlik ve yönetici raporu [başlangıç, bitiş) dönemini sayar. */
class HousekeepingScenarioTest extends DomainTestCase
{
    private User $user;

    private CarbonImmutable $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
    }

    private function freeRoom(): object
    {
        return DB::table('pms_rooms')->where('property_id', $this->property)->where('is_pseudo', false)->where('fo_status', 'vacant')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pms_reservations as r')->whereColumn('r.room_id', 'pms_rooms.id')->whereIn('r.status', ['confirmed', 'tentative', 'in_house']))
            ->orderBy('number')->first();
    }

    private function audit(): void
    {
        NightAuditAnswers::save($this->property, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'continue'), null);
        DB::table('pms_reservations')->where('property_id', $this->property)->whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '<=', $this->bd->toDateString())->update(['status' => 'cancelled']);
        DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'in_house')->where('departure_date', '<=', CarbonImmutable::parse(DB::table('pms_properties')->value('current_business_date'))->toDateString())
            ->update(['departure_date' => $this->bd->addDays(10)->toDateString()]);
        $this->travelTo(CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'))->addDay()->setTime(2, 0));   // gece yarısından sonra
        app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
    }

    /** Yarın başlayan OOO: gece kapanışından sonra oda OOO olur; dönem bitince gece kapanışı odayı hizmete döndürür. */
    public function test_future_outage_becomes_active_and_ends_with_night_audit(): void
    {
        $room = $this->freeRoom();
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id');
        app(HousekeepingService::class)->putOutOfOrder($this->property, $room->id, 'OOO', $this->bd->addDay()->toDateString(), $this->bd->addDays(2)->toDateString(), $reason, null, $this->user->id);
        $this->assertSame('in_service', DB::table('pms_rooms')->where('id', $room->id)->value('service_status'));

        $this->audit();   // iş günü = yarın: OOO başladı
        $this->assertSame('out_of_order', DB::table('pms_rooms')->where('id', $room->id)->value('service_status'), 'OOO başlangıç günü gelince oda OOO görünmeli');

        $this->audit();   // iş günü = +2: OOO bitti
        $this->assertSame('in_service', DB::table('pms_rooms')->where('id', $room->id)->value('service_status'), 'OOO bitiş günü oda hizmete dönmeli');
    }

    /** Yönetici raporu: [10, 12) OOO, 12'nci gün OOO sayılmamalı (dönem bitiş günü dahil değil). */
    public function test_manager_report_does_not_count_outage_end_day(): void
    {
        $room = $this->freeRoom();
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id');
        $from = $this->bd->addDays(10);
        app(HousekeepingService::class)->putOutOfOrder($this->property, $room->id, 'OOO', $from->toDateString(), $from->addDays(2)->toDateString(), $reason, null, $this->user->id);
        $rooms = (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $avail = function (CarbonImmutable $day) {
            $rows = app(ReportBuilder::class)->run('manager', \App\Domain\Core\Models\Property::findOrFail($this->property), ['from' => $day, 'to' => $day]);
            $row = collect($rows['rows'])->first(fn ($r) => $r['metric'] === __('pms.reports.metric.rooms_available'));

            return (int) $row['day'];
        };
        $this->assertSame($rooms - 1, $avail($from), 'OOO 1. gün');
        $this->assertSame($rooms - 1, $avail($from->addDay()), 'OOO 2. gün');
        $this->assertSame($rooms, $avail($from->addDays(2)), 'bitiş günü OOO değil');
    }

    /** Arıza tipi tek biçimde (ooo) yazılır; müsaitlik SQLite'ta da sayar; eski büyük harfli kayıtlar göçle düzelir (HATA-17). */
    public function test_outage_type_is_lowercase_and_counted_in_availability(): void
    {
        $room = $this->freeRoom();
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id');
        $id = app(HousekeepingService::class)->putOutOfOrder($this->property, $room->id, 'OOO', $this->bd->addDays(3)->toDateString(), $this->bd->addDays(4)->toDateString(), $reason, null, $this->user->id);
        $this->assertSame('ooo', DB::table('pms_room_outages')->where('id', $id)->value('type'));
        $this->assertSame(1, (int) DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $room->room_type_id)
            ->where('date', $this->bd->addDays(3)->toDateString())->value('out_of_order'));
        DB::table('pms_room_outages')->where('id', $id)->update(['type' => 'OOS']);
        (require base_path('database/migrations/2026_12_15_120000_normalize_outage_types.php'))->up();
        $this->assertSame('oos', DB::table('pms_room_outages')->where('id', $id)->value('type'));
    }

    /**
     * Suite8 "Room Status after N/A if occupied" (Ayarlar → Rezervasyon seçenekleri → Oda durumu): otelin değeri Dirty (24.12.2026; SORU-7'deki
     * "değiştirmez" kararı kullanıcı talimatıyla kalktı). "No Action" seçilirse gece kapanışı dolu odaların kat durumuna ve MUR / DND'ye dokunmaz.
     */
    public function test_night_audit_leaves_occupied_room_status_alone_when_no_action(): void
    {
        $this->assertSame('dirty', ReservationOptions::roomStatus($this->property, 'status_after_audit_occupied'));
        ReservationOptions::save($this->property, ['status_after_audit_occupied' => 'none'], null);
        $occupied = DB::table('pms_rooms')->where('property_id', $this->property)->where('fo_status', 'occupied')->orderBy('number')->get(['id', 'number']);
        $this->assertGreaterThan(0, $occupied->count());
        DB::table('pms_rooms')->whereIn('id', $occupied->pluck('id'))->update(['hk_status' => 'inspected']);
        app(\App\Domain\Housekeeping\Services\RoomServiceFlagService::class)->set($this->property, (int) $occupied->first()->id, 'mur', true, ['user_id' => $this->user->id]);
        $this->assertNull(ReservationOptions::roomStatus($this->property, 'status_after_audit_occupied'));

        $lastLog = (int) DB::table('pms_room_status_logs')->max('id');   // demo girişlerinin (check_in) satırları sayılmaz

        $this->audit();

        $this->assertSame(['inspected'], DB::table('pms_rooms')->whereIn('id', $occupied->pluck('id'))->pluck('hk_status')->unique()->values()->all());
        $this->assertSame('mur', DB::table('pms_rooms')->where('id', $occupied->first()->id)->value('service_flag'));
        $this->assertFalse(DB::table('pms_room_status_logs')->where('id', '>', $lastLog)->whereIn('room_id', $occupied->pluck('id'))->where('field', 'hk_status')->exists());
    }
}
