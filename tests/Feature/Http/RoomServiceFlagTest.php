<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 7: oda servis işareti MUR / DND (Suite8) — kat durumundan bağımsız, geçmişli, kendiliğinden kalkar, ekranlarda görünür. */
class RoomServiceFlagTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; 1102 içeride, 1106 / 1107 bugün çıktı
        $this->user = User::create(['username' => 'HKS1', 'name' => 'HK Supervisor', 'email' => 'hks@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'HKS')->value('id')]);
    }

    private function room(string $no): object
    {
        return DB::table('pms_rooms')->where('number', $no)->first();
    }

    private function flag(string $no, string $flag): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->post('/housekeeping/service-flags', ['rooms' => [$this->room($no)->id], 'service_flag' => $flag]);
    }

    /** @return list<string> */
    private function history(string $no): array
    {
        return DB::table('pms_room_service_flag_logs')->where('room_id', $this->room($no)->id)->orderBy('id')->get()
            ->map(fn ($l) => $l->flag.':'.$l->state.':'.$l->reason.':'.$l->source)->all();
    }

    public function test_permission_is_granted_to_housekeeping_and_front_office_roles(): void
    {
        $roles = DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', 'housekeeping.service_flags')->pluck('r.code')->all();
        foreach (['HKS', 'HKT', 'HKA', 'FOM', 'FOS', 'FOA', 'admin'] as $role) {
            $this->assertContains($role, $roles);
        }
        $this->assertNotContains('REA', $roles);
    }

    public function test_mur_is_independent_of_room_status_and_shown_everywhere(): void
    {
        DB::table('pms_rooms')->where('number', '1102')->update(['hk_status' => 'clean']);   // girişte Dirty olmuştu (otelin ayarı); MUR kat durumuna dokunmaz
        $this->flag('1102', 'mur')->assertSessionHas('status', '1 rooms updated.');
        $r = $this->room('1102');
        $this->assertSame(['mur', 'user', $this->user->id, 'clean'], [$r->service_flag, $r->service_flag_source, (int) $r->service_flag_by, $r->hk_status]);
        $this->assertNotNull($r->service_flag_at);
        $this->assertSame(['mur:on:manual:user'], $this->history('1102'));
        $this->assertSame('service_flag', DB::table('pms_audit_logs')->where('auditable_type', 'room')->where('auditable_id', $r->id)->value('action'));

        // Kat hizmetleri: rozet, sayaç (Alt+9), süzgeç
        $html = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        $this->assertStringContainsString('data-service-flag="mur"', $html);
        $this->assertMatchesRegularExpression('/data-count="make_up_room">1</', $html);
        $this->assertStringContainsString('data-hotkey="alt+9"', $html);
        $this->assertStringContainsString('data-hotkey="alt+m"', $html);
        // QA low: yan paneldeki MUR / DND / kaldır düğmeleri kesilmez — metin satır kaydırır, kısayol görünür kalır
        $this->assertSame(3, preg_match_all('/<button[^>]*data-flag-btn[^>]*>.*?whitespace-normal.*?class="kbd ml-auto">Alt\+[MDK]<\/span><\/button>/s', $html));
        $this->assertMatchesRegularExpression('/data-bar="mur">1</', $html);
        $mur = $this->actingAs($this->user)->get('/housekeeping?f=mur')->getContent();
        $this->assertSame(1, substr_count($mur, 'data-room="'));
        $this->assertSame(1, substr_count($this->actingAs($this->user)->get('/housekeeping/mobile?f=mur')->getContent(), 'data-mobile-room="'));

        // Oda planı ve House Status
        $this->actingAs($this->user)->get('/house-status')->assertOk()->assertSee('data-row="make_up_room"', false);
        $admin = User::create(['username' => 'ADM', 'name' => 'Admin', 'email' => 'adm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin)->get('/room-rack')->assertOk()->assertSee('data-service-flag="mur"', false);
    }

    public function test_dnd_and_mur_exclude_each_other_and_repeats_are_idempotent(): void
    {
        $this->flag('1102', 'mur');
        $this->flag('1102', 'dnd')->assertSessionHas('status', '1 rooms updated.');
        $this->assertSame('dnd', $this->room('1102')->service_flag);
        $this->flag('1102', 'dnd')->assertSessionHas('status', '0 rooms updated.');   // tekrar: değişiklik yok

        // QA (e): mobil kat hizmetlerinde DND sekmesi; QA (d): rozet oda geçmişine götürür, MUR / DND geçmişi orada
        $mobile = $this->actingAs($this->user)->get('/housekeeping/mobile?f=dnd')->assertOk()->getContent();
        $this->assertSame(1, substr_count($mobile, 'data-mobile-room="'));
        $this->assertStringContainsString('f=dnd', $mobile);
        $this->assertStringContainsString(route('rooms.history', ['room' => '1102']).'#service-flags', $this->actingAs($this->user)->get('/housekeeping')->getContent());
        $hist = $this->actingAs($this->user)->get('/room-history?room=1102')->assertOk()->getContent();
        $this->assertStringContainsString('data-section="service-flags"', $hist);
        $this->assertSame(3, substr_count($hist, 'data-flag-log="'));   // mur kondu, mur kaldırıldı (yerine dnd), dnd kondu
        $this->assertStringContainsString('data-flag-log="mur:off"', $hist);
        $this->flag('1102', 'mur');
        $this->flag('1102', 'off');
        $this->assertNull($this->room('1102')->service_flag);
        $this->assertSame(['mur:on:manual:user', 'mur:off:replaced:user', 'dnd:on:manual:user', 'dnd:off:replaced:user', 'mur:on:manual:user', 'mur:off:manual:user'],
            $this->history('1102'));
    }

    public function test_clean_or_inspected_clears_mur_but_not_dnd(): void
    {
        $this->flag('1102', 'mur');
        // Oda zaten temiz görünse de kat görevlisi CL verince MUR kalkar
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'CL'])->assertSessionHas('status', '1 rooms updated.');
        $this->assertNull($this->room('1102')->service_flag);
        $this->assertSame(['mur:on:manual:user', 'mur:off:clean:system'], $this->history('1102'));

        $this->flag('1106', 'mur');
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1106')->id], 'code' => 'DI']);
        $this->assertSame('mur', $this->room('1106')->service_flag);   // kirli yapmak MUR'u kaldırmaz
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1106')->id], 'code' => 'INS']);
        $this->assertNull($this->room('1106')->service_flag);

        $this->flag('1102', 'dnd');
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'INS']);
        $this->assertSame('dnd', $this->room('1102')->service_flag);
    }

    public function test_check_out_and_room_move_clear_flags(): void
    {
        $this->flag('1102', 'dnd');
        $reservation = Reservation::query()->where('room_id', $this->room('1102')->id)->where('status', 'in_house')->firstOrFail();
        $folio = Folio::query()->where('reservation_id', $reservation->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->payment($folio, TransactionCode::query()->where('property_id', $this->property)->where('code', '910')->firstOrFail(), (float) $folio->fresh()->balance, 'Visa');
        app(ReservationService::class)->checkOut($reservation->fresh(), $this->user->id);
        $this->assertSame([null, 'dirty'], [$this->room('1102')->service_flag, $this->room('1102')->hk_status]);
        $this->assertSame('dnd:off:check_out:system', last($this->history('1102')));

        // Oda değişimi: eski oda MUR'dan kurtulur
        $this->flag('1103', 'mur');
        $moving = Reservation::query()->where('room_id', $this->room('1103')->id)->where('status', 'in_house')->firstOrFail();
        app(ReservationService::class)->assignRoom($moving, Room::query()->where('number', '1109')->firstOrFail(), $this->user->id, changeType: true);   // 1109 YMT: HATA-140 onaylı tip değişikliği
        $this->assertNull($this->room('1103')->service_flag);
        $this->assertSame('mur:off:room_move:system', last($this->history('1103')));
    }

    public function test_permission_is_required(): void
    {
        $role = (int) DB::table('pms_roles')->where('code', 'HKS')->value('id');
        DB::table('pms_role_permissions')->where('role_id', $role)
            ->where('permission_id', DB::table('pms_permissions')->where('code', 'housekeeping.service_flags')->value('id'))->delete();
        $this->flag('1102', 'mur')->assertForbidden();
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'DND'])->assertSessionHas('error');
        $this->assertNull($this->room('1102')->service_flag);
        $this->actingAs($this->user)->get('/housekeeping')->assertOk()->assertDontSee('data-hotkey="alt+m"', false);
    }
}
