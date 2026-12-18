<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Turndown (Suite8): profilden gelen rezervasyon işareti, akşam listesi (masaüstü + telefon), yapıldı / istemedi işareti. Varsayılan: kapalı. */
class TurndownTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; 1102 içeride
        $this->user = User::create(['username' => 'HK', 'name' => 'HK', 'email' => 'hk@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'HKS')->value('id')]);   // Housekeeping Supervisor
    }

    private function inHouse(string $room): object
    {
        return DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('rm.number', $room)->where('r.status', 'in_house')->first(['r.*']);
    }

    public function test_reservation_flag_defaults_from_profile(): void
    {
        $template = $this->inHouse('1102');
        DB::table('pms_profiles')->where('id', $template->profile_id)->update(['wants_turndown' => true]);
        $base = ['property_id' => $this->property, 'profile_id' => $template->profile_id, 'room_type_id' => $template->room_type_id, 'rate_code_id' => $template->rate_code_id,
            'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'adults' => 1, 'reservation_type_id' => $template->reservation_type_id,
            'market_segment_id' => $template->market_segment_id, 'source_code_id' => $template->source_code_id, 'manual_amount' => 100];

        $service = app(ReservationService::class);
        $this->assertTrue($service->create($base)->wants_turndown);   // verilmedi → profilden
        $this->assertFalse($service->create($base + ['wants_turndown' => false])->wants_turndown);   // elle verilen kalır
        DB::table('pms_profiles')->where('id', $template->profile_id)->update(['wants_turndown' => false]);
        $this->assertFalse($service->create($base)->wants_turndown);
    }

    public function test_turndown_is_off_by_default(): void
    {
        $this->assertFalse(GlobalSettings::value($this->property, 'housekeeping', 'turndown_enabled'));
        $this->actingAs($this->user)->get('/housekeeping/turndown')->assertNotFound();
        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$this->inHouse('1102')->id, ['status' => 'done'])->assertNotFound();
        $this->actingAs($this->user)->get('/housekeeping')->assertOk()->assertDontSee('data-turndown-link', false);
        $this->actingAs($this->user)->get('/housekeeping/mobile')->assertOk()->assertDontSee('f=turndown', false);
    }

    public function test_evening_list_is_marked_done_or_refused_on_desktop_and_phone(): void
    {
        GlobalSettings::save($this->property, 'housekeeping', ['turndown_enabled' => true], null);
        $res = $this->inHouse('1102');
        DB::table('pms_reservations')->where('id', $res->id)->update(['wants_turndown' => true]);
        // Bugün çıkacak misafir (bu gece kalmıyor) listede yer almaz
        $leaving = DB::table('pms_reservations')->where('status', 'in_house')->where('id', '<>', $res->id)->first();
        DB::table('pms_reservations')->where('id', $leaving->id)->update(['wants_turndown' => true, 'departure_date' => '2026-12-01']);

        $html = $this->actingAs($this->user)->get('/housekeeping/turndown')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-turndown-room="'));
        $this->assertStringContainsString('data-turndown-room="1102" data-turndown-status="open"', $html);
        $this->actingAs($this->user)->get('/housekeeping')->assertSee('data-turndown-link', false);

        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$res->id, ['status' => 'done'])->assertSessionHas('status', 'Turndown saved.');
        $row = DB::table('pms_turndowns')->first();
        $this->assertSame(['done', '2026-12-01', $this->user->id], [$row->status, substr((string) $row->business_date, 0, 10), (int) $row->user_id]);
        $this->actingAs($this->user)->get('/housekeeping/turndown')->assertSee('data-turndown-status="done"', false);

        // Telefon ekranı: Turndown sekmesi, geri al → misafir istemedi
        $this->actingAs($this->user)->get('/housekeeping/mobile')->assertSee('f=turndown', false)->assertSee('Turndown (0/1)');
        $mobile = $this->actingAs($this->user)->get('/housekeeping/mobile?f=turndown')->assertOk()->getContent();
        $this->assertStringContainsString('data-turndown-room="1102" data-turndown-status="done"', $mobile);
        $this->assertStringNotContainsString('data-mobile-room=', $mobile);
        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$res->id, ['status' => 'clear']);
        $this->assertSame(0, DB::table('pms_turndowns')->count());
        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$res->id, ['status' => 'refused']);
        $this->assertSame('refused', DB::table('pms_turndowns')->value('status'));
        $this->actingAs($this->user)->get('/housekeeping/mobile?f=turndown')->assertSee('data-turndown-status="refused"', false);

        // Listede olmayan rezervasyon işaretlenemez; geçersiz durum reddedilir
        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$leaving->id, ['status' => 'done'])->assertSessionHas('error');
        $this->actingAs($this->user)->post('/housekeeping/turndown/'.$res->id, ['status' => 'maybe'])->assertSessionHasErrors('status');
        $this->assertSame(1, DB::table('pms_turndowns')->count());
    }

    public function test_card_and_profile_show_the_flag_only_when_enabled(): void
    {
        $admin = User::create(['username' => 'ADM', 'name' => 'ADM', 'email' => 'adm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $res = $this->inHouse('1102');
        $this->actingAs($admin)->get('/reservations/new')->assertOk()->assertDontSee('data-wants-turndown', false);
        $this->actingAs($admin)->get("/profiles/{$res->profile_id}/edit")->assertOk()->assertDontSee('data-wants-turndown', false);

        GlobalSettings::save($this->property, 'housekeeping', ['turndown_enabled' => true], null);
        $this->actingAs($admin)->get('/reservations/new')->assertOk()->assertSee('data-wants-turndown', false)->assertSee('(from profile)');
        $this->actingAs($admin)->get("/reservations/{$res->id}")->assertOk()->assertSee('data-wants-turndown', false)->assertDontSee('(from profile)');
        $this->actingAs($admin)->get("/profiles/{$res->profile_id}/edit")->assertOk()->assertSee('data-wants-turndown', false);
    }
}
