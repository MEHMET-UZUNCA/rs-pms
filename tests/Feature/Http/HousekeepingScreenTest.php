<?php

namespace Tests\Feature\Http;

use App\Domain\Reports\ReportCatalog;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class HousekeepingScreenTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; 1107 ve 1106 bugün çıktı (kirli)
        $this->user = User::create(['username' => 'HK', 'name' => 'HK', 'email' => 'hk@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'HKS')->value('id')]);   // Housekeeping Supervisor
    }

    private function room(string $no): object
    {
        return DB::table('pms_rooms')->where('number', $no)->first();
    }

    public function test_board_shows_fidelio_codes_counts_and_guests(): void
    {
        $html = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        $this->assertSame(155, substr_count($html, 'data-room="'));
        foreach (['INS · Inspected', 'CL · Clean', 'DI · Dirty', 'TU · Touch Up', 'title="Sleep Out"', 'title="Double Lock"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('Yılmaz, Ahmet', $html);   // 1102 içeride
        $this->assertMatchesRegularExpression('/data-count="vacant_dirty">2</', $html);   // 1106, 1107 (çıkış yaptı)
        $this->assertMatchesRegularExpression('/data-count="occupied_clean">0</', $html);   // otelin ayarı: girişte oda Dirty olur
        $this->assertMatchesRegularExpression('/data-count="occupied_dirty">6</', $html);

        $vd = $this->actingAs($this->user)->get('/housekeeping?f=vd')->getContent();
        $this->assertSame(2, substr_count($vd, 'data-room="'));
    }

    /** Durum düğmeleri arayüz dilinde (kurulum adıysa çeviri, otelin adı varsa o); işaret silme düğmesi "İşareti kaldır" / "Remove flag". */
    public function test_status_buttons_follow_the_interface_language_and_keep_hotel_names(): void
    {
        DB::table('pms_hk_status_codes')->where('property_id', $this->property)->where('code', 'DI')->update(['name' => 'Kirli oda (otel)']);
        $this->user->forceFill(['locale' => 'tr'])->save();
        $tr = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        $this->assertStringContainsString('data-status-button="CL">CL · Temiz</button>', $tr);
        $this->assertStringContainsString('data-status-button="TU">TU · Toparlanacak</button>', $tr);
        $this->assertStringContainsString('data-status-button="DI">DI · Kirli oda (otel)</button>', $tr, 'otelin adı kalır');
        $this->assertStringContainsString('data-clear-flag>İşareti kaldır</button>', $tr);
        $this->assertStringContainsString('title="Bagaj yok" data-flag-button="NL"', $tr, 'işaret adı da Türkçe');
        $this->assertStringContainsString('title="Çift kilit" data-flag-button="DBL"', $tr);
        DB::table('pms_hk_status_codes')->where('property_id', $this->property)->where('code', 'SO')->update(['name' => 'Dışarıda (otel)']);
        $this->assertStringContainsString('title="Dışarıda (otel)" data-flag-button="SO"', $this->actingAs($this->user)->get('/housekeeping')->getContent(), 'otelin adı kalır');
        $this->user->forceFill(['locale' => 'en'])->save();
        $en = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        $this->assertStringContainsString('data-status-button="TU">TU · Touch Up</button>', $en, 'İngilizcede Fidelio adı');
        $this->assertStringContainsString('data-clear-flag>Remove flag</button>', $en);
        $this->assertStringContainsString('title="No Luggage" data-flag-button="NL"', $en);
    }

    /** Suite8 4415 HSK Rooms per Search: ekrandaki arama (süzgeç, kat) aynı satırlarla, numarası ve parametre satırıyla yazdırılır. */
    public function test_search_result_prints_as_report_4415(): void
    {
        $board = $this->actingAs($this->user)->get('/housekeeping?f=vd')->assertOk()->assertSee('data-hk-print', false)->getContent();
        $this->assertStringContainsString(e(route('housekeeping.print', ['f' => 'vd'])), $board);
        $print = $this->actingAs($this->user)->get('/housekeeping/print?f=vd')->assertOk()
            ->assertSee('<span data-report-number>4415</span> · '.e(__('pms.reports.r.housekeeping_search')), false)
            ->assertSee(__('pms.reports.hk_filter').': '.__('pms.hkscreen.filters.vd'))->getContent();
        $rows = substr_count(explode('<tfoot>', explode('</thead>', $print)[1])[0], '<tr>');
        $this->assertSame(2, $rows, '1106, 1107');
        $this->assertStringContainsString('1106', $print);
        $this->assertSame('4415 '.__('pms.reports.r.housekeeping_search'), ReportCatalog::label('housekeeping_search'));
        $all = $this->actingAs($this->user)->get('/housekeeping/print')->assertOk()->getContent();
        $this->assertSame(155, substr_count(explode('<tfoot>', explode('</thead>', $all)[1])[0], '<tr>'));
    }

    public function test_status_and_flags_for_selected_rooms_are_logged(): void
    {
        $ids = [$this->room('1106')->id, $this->room('1107')->id];
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => $ids, 'code' => 'CL'])->assertSessionHas('status', '2 rooms updated.');
        $this->assertSame('clean', $this->room('1106')->hk_status);
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$ids[0]], 'code' => 'INS']);
        $this->assertSame('inspected', $this->room('1106')->hk_status);
        // Fidelio işaret kodu DND oda servis işaretine yazılır (Parti 7: MUR / DND kat durumundan ayrı); "kaldır" ikisini de kaldırır
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'DND']);
        $this->assertSame([null, 'dnd'], [$this->room('1102')->hk_flag, $this->room('1102')->service_flag]);
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'SO']);
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$this->room('1102')->id], 'code' => 'CLEAR']);
        $this->assertSame([null, null], [$this->room('1102')->hk_flag, $this->room('1102')->service_flag]);

        $this->assertSame(['dirty', 'clean'], [DB::table('pms_room_status_logs')->where('room_id', $ids[0])->where('field', 'hk_status')->where('source', 'manual')->orderBy('id')->value('from_value'),
            DB::table('pms_room_status_logs')->where('room_id', $ids[0])->where('field', 'hk_status')->where('source', 'manual')->orderBy('id')->value('to_value')]);
        $this->actingAs($this->user)->post('/housekeeping/status', ['code' => 'CL'])->assertSessionHasErrors('rooms');
    }

    public function test_out_of_order_rules_and_release(): void
    {
        $reason = DB::table('pms_reason_codes')->where('category', 'room_status')->where('code', 'KLI')->value('id');
        $free = $this->room('1111');
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$free->id], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+3', 'reason_code_id' => $reason, 'note' => 'Klima'])
            ->assertSessionHas('status');
        $this->assertSame('out_of_order', $this->room('1111')->service_status);
        $this->assertSame(['2026-12-01', '2026-12-04'], [DB::table('pms_room_outages')->value('date_from'), DB::table('pms_room_outages')->value('date_to')]);
        $this->actingAs($this->user)->get('/housekeeping?f=ooo')->assertSee('Klima')->assertSee('Isitma/Klima problemi')->assertSee('data-outage-reason', false)->assertSee('data-room="1111"', false);

        // İçeride misafiri olan odaya OOO girilemez
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$this->room('1102')->id], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+1', 'reason_code_id' => $reason])
            ->assertSessionHas('error');
        // Aynı odaya çakışan ikinci kayıt girilemez
        $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$free->id], 'type' => 'OOS', 'date_from' => '+1', 'date_to' => '+2', 'reason_code_id' => $reason])
            ->assertSessionHas('error');

        $this->actingAs($this->user)->post('/housekeeping/outages/'.DB::table('pms_room_outages')->value('id').'/release')->assertSessionHas('status', 'Room released.');
        $this->assertSame('in_service', $this->room('1111')->service_status);
        $this->assertSame('dirty', $this->room('1111')->hk_status);   // arıza sonrası kirli döner
    }

    /** Düşük r: OOO / OOS tarihleri gg.aa.yyyy ya da ISO kabul edilir, ISO saklanır; çözülemeyen değer 422. Önce ham değer 'date' kuralından
     *  geçip ("5 December 2026", "2026-12-05 10:00", "2026/12/02") veritabanına ham yazılıyordu. */
    public function test_out_of_order_dates_reject_unparseable_input(): void
    {
        $reason = DB::table('pms_reason_codes')->where('category', 'room_status')->where('code', 'KLI')->value('id');
        $free = $this->room('1111');
        $base = ['rooms' => [$free->id], 'type' => 'OOO', 'reason_code_id' => $reason, 'note' => 'Klima'];
        foreach ([['next monday', '+3'], ['t', '5 December 2026'], ['t', '2026-12-05 10:00'], ['2026/12/02', '+3'], ['31/31/2026', '+2'], ['32.12.2026', '+2']] as [$from, $to]) {
            $res = $this->actingAs($this->user)->post('/housekeeping/outages', $base + ['date_from' => $from, 'date_to' => $to]);
            $res->assertStatus(302)->assertSessionHasErrors($from === 't' ? 'date_to' : 'date_from');
        }
        $this->assertSame(0, DB::table('pms_room_outages')->count());
        $this->assertSame('in_service', $this->room('1111')->service_status);

        $this->actingAs($this->user)->postJson('/housekeeping/outages', $base + ['date_from' => 'next monday', 'date_to' => '+3'])->assertStatus(422);
        $this->actingAs($this->user)->post('/housekeeping/outages', $base + ['date_from' => '02.12.2026', 'date_to' => '2026-12-05'])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-02', '2026-12-05'], [DB::table('pms_room_outages')->value('date_from'), DB::table('pms_room_outages')->value('date_to')]);
    }

    /** HATA-143 — Varsayılan (Suite8): kuyruktaki rezervasyonun odası panoda, tablette ve Room Status raporunda işaretli; süzgeç; tablette önce. */
    public function test_queued_rooms_are_marked_filtered_and_first_on_tablet(): void
    {
        $res = \App\Domain\Reservations\Models\Reservation::whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '2026-12-01')->firstOrFail();
        $res->update(['room_id' => $this->room('1130')->id, 'queued_at' => now()->setTime(10, 15)]);
        DB::table('pms_rooms')->where('number', '1130')->update(['hk_status' => 'dirty', 'fo_status' => 'vacant']);

        $board = $this->actingAs($this->user)->get('/housekeeping')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<tr data-room="1130".*?data-queued#s', $board);
        $this->assertSame(1, preg_match_all('/data-queued(?:="data-queued")?/', $board));
        $this->assertStringContainsString('data-count="queued">1<', $board);
        // Kartı açamayan (HKS: reservations.edit yok) düz metin görür; yönetici rezervasyona bağlantı
        $this->assertMatchesRegularExpression('#<span [^>]*data-no-access[^>]*data-queued#', $board);
        $admin = User::create(['username' => 'ADM9', 'name' => 'ADM', 'email' => 'adm9@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->assertMatchesRegularExpression('#<a href="[^"]*/reservations/'.$res->id.'"[^>]*data-queued#', $this->actingAs($admin)->get('/housekeeping')->getContent());

        $filtered = $this->actingAs($this->user)->get('/housekeeping?f=q')->assertOk()->getContent();
        $this->assertSame(['1130'], array_values(array_unique(preg_match_all('/<tr data-room="(\d+)"/', $filtered, $m) ? $m[1] : [])));

        $hka = User::create(['username' => 'HKA1', 'name' => 'HKA', 'email' => 'hka1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $hka->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id')]);
        $tablet = $this->actingAs($hka)->get('/housekeeping/mobile')->assertOk()->getContent();
        preg_match_all('/data-mobile-room="(\d+)"/', $tablet, $m);
        $this->assertSame('1130', $m[1][0]);   // kirli listesinde ilk
        $this->assertStringContainsString('data-queued', $tablet);
        $this->assertStringNotContainsString('/reservations/'.$res->id, $tablet);
        $q = $this->actingAs($hka)->get('/housekeeping/mobile?f=q')->assertOk()->getContent();
        preg_match_all('/data-mobile-room="(\d+)"/', $q, $m);
        $this->assertSame(['1130'], $m[1]);

        $report = $this->actingAs($this->user)->get('/reports?r=room_status&show=1')->assertOk()->getContent();
        $this->assertStringContainsString(__('pms.hkscreen.queue').' 10:15', $report);

        // Girişte kuyruktan çıkar: işaret kalkar
        $res->update(['queued_at' => null]);
        $this->assertStringNotContainsString('data-queued', $this->actingAs($this->user)->get('/housekeeping')->getContent());
    }

    /** Düşük s — Varsayılan (Suite8): Inspected ayrı amir yetkisi (housekeeping.inspect). HKA 403, HKS verir. */
    public function test_only_inspect_permission_can_set_inspected(): void
    {
        $room = $this->room('1107');
        DB::table('pms_rooms')->where('id', $room->id)->update(['hk_status' => 'clean']);
        $hka = User::create(['username' => 'HKA2', 'name' => 'HKA', 'email' => 'hka2@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $hka->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id')]);
        $roles = fn (string $p) => DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', $p)->pluck('r.code')->sort()->values()->all();
        $this->assertSame(['HKS', 'HKT', 'IT1', 'SUP', 'admin'], $roles('housekeeping.inspect'));

        // Tablette INS düğmesi ve kontrol bağlantısı yok; Clean / Dirty var
        $tablet = $this->actingAs($hka)->get('/housekeeping/mobile?f=all')->assertOk()->getContent();
        $this->assertStringNotContainsString('value="INS"', $tablet);
        $this->assertStringNotContainsString('data-inspect-link', $tablet);
        $this->assertStringContainsString('value="CL"', $tablet);
        $this->actingAs($hka)->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'INS'])->assertForbidden();
        $this->actingAs($hka)->get('/housekeeping/inspect/1107')->assertForbidden();
        $this->actingAs($hka)->post('/housekeeping/inspect/1107')->assertForbidden();
        $this->assertSame('clean', $this->room('1107')->hk_status);
        $this->actingAs($hka)->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'DI'])->assertSessionHas('status');
        $this->assertSame('dirty', $this->room('1107')->hk_status);

        // HKS: düğme görünür, INS verir
        $this->assertStringContainsString('value="INS"', $this->actingAs($this->user)->get('/housekeeping/mobile?f=all')->getContent());
        $this->actingAs($this->user)->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'INS'])->assertSessionHas('status');
        $this->assertSame('inspected', $this->room('1107')->hk_status);
    }

    public function test_front_office_agent_sees_board_but_cannot_put_ooo(): void
    {
        $agent = User::create(['username' => 'FO', 'name' => 'FO', 'email' => 'fo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $agent->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($agent)->get('/housekeeping')->assertOk()->assertDontSee('Put out of order');
        $this->actingAs($agent)->post('/housekeeping/outages', ['rooms' => [1], 'type' => 'OOO'])->assertForbidden();
    }

    public function test_phone_screen_lists_dirty_rooms_changes_status_and_reports_issue(): void
    {
        $html = $this->actingAs($this->user)->get('/housekeeping/mobile')->assertOk()->getContent();
        $this->assertStringContainsString('data-mobile-room="1107"', $html);
        $this->assertStringContainsString('width=device-width', $html);
        $this->assertStringContainsString('data-mobile-room="1102"', $html);   // girişte Dirty olan dolu oda kirli listesinde (otelin ayarı)
        DB::table('pms_rooms')->where('number', '1102')->update(['hk_status' => 'clean']);
        $this->assertStringNotContainsString('data-mobile-room="1102"', $this->actingAs($this->user)->get('/housekeeping/mobile')->getContent());   // dolu ve temiz oda kirli listesinde yok
        $guest = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('r.status', 'in_house')->value('p.last_name');
        $this->assertStringNotContainsString((string) $guest, $this->actingAs($this->user)->get('/housekeeping/mobile?f=all')->getContent());   // misafir adı yok

        $this->actingAs($this->user)->from('/housekeeping/mobile')->post('/housekeeping/status', ['rooms' => [$this->room('1107')->id], 'code' => 'CL'])
            ->assertRedirect('/housekeeping/mobile');
        $this->assertSame('clean', $this->room('1107')->hk_status);
        $this->assertStringNotContainsString('data-mobile-room="1107"', $this->actingAs($this->user)->get('/housekeeping/mobile')->getContent());

        // HKS'in istek yetkisi var: arıza teknik servise iş olarak düşer, telefon ekranına dönülür
        $this->actingAs($this->user)->post('/requests', ['room' => '1107', 'kind' => 'request', 'department' => 'technical', 'priority' => 'normal',
            'due_time' => '18:00', 'message' => 'Klima damlatıyor', 'return' => 'mobile'])->assertRedirect(route('housekeeping.mobile'));
        $this->assertTrue(DB::table('pms_traces')->where('department', 'technical')->where('message', 'Klima damlatıyor')->exists());
    }

    public function test_tablet_roles_land_on_the_housekeeping_tablet_screen(): void
    {
        foreach (['HKA', 'HKT'] as $code) {
            $this->assertTrue(DB::table('pms_roles')->where('code', $code)->exists(), $code);
        }
        $attendant = User::create(['username' => 'KAT1', 'name' => 'Kat Görevlisi', 'email' => 'kat1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $attendant->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id')]);

        $this->actingAs($attendant)->get('/')->assertRedirect(route('housekeeping.mobile'));
        $page = $this->actingAs($attendant)->get('/housekeeping/mobile?f=all')->assertOk();
        $page->assertSee('data-room-cards', false)->assertSee(route('logout'), false);
        // Düşük p: kullanıcı menüsü — dil, masaüstü görünümü, şifre değiştir, çıkış; hepsi açılır
        $page->assertSee('data-hkm-user-menu', false)->assertSee(__('pms.hkm.desktop'))->assertSee(route('password.edit'), false)
            ->assertSee(route('locale', 'tr'), false)->assertSee(route('locale', 'en'), false)->assertSee(route('housekeeping.index'), false);
        $this->actingAs($attendant)->get('/housekeeping')->assertOk();
        $this->actingAs($attendant)->get(route('password.edit'))->assertOk();
        $this->actingAs($attendant)->from('/housekeeping/mobile')->post(route('locale', 'tr'))->assertRedirect('/housekeeping/mobile');
        $this->actingAs($attendant)->get('/housekeeping/mobile')->assertSee('Masaüstü görünümü');
        $page->assertSee('data-mobile-room="1102"', false);   // "Hepsi": dolu ve temiz oda da listede
        $this->actingAs($attendant)->get('/reservations')->assertForbidden();

        $room = $this->room('1107');
        $this->actingAs($attendant)->from('/housekeeping/mobile')->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'CL'])->assertRedirect('/housekeeping/mobile');
        $this->assertSame('clean', $this->room('1107')->hk_status);
        $this->actingAs($attendant)->post('/requests', ['room' => '1107', 'kind' => 'request', 'department' => 'technical', 'priority' => 'normal',
            'due_time' => '18:00', 'message' => 'Lamba yanmıyor', 'return' => 'mobile'])->assertRedirect(route('housekeeping.mobile'));
        $this->actingAs($attendant)->post('/housekeeping/outages', ['rooms' => [$room->id], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+1',
            'reason_code_id' => DB::table('pms_reason_codes')->where('category', 'room_status')->where('code', 'KLI')->value('id')])->assertForbidden();   // OOO yetkisi kat şefinde
    }

    /** B7: Suite8 Room Status Reasons kod tablosunda; OOO / OOS yalnız etkin oda durum sebebiyle girilir, "not zorunlu" sebepte not istenir. */
    public function test_room_status_reasons_code_table_drives_out_of_order(): void
    {
        $admin = User::create(['username' => 'ADM', 'name' => 'ADM', 'email' => 'adm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin)->get('/settings/codes/room_status_reasons')->assertOk()->assertSee('Room Status Reasons')->assertSee('KLI')->assertSee('Isitma/Klima problemi')
            ->assertDontSee('WCC');   // iptal sebepleri bu listede değil
        $this->actingAs($admin)->post('/settings/codes/room_status_reasons', ['code' => 'wtr', 'name' => 'Su baskını', 'requires_note' => 1, 'is_active' => 1])->assertSessionHasNoErrors();
        $wtr = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('code', 'WTR')->first();
        $this->assertSame('room_status', $wtr->category);

        $free = $this->room('1111')->id;
        $this->actingAs($this->user)->get('/housekeeping')->assertSee('Su baskını *')->assertSee('data-requires-note', false);
        $post = fn (array $extra) => $this->actingAs($this->user)->post('/housekeeping/outages', ['rooms' => [$free], 'type' => 'OOO', 'date_from' => 't', 'date_to' => '+1'] + $extra);
        $post(['reason_code_id' => $wtr->id])->assertSessionHasErrors('note');   // not zorunlu
        $cancel = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $post(['reason_code_id' => $cancel])->assertSessionHasErrors('reason_code_id');   // başka kategorinin sebebi
        DB::table('pms_reason_codes')->where('id', $wtr->id)->update(['is_active' => false]);
        $post(['reason_code_id' => $wtr->id, 'note' => 'Banyo'])->assertSessionHasErrors('reason_code_id');   // pasif sebep
        $this->actingAs($this->user)->get('/housekeeping')->assertDontSee('Su baskını');
        DB::table('pms_reason_codes')->where('id', $wtr->id)->update(['is_active' => true]);
        $post(['reason_code_id' => $wtr->id, 'note' => 'Banyo'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($wtr->id, (int) DB::table('pms_room_outages')->where('room_id', $free)->value('reason_code_id'));
        // kullanılan sebep silinmez
        $this->actingAs($admin)->delete('/settings/codes/room_status_reasons/'.$wtr->id)->assertSessionHas('error');
    }
}
