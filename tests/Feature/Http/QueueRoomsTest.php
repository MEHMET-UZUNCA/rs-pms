<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class QueueRoomsTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    /** Bugün gelecek, odası atanmış bir rezervasyon; oda kirli. */
    private function arrival(): Reservation
    {
        $r = Reservation::whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '2026-12-01')->whereNotNull('room_id')->first()
            ?? tap(Reservation::whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '2026-12-01')->firstOrFail(),
                fn ($r) => $r->update(['room_id' => DB::table('pms_rooms')->where('number', '1130')->value('id')]));
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'dirty', 'fo_status' => 'vacant']);

        return $r->fresh();
    }

    public function test_queue_flow_ready_badge_and_check_in(): void
    {
        $r = $this->arrival();
        $nav = $this->actingAs($this->user)->get('/reservations?f=upcoming')->getContent();
        $this->assertStringContainsString('data-url-queue="'.route('queue.add', $r).'"', $nav);

        $this->actingAs($this->user)->post("/reservations/{$r->id}/queue")->assertSessionHas('status');
        $this->assertNotNull($r->fresh()->queued_at);

        $html = $this->actingAs($this->user)->get('/queue-rooms')->assertOk()->getContent();
        $this->assertStringContainsString('Not ready', $html);
        $this->assertStringContainsString('Queue 1 · ready 0', $html);          // üst çubuk
        $this->assertStringNotContainsString('data-url-checkin', $html);       // oda hazır değil

        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);   // kat hizmetleri odayı hazırladı
        $html = $this->actingAs($this->user)->get('/queue-rooms')->getContent();
        $this->assertStringContainsString('Queue 1 · ready 1', $html);
        $this->assertStringContainsString('data-url-checkin="'.route('reservations.check-in', $r->id).'"', $html);

        $this->actingAs($this->user)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status');
        $this->assertSame('in_house', $r->fresh()->status);
        $this->assertNull($r->fresh()->queued_at);                             // girişte kuyruktan çıkar
        $this->actingAs($this->user)->get('/queue-rooms')->assertSee('No guests waiting.')->assertDontSee('data-queue-badge', false);
    }

    public function test_only_todays_arrivals_and_remove(): void
    {
        $inHouse = Reservation::where('status', 'in_house')->firstOrFail();
        $this->actingAs($this->user)->post("/reservations/{$inHouse->id}/queue")->assertSessionHas('error');

        $r = $this->arrival();
        $this->actingAs($this->user)->post("/reservations/{$r->id}/queue");
        $this->actingAs($this->user)->delete("/reservations/{$r->id}/queue")->assertSessionHas('status');
        $this->assertNull($r->fresh()->queued_at);
    }

    public function test_badge_follows_reservation_option(): void
    {
        $r = $this->arrival();
        $this->actingAs($this->user)->post("/reservations/{$r->id}/queue");
        $this->actingAs($this->user)->get('/')->assertSee('data-queue-badge', false);
        ReservationOptions::save($this->property, ['queue_rooms' => false], null);
        $this->actingAs($this->user)->get('/')->assertDontSee('data-queue-badge', false);
    }

    /** Güvenlik: yalnız görüntüleme izni olan kişi kuyruğa alamaz / çıkaramaz; düğme de görünmez. */
    public function test_queue_needs_check_in_permission(): void
    {
        $r = $this->arrival();
        $role = DB::table('pms_roles')->insertGetId(['code' => 'VIEWQ', 'name' => 'Görüntüleme']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'reservations.view')->value('id')]);
        $viewer = User::create(['username' => 'VIEWQ', 'name' => 'Viewer', 'email' => 'viewq@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $viewer->id, 'property_id' => $this->property, 'role_id' => $role]);

        $this->actingAs($viewer)->post("/reservations/{$r->id}/queue")->assertForbidden();
        $this->assertNull($r->fresh()->queued_at);
        $nav = $this->actingAs($viewer)->get('/reservations?f=upcoming')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-url-queue=', $nav);
        $this->assertStringNotContainsString('data-action="queue"', $nav);

        $this->actingAs($this->user)->post("/reservations/{$r->id}/queue")->assertRedirect();
        $this->assertNotNull($r->fresh()->queued_at);
        $this->actingAs($viewer)->delete("/reservations/{$r->id}/queue")->assertForbidden();
        $this->assertStringNotContainsString('data-url-remove=', $this->actingAs($viewer)->get('/queue-rooms')->assertOk()->getContent());
    }

    /** Düşük q: muhasebe (ACC) kuyruğu görür ama kat hizmetleri ekranı bağlantısı yok (açamazdı: 403). */
    public function test_queue_hides_housekeeping_link_without_permission(): void
    {
        $acc = User::create(['username' => 'ACC1', 'name' => 'Muhasebe', 'email' => 'acc1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $acc->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($acc)->get('/queue-rooms')->assertOk()->assertDontSee('data-queue-hk-link', false)->assertDontSee(route('housekeeping.index', ['f' => 'vd']), false);
        $this->actingAs($acc)->get(route('housekeeping.index', ['f' => 'vd']))->assertForbidden();
        $this->actingAs($this->user)->get('/queue-rooms')->assertOk()->assertSee('data-queue-hk-link', false);
    }
}
