<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class RoomsManagementTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = $this->makeUser('admin');
    }

    private function makeUser(string $role): User
    {
        $user = User::create(['username' => 'U'.$role, 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    private function roomId(string $number): int
    {
        return (int) DB::table('pms_rooms')->where('number', $number)->value('id');
    }

    private function reason(): int
    {
        return (int) DB::table('pms_reason_codes')->where('category', 'room_status')->where('code', 'KLI')->value('id');
    }

    public function test_out_of_order_tabs_add_and_release(): void
    {
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1120')], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+3',
            'reason_code_id' => $this->reason(), 'note' => 'AC broken'])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1121')], 'type' => 'OOS', 'date_from' => '+10', 'date_to' => '+12',
            'reason_code_id' => $this->reason()])->assertSessionHas('status');

        $current = $this->actingAs($this->user)->get('/out-of-order-rooms')->assertOk()->getContent();
        $this->assertStringContainsString('AC broken', $current);
        $this->assertStringContainsString('04.12.2026', $current);           // oda açılış tarihi (girişteki gibi)
        $this->assertStringNotContainsString(route('rooms.history', ['room' => '1121']), $current);   // planlanan, güncelde yok
        $this->actingAs($this->user)->get('/out-of-order-rooms?tab=planned')->assertSee('1121')->assertSee('OOS');
        $this->actingAs($this->user)->get('/out-of-order-rooms?type=oos')->assertDontSee('AC broken');

        $id = DB::table('pms_room_outages')->where('room_id', $this->roomId('1120'))->value('id');
        $this->actingAs($this->user)->post("/housekeeping/outages/{$id}/release")->assertSessionHas('status');
        $this->actingAs($this->user)->get('/out-of-order-rooms?tab=past')->assertSee('AC broken');
        $this->actingAs($this->user)->get('/out-of-order-rooms')->assertDontSee('AC broken');
    }

    public function test_outage_return_status_defaults_to_dirty_and_release_stamps_time(): void
    {
        $this->actingAs($this->user)->get('/out-of-order-rooms')->assertSee('data-return-status', false);
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1120')], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+3',
            'reason_code_id' => $this->reason()])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1121')], 'type' => 'OOS', 'date_from' => 't', 'date_to' => '+2',
            'reason_code_id' => $this->reason(), 'return_hk_status' => 'inspected'])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1122')], 'type' => 'OOS', 'date_from' => 't', 'date_to' => '+2',
            'reason_code_id' => $this->reason(), 'return_hk_status' => 'bogus'])->assertSessionHasErrors('return_hk_status');

        $o = DB::table('pms_room_outages')->where('room_id', $this->roomId('1120'))->first();
        $this->assertSame('dirty', $o->return_hk_status);   // Varsayılan (Suite8): Dirty
        $this->assertSame('inspected', DB::table('pms_room_outages')->where('room_id', $this->roomId('1121'))->value('return_hk_status'));

        DB::table('pms_rooms')->where('id', $this->roomId('1120'))->update(['hk_status' => 'clean', 'hk_status_changed_at' => now()->subDays(2)]);
        $this->actingAs($this->user)->post("/housekeeping/outages/{$o->id}/release")->assertSessionHas('status');
        $room = DB::table('pms_rooms')->find($this->roomId('1120'));
        $this->assertSame('dirty', $room->hk_status);
        $this->assertTrue(now()->subMinute()->lte($room->hk_status_changed_at));   // pano süresi ve denetim kontrolü için durum zamanı yenilenir
        $this->actingAs($this->user)->get('/out-of-order-rooms?tab=past')->assertSee('Dirty');
    }

    public function test_night_audit_applies_return_status_when_outage_ends_by_itself(): void
    {
        // HATA-104: süresi biten OOO / OOS elle kaldırılmasa da gece kapanışında dönüş durumunu uygular
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1120')], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+1',
            'reason_code_id' => $this->reason(), 'return_hk_status' => 'inspected'])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->roomId('1121')], 'type' => 'OOS', 'date_from' => 't', 'date_to' => '+3',
            'reason_code_id' => $this->reason(), 'return_hk_status' => 'clean'])->assertSessionHas('status');
        DB::table('pms_rooms')->whereIn('id', [$this->roomId('1120'), $this->roomId('1121')])->update(['hk_status' => 'dirty']);
        $this->assertSame('out_of_order', DB::table('pms_rooms')->where('id', $this->roomId('1120'))->value('service_status'));

        $codes = array_keys(\App\Domain\NightAudit\Support\NightAuditAnswers::get($this->property));
        \App\Domain\NightAudit\Support\NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);
        $runId = app(\App\Domain\NightAudit\Services\NightAuditService::class)->run($this->property, null, array_fill_keys($codes, 'test'));

        $room = DB::table('pms_rooms')->find($this->roomId('1120'));
        $this->assertSame(['inspected', 'in_service'], [$room->hk_status, $room->service_status]);
        $this->assertNotNull(DB::table('pms_room_outages')->where('room_id', $room->id)->value('released_at'));
        $this->assertSame('dirty', DB::table('pms_rooms')->where('id', $this->roomId('1121'))->value('hk_status'));   // OOS sürüyor
        $this->assertNull(DB::table('pms_room_outages')->where('room_id', $this->roomId('1121'))->value('released_at'));
        $this->assertSame(1, json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'advance_date')->value('result'), true)['outages_expired']);
        $this->assertSame(1, DB::table('pms_room_status_logs')->where('room_id', $room->id)->where('to_value', 'inspected')->count());
        // Düşük a: gece kapanışının değişikliği "manual" değil night_audit kaynağıyla, kullanıcısız (zamanlanmış / sistem)
        $logs = DB::table('pms_room_status_logs')->where('room_id', $room->id)->whereIn('to_value', ['inspected', 'in_service'])->get(['source', 'user_id']);
        $this->assertCount(2, $logs);
        $this->assertSame([['night_audit', null], ['night_audit', null]], $logs->map(fn ($l) => [$l->source, $l->user_id])->all());
    }

    private function audit(): int
    {
        $codes = array_keys(\App\Domain\NightAudit\Support\NightAuditAnswers::get($this->property));
        \App\Domain\NightAudit\Support\NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);

        return app(\App\Domain\NightAudit\Services\NightAuditService::class)->run($this->property, null, array_fill_keys($codes, 'test'));
    }

    /** @return array<string, ?string> */
    private function flags(): array
    {
        return DB::table('pms_rooms')->whereIn('number', ['1102', '1104'])->orderBy('number')->pluck('service_flag', 'number')->all();
    }

    public function test_night_audit_keeps_mur_dnd_by_default_suite8(): void
    {
        $svc = app(\App\Domain\Housekeeping\Services\RoomServiceFlagService::class);
        $svc->set($this->property, $this->roomId('1102'), 'mur', true);
        $svc->set($this->property, $this->roomId('1104'), 'dnd', true);
        $this->audit();
        $this->assertSame(['1102' => 'mur', '1104' => 'dnd'], $this->flags());   // SORU-23 Varsayılan (Suite8): işaretler kalır
    }

    public function test_night_audit_resets_mur_dnd_when_setting_is_on(): void
    {
        $this->actingAs($this->user)->get('/settings/general?tab=housekeeping')->assertOk()->assertSee('night_audit_reset_dnd_mur', false);
        \App\Support\GlobalSettings::save($this->property, 'housekeeping', ['night_audit_reset_dnd_mur' => true], null);
        $svc = app(\App\Domain\Housekeeping\Services\RoomServiceFlagService::class);
        $svc->set($this->property, $this->roomId('1102'), 'mur', true);
        $svc->set($this->property, $this->roomId('1104'), 'dnd', true);
        $runId = $this->audit();
        $this->assertSame(['1102' => null, '1104' => null], $this->flags());
        $this->assertSame(2, json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'advance_date')->value('result'), true)['service_flags_reset']);
        $this->assertSame(2, DB::table('pms_room_service_flag_logs')->where('reason', 'night_audit')->where('state', 'off')->count());
    }

    public function test_room_history_shows_guests_status_changes_and_outages(): void
    {
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->roomId('1102')], 'code' => 'INS'])->assertSessionHas('status');
        $html = $this->actingAs($this->user)->get('/room-history?room=1102')->assertOk()->getContent();
        $this->assertStringContainsString('Yılmaz, Ahmet', $html);              // 1102'de kalan misafir
        $this->assertStringContainsString('INSPECTED', $html);                  // durum değişikliği
        $this->assertStringContainsString('Room status changes', $html);
        $this->actingAs($this->user)->get('/room-history?room=9999')->assertOk()->assertSee('Room 9999 not found.');
        $this->actingAs($this->user)->get('/room-history')->assertOk()->assertSee('Enter a room number');
    }

    public function test_housekeeping_status_bar(): void
    {
        $html = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        foreach (['Rms to sell', 'Exp arr', 'Curr occ %', 'Inh ton.'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertMatchesRegularExpression('/data-bar="to_sell">155</', $html);
    }

    public function test_permissions_and_menu(): void
    {
        $this->actingAs($this->user)->get('/')->assertSee(route('rooms.out-of-order'), false)->assertSee(route('rooms.history'), false);
        $acc = $this->makeUser('ACC');   // muhasebe: kat hizmetleri yetkisi yok
        $this->actingAs($acc)->get('/out-of-order-rooms')->assertForbidden();
        $this->actingAs($acc)->get('/room-history?room=1102')->assertOk();   // rezervasyon görme yetkisi var
        $this->actingAs($this->makeUser('IFC'))->get('/room-history')->assertForbidden();
    }
}
