<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-123: bekleme listesi rezervasyonu (envanter düşmez, oda yok) ve müsaitlik denetimiyle kesinleştirme. */
class WaitlistTest extends DomainTestCase
{
    private User $user;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->type = $this->roomType('WLT', 1);
        $this->flatRate('BAR', 1500, '2026-12-01', '2026-12-31');
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function book(string $name, array $extra = [])
    {
        return $this->actingAs($this->user)->post('/reservations', $extra + [
            'last_name' => $name, 'first_name' => 'Test', 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->type, 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ]);
    }

    private function res(string $name): Reservation
    {
        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $name))->sole();
    }

    private function available(): int
    {
        return (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', '2026-12-10')->value('available');
    }

    public function test_waitlist_takes_no_inventory_and_confirms_when_space_opens(): void
    {
        $this->actingAs($this->user)->get('/reservations/new')->assertSee('data-waitlist', false);
        $this->book('Dolu')->assertSessionHasNoErrors();
        $this->assertSame(0, $this->available());
        $this->book('Bekleyen')->assertSessionHasErrors('reservation');          // tek oda dolu: kesin rezervasyon alınmaz
        $room = DB::table('pms_rooms')->where('room_type_id', $this->type)->value('id');
        $this->book('Bekleyen', ['waitlist' => '1', 'room_id' => $room])->assertSessionHasErrors('reservation');   // bekleme listesine oda verilmez
        $this->book('Bekleyen', ['waitlist' => '1'])->assertSessionHasNoErrors();
        $wait = $this->res('Bekleyen');
        $this->assertSame(['waitlist', 0], [$wait->status, $this->available()]);   // envanter düşmez

        // Yer yok: kesinleştirme reddedilir (yetkiliye "yine de" önerilir)
        $this->actingAs($this->user)->get('/reservations?status=waitlist')->assertSee('data-url-confirm-waitlist', false);
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('error')->assertSessionHas('overbook_retry');
        $this->assertSame('waitlist', $wait->fresh()->status);

        // Yer açılınca kesinleşir ve envanter düşer
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post('/reservations/'.$this->res('Dolu')->id.'/cancel', ['reason_code_id' => $reason])->assertSessionHas('status');
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('status');
        $this->assertSame(['confirmed', 0], [$wait->fresh()->status, $this->available()]);
        $this->assertTrue(DB::table('pms_reservation_status_logs')->where('reservation_id', $wait->id)->where('from_status', 'waitlist')->where('to_status', 'confirmed')->exists());
        $this->actingAs($this->user)->post("/reservations/{$wait->id}/confirm-waitlist")->assertSessionHas('error');   // artık bekleme listesinde değil
    }

    private function reason(string $code): int
    {
        return (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'waitlist')->where('code', $code)->value('id');
    }

    /** Suite8 Waitlist: öncelik ve neden kartta girilir, listede sıralar; boş oda sayısı görünür, listeden kesinleşir. */
    public function test_waitlist_screen_orders_by_priority_shows_free_rooms_and_confirms(): void
    {
        $this->assertGreaterThan(0, $this->reason('FULL'));   // başlangıç nedenleri
        $this->book('Dolu')->assertSessionHasNoErrors();
        $this->book('Onceliksiz', ['waitlist' => '1'])->assertSessionHasNoErrors();
        $this->book('Ucuncu', ['waitlist' => '1', 'waitlist_priority' => 3])->assertSessionHasNoErrors();
        $this->book('Birinci', ['waitlist' => '1', 'waitlist_priority' => 1, 'waitlist_reason_code_id' => $this->reason('FULL')])->assertSessionHasNoErrors();
        $this->book('Erken', ['waitlist' => '1', 'waitlist_priority' => 9, 'arrival_date' => '09.12.2026'])->assertSessionHasNoErrors();
        $first = $this->res('Birinci');
        $this->assertSame([1, $this->reason('FULL')], [(int) $first->waitlist_priority, (int) $first->waitlist_reason_code_id]);

        $page = $this->get('/waitlist')->assertOk()->assertSeeInOrder(['Erken, ', 'Birinci, ', 'Ucuncu, ', 'Onceliksiz, '], false);
        $page->assertDontSee('Dolu, ', false);
        $this->assertSame([0, 0, 0, 0], $page->viewData('rows')->pluck('free')->all());
        $this->assertSame([$first->id], $this->get('/waitlist?reason='.$this->reason('FULL'))->viewData('rows')->pluck('id')->all());
        $this->assertCount(3, $this->get('/waitlist?from=10.12.2026&to=10.12.2026')->viewData('rows'));
        $this->get(route('reservations.edit', $first->id))->assertOk()->assertSee('data-waitlist-fields', false);

        // Listede öncelik / neden değişir ve değişiklik kaydına girer
        $last = $this->res('Onceliksiz');
        $this->put("/waitlist/{$last->id}", ['waitlist_priority' => 2, 'waitlist_reason_code_id' => $this->reason('RATE')])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(2, (int) $last->fresh()->waitlist_priority);
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $last->id)->where('action', 'updated')->orderByDesc('id')->value('new_values');
        $this->assertStringContainsString('waitlist_priority', $log);
        $this->put("/waitlist/{$last->id}", ['waitlist_priority' => 10])->assertSessionHasErrors('waitlist_priority');
        $this->put("/waitlist/{$last->id}", ['waitlist_reason_code_id' => $this->id('pms_reason_codes', 'NOAV')])->assertSessionHasErrors('waitlist_reason_code_id');   // başka türün nedeni

        // Yer açılınca boş oda görünür ve listeden kesinleşir
        $this->post('/reservations/'.$this->res('Dolu')->id.'/cancel', ['reason_code_id' => DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id')]);
        $this->assertSame(1, $this->get('/waitlist?from=10.12.2026')->viewData('rows')->first()->free);
        $this->post("/reservations/{$first->id}/confirm-waitlist")->assertSessionHas('status');
        $this->assertCount(3, $this->get('/waitlist')->viewData('rows'));
        $this->put("/waitlist/{$first->id}", ['waitlist_priority' => 5])->assertSessionHas('error');   // artık listede değil
        $this->assertSame(1, (int) $first->fresh()->waitlist_priority);
    }

    public function test_priority_is_kept_only_for_waitlist_and_quick_reservation_offers_it_when_full(): void
    {
        $this->book('Kesin', ['waitlist_priority' => 1, 'waitlist_reason_code_id' => $this->reason('FULL')])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$this->res('Kesin')->waitlist_priority, $this->res('Kesin')->waitlist_reason_code_id]);
        $this->get('/quick-reservation?arrival=10.12.2026&nights=2&adults=2&rate='.$this->id('pms_rate_codes', 'BAR'))->assertOk()->assertSee('data-quick-waitlist="WLT"', false);
        $this->get('/quick-reservation?arrival=20.12.2026&nights=2&adults=2&rate='.$this->id('pms_rate_codes', 'BAR'))->assertOk()->assertDontSee('data-quick-waitlist="WLT"', false);
        $this->assertMatchesRegularExpression('/name="waitlist" value="1"\s+checked/', $this->get('/reservations/new?waitlist=1')->assertOk()->getContent());

        $viewer = User::create(['username' => 'IZLEYEN', 'name' => 'I', 'email' => 'i@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $role = DB::table('pms_roles')->insertGetId(['code' => 'ZZV', 'name' => 'Yalnız görme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'reservations.view')->value('id')]);
        DB::table('pms_user_properties')->insert(['user_id' => $viewer->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->book('Bekleyen', ['waitlist' => '1'])->assertSessionHasNoErrors();
        $id = $this->res('Bekleyen')->id;
        $this->actingAs($viewer)->get('/waitlist')->assertOk()->assertDontSee('/waitlist/'.$id, false)->assertDontSee('confirm-waitlist', false);
        $this->actingAs($viewer)->put("/waitlist/{$id}", ['waitlist_priority' => 1])->assertForbidden();
    }

    /** Yarıda kalan göç yeniden çalışır; otelin adını değiştirdiği neden korunur. */
    public function test_reason_migration_can_run_again(): void
    {
        DB::table('pms_reason_codes')->where('id', $this->reason('FULL'))->update(['name' => 'Otelin adı']);
        $count = DB::table('pms_reason_codes')->where('category', 'waitlist')->count();
        (require database_path('migrations/2026_12_31_110000_waitlist_reasons.php'))->up();
        $this->assertSame([$count, 'Otelin adı'], [DB::table('pms_reason_codes')->where('category', 'waitlist')->count(), DB::table('pms_reason_codes')->where('id', $this->reason('FULL'))->value('name')]);
    }
}
