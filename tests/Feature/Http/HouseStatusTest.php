<?php

namespace Tests\Feature\Http;

use App\Domain\Housekeeping\Services\HouseStatusService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class HouseStatusTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
    }

    private function user(string $role): User
    {
        $user = User::create(['username' => 'U'.$role, 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    public function test_figures_follow_reservations_and_rooms(): void
    {
        $s = app(HouseStatusService::class)->compute($this->property);
        $inHouse = Reservation::where('status', 'in_house')->where('is_day_use', false);

        $this->assertSame(155, $s['total']['total']);
        $this->assertSame((clone $inHouse)->count(), $s['movement']['current_occupancy']['rooms']);
        $this->assertSame((int) (clone $inHouse)->sum('adults'), $s['movement']['current_occupancy']['pax']);
        $this->assertSame(Reservation::where('status', 'in_house')->where('departure_date', '<=', '2026-12-01')->count(), $s['movement']['expected_departures']['rooms']);
        $this->assertSame(Reservation::whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '2026-12-01')->count(), $s['movement']['expected_arrivals']['rooms']);
        $this->assertSame(155, $s['housekeeping']['clean']['total'] + $s['housekeeping']['dirty']['total']);
        $this->assertSame($s['movement']['current_occupancy']['rooms'], $s['housekeeping']['total']['occupied']);
        $this->assertSame($s['end_of_day']['in_house_tonight']['rooms'], $s['end_of_day']['individuals']['rooms']);
        $this->assertSame($s['total']['to_sell'] - $s['end_of_day']['in_house_tonight']['rooms'], $s['end_of_day']['available_tonight']);
        $this->assertGreaterThan(0, $s['end_of_day']['adr_gross']);

        $withChildren = app(HouseStatusService::class)->compute($this->property, true);
        $this->assertSame($s['movement']['current_occupancy']['pax'] + $s['movement']['current_occupancy']['children'], $withChildren['movement']['current_occupancy']['pax']);
    }

    /**
     * Düşük v — Varsayılan (Suite8): "aynı gün rezervasyon" iş gününe bağlı (önceki kapanışın bitişinden şimdiye). Gece yarısından sonra, kapanıştan
     * önce yapılan kayıt sayıda kalır; önceki iş gününde (kapanıştan önce) yapılan sayılmaz.
     */
    public function test_same_day_reservations_follow_the_business_day(): void
    {
        $arrivals = Reservation::whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '2026-12-01')->where('is_day_use', false)->orderBy('id')->take(3)->get();
        $this->assertCount(3, $arrivals);
        Reservation::whereNotIn('id', $arrivals->pluck('id'))->update(['created_at' => '2026-11-01 10:00:00']);
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-11-30', 'status' => 'completed',
            'started_at' => '2026-12-01 02:50:00', 'finished_at' => '2026-12-01 03:00:00', 'created_at' => now(), 'updated_at' => now()]);
        // 30.11 iş gününde (kapanıştan önce), 01.12 gündüz, 02.12 gece yarısından sonra (01.12 kapanışından önce)
        foreach (['2026-12-01 00:30:00', '2026-12-01 14:00:00', '2026-12-02 00:40:00'] as $i => $at) {
            Reservation::whereKey($arrivals[$i]->id)->update(['created_at' => $at]);
        }
        $this->travelTo('2026-12-02 00:45:00');
        $s = app(HouseStatusService::class)->compute($this->property);
        $this->assertSame(2, $s['movement']['same_day_reservations']['rooms']);   // eski kural (takvim günü 02.12) yalnız 1 sayıyordu

        // Kapanış kaydı yoksa iş gününün takvim günü başından
        DB::table('pms_night_audit_runs')->delete();
        $this->assertSame(3, app(HouseStatusService::class)->compute($this->property)['movement']['same_day_reservations']['rooms']);
    }

    public function test_out_of_order_reduces_rooms_to_sell(): void
    {
        $room = DB::table('pms_rooms')->where('number', '1120')->first();
        DB::table('pms_room_outages')->insert(['property_id' => $this->property, 'room_id' => $room->id, 'type' => 'ooo', 'date_from' => '2026-12-01', 'date_to' => '2026-12-05',
            'reason_code_id' => DB::table('pms_reason_codes')->where('category', 'room_status')->where('code', 'KLI')->value('id'), 'created_at' => now(), 'updated_at' => now()]);
        $s = app(HouseStatusService::class)->compute($this->property);
        $this->assertSame(154, $s['total']['to_sell']);
        $this->assertSame(1, $s['housekeeping']['out_of_order']['total']);
    }

    public function test_screen_and_permissions(): void
    {
        $html = $this->actingAs($this->user('admin'))->get('/house-status')->assertOk()->getContent();
        foreach (['House Status', 'Total to sell', 'Expected Arrivals', 'Arrival Rooms assigned', 'Clean Rooms', 'Rooms in Queue', 'Average Room Rate gross', 'In House Tonight', 'Add Children to Pax'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString(route('reservations.navigator', ['f' => 'upcoming']), $html);   // aşağı ok: listeye git
        $this->actingAs($this->user('HKS'))->get('/house-status')->assertOk();                          // kat hizmetleri de görür
        $this->actingAs($this->user('IFC'))->get('/house-status')->assertForbidden();
    }
}
