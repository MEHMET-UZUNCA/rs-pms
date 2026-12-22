<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class RoomRackTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ON', 'name' => 'Ön büro', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_rack_shows_rooms_days_and_reservation_bars(): void
    {
        $html = $this->actingAs($this->user)->get('/room-rack')->assertOk()->getContent();
        $this->assertStringContainsString('Room Rack', $html);
        $this->assertSame(155, substr_count($html, 'data-room="'));   // Rocks Hotel aktif odaları
        $this->assertStringContainsString('01.12', $html);
        $this->assertStringContainsString('<br>14.12', $html);   // 14 gün
        $this->assertStringNotContainsString('<br>15.12', $html);
        $this->assertStringContainsString('Yılmaz, Ahmet', $html);   // 1102 içeride
        $this->assertStringContainsString('data-kind="in_house"', $html);
        $this->assertStringContainsString('data-kind="confirmed"', $html);   // 1108 Öztürk, bugün gelecek
        $this->assertStringContainsString('rounded-l-none', $html);   // başlangıçtan önce başlayan konaklama
        $this->assertStringContainsString('data-hotkey="ctrl+l"', $html);
    }

    public function test_span_navigation_and_filters(): void
    {
        $this->actingAs($this->user)->get('/room-rack?days=7')->assertSee('<br>07.12', false)->assertDontSee('<br>08.12', false);
        $this->actingAs($this->user)->get('/room-rack?days=30&from=%2B7')->assertSee('<br>08.12', false)->assertSee('<br>06.01', false)->assertDontSee('<br>07.12', false);

        $suite = DB::table('pms_room_types')->where('code', 'YSU')->value('id');
        $html = $this->actingAs($this->user)->get("/room-rack?room_type={$suite}")->getContent();
        $this->assertSame(9, substr_count($html, 'data-room="'));
        $this->assertStringContainsString('Johnson, Mark', $html);   // 1121, bugün geliyor (1112 Cohen bugün çıkıyor: çıkış günü planda yok)
        $this->assertStringNotContainsString('Yılmaz, Ahmet', $html);
    }

    /** Suite8 Room Plan süzgeçleri: kat hizmeti durumu, yalnız boş odalar, oda özelliği. */
    public function test_hk_status_vacant_and_feature_filters(): void
    {
        $count = fn (string $q) => substr_count($this->actingAs($this->user)->get('/room-rack?'.$q)->assertOk()->getContent(), 'data-room="');
        $all = $count('');
        $dirty = DB::table('pms_rooms')->where('property_id', $this->property)->where('is_active', true)->where('is_pseudo', false)->where('hk_status', 'dirty')->count();
        $this->assertSame($dirty, $count('hk=dirty'));
        $this->assertSame($all, $count('hk=bogus'));   // bilinmeyen değer süzmez

        $vacantHtml = $this->actingAs($this->user)->get('/room-rack?vacant=1')->getContent();
        $this->assertLessThan($all, substr_count($vacantHtml, 'data-room="'));
        $this->assertStringNotContainsString('Yılmaz, Ahmet', $vacantHtml);   // 1102 dolu: listede yok
        $this->assertStringNotContainsString('data-kind="in_house"', $vacantHtml);

        $feature = DB::table('pms_room_features')->insertGetId(['property_id' => $this->property, 'code' => 'SEA', 'name' => 'Deniz manzarası', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['1102', '1103'] as $n) {
            DB::table('pms_room_feature_room')->insert(['room_id' => DB::table('pms_rooms')->where('number', $n)->value('id'), 'room_feature_id' => $feature]);
        }
        $html = $this->actingAs($this->user)->get('/room-rack?feature='.$feature)->assertSee('Deniz manzarası')->getContent();
        $this->assertSame(2, substr_count($html, 'data-room="'));
        $this->assertLessThan(2, $count('feature='.$feature.'&vacant=1'));   // süzgeçler birlikte: dolu 1102 düşer
    }

    /** HATA-133: bugün çıkacak (ya da çıkışı geçmiş) içerideki misafirin odası çıkış yapılana dek "yalnız boş odalar"da görünmez. */
    public function test_vacant_filter_excludes_in_house_due_out_today(): void
    {
        $room = DB::table('pms_rooms')->where('number', '1102')->value('id');
        $res = DB::table('pms_reservations')->where('room_id', $room)->where('status', 'in_house')->value('id');
        $this->assertNotNull($res);
        $rooms = fn (string $q) => preg_match_all('/data-room="([^"]+)"/', $this->actingAs($this->user)->get('/room-rack?'.$q)->assertOk()->getContent(), $m) ? $m[1] : [];
        $listed = fn (array $list) => in_array('1102', $list, true) || in_array((string) $room, $list, true);

        foreach (['2026-12-01', '2026-11-30'] as $departure) {   // bugün çıkacak, çıkışı geçmiş
            DB::table('pms_reservations')->where('id', $res)->update(['departure_date' => $departure]);
            $this->assertFalse($listed($rooms('vacant=1')), "çıkışı {$departure} olan içerideki misafirin odası boş görünmemeli");
        }
        $this->assertTrue($listed($rooms('vacant=1&from=02.12.2026')), 'ileriki dönemde çıkış günü odası boş sayılır');

        DB::table('pms_reservations')->where('id', $res)->update(['status' => 'checked_out', 'departure_date' => '2026-12-01']);
        $this->assertTrue($listed($rooms('vacant=1')), 'çıkış yapınca oda boş');
    }

    /** H2-4 — Varsayılan (Suite8): çıkışı bugün (ya da geçmiş) olan, henüz çıkmamış misafir iş günü sütununda çizilir (örn. 1106). */
    public function test_in_house_guest_due_out_is_drawn_on_the_business_date(): void
    {
        $room = DB::table('pms_rooms')->where('number', '1106')->value('id');
        $res = DB::table('pms_reservations')->where('room_id', $room)->orderByDesc('id')->value('id');
        $flat = fn (string $q = '') => preg_replace('/\s+/', ' ', $this->actingAs($this->user)->get('/room-rack'.$q)->assertOk()->getContent());
        foreach (['2026-12-01', '2026-11-30'] as $departure) {
            DB::table('pms_reservations')->where('id', $res)->update(['status' => 'in_house', 'arrival_date' => '2026-11-28', 'departure_date' => $departure]);
            DB::table('pms_rooms')->where('id', $room)->update(['fo_status' => 'occupied']);
            $this->assertMatchesRegularExpression('/data-bar="'.$res.'"[^>]*data-status="in_house"[^>]*grid-column: 2 \/ span 1;/', $flat(), "çıkışı {$departure}: 01.12 sütunu boş");
        }
        // Dönem ileride başlıyorsa çizilmez; çıkış yapılınca çizilmez
        $this->assertStringNotContainsString('data-bar="'.$res.'"', $flat('?from=02.12.2026'));
        DB::table('pms_reservations')->where('id', $res)->update(['status' => 'checked_out']);
        $this->assertStringNotContainsString('data-bar="'.$res.'"', $flat());
    }

    public function test_day_use_reservation_shows_on_its_day_without_resize(): void
    {
        $id = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Petrov')->value('r.id');
        DB::table('pms_reservations')->where('id', $id)->update(['is_day_use' => true, 'departure_date' => '2026-12-01',
            'room_id' => DB::table('pms_rooms')->where('number', '1111')->value('id')]);

        $html = $this->actingAs($this->user)->get('/room-rack')->getContent();
        $this->assertMatchesRegularExpression('/data-bar="'.$id.'"[^>]*data-day-use[^>]*grid-column: 2 \/ span 1/', preg_replace('/\s+/', ' ', $html));
        $this->assertStringContainsString('Petrov, Sergei · 01.12–01.12 · ', $html);
        $bar = strstr((string) strstr($html, 'data-bar="'.$id.'"'), '</div>', true);
        $this->assertNotSame('', $bar);
        $this->assertStringNotContainsString('data-resize', $bar);   // günübirlikte çıkış sürüklenmez
    }

    public function test_outage_and_daily_summary(): void
    {
        $room = DB::table('pms_rooms')->where('number', '1111')->value('id');
        $reason = DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'outage', 'code' => 'AC', 'name' => 'Klima']);
        DB::table('pms_room_outages')->insert(['property_id' => $this->property, 'room_id' => $room, 'type' => 'OOO', 'date_from' => '2026-12-02',
            'date_to' => '2026-12-05', 'reason_code_id' => $reason, 'note' => 'Klima arızası']);

        $html = $this->actingAs($this->user)->get('/room-rack')->getContent();
        $this->assertStringContainsString('data-kind="ooo"', $html);
        $this->assertStringContainsString('OOO · Klima arızası', $html);
        // Bu gece: 4 içeride (Cohen ve Smith bugün çıkıyor) + 2 odalı gelen = 6 dolu (155 odanın %4'ü); 2 gelen odasız (Petrov, Levi)
        $this->assertMatchesRegularExpression('/tabular-nums">6<span class="text-muted"> · 4%/', preg_replace('/\s+/', ' ', $html));
        $this->assertMatchesRegularExpression('/text-danger font-semibold">2</', preg_replace('/\s+/', ' ', $html));
    }

    public function test_bar_actions_menu(): void
    {
        $html = $this->actingAs($this->user)->get('/room-rack')->getContent();
        $yilmaz = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Yılmaz')->value('r.id');
        $ozturk = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Öztürk')->value('r.id');
        $this->assertStringContainsString('id="rack-menu"', $html);
        $actions = fn (int $id) => json_decode(html_entity_decode(preg_match('/data-bar="'.$id.'"[^>]*data-actions=\'([^\']*)\'/', $html, $m) ? $m[1] : '{}'), true);
        $this->assertSame(['card', 'folio', 'post'], array_keys($actions($yilmaz)));     // içeride: kart, folyo, hızlı kayıt
        $this->assertSame(['card', 'checkin'], array_keys($actions($ozturk)));            // bugün gelecek, odası var: giriş
        $this->assertStringContainsString('data-new-url=', $html);
    }

    /** Suite8 "Do not move": işaretli rezervasyonun odası Room Rack'ten ve servisten değiştirilemez; işaret kaldırılınca değişir. */
    public function test_do_not_move_blocks_room_change_until_cleared(): void
    {
        $ozturk = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Öztürk'))->firstOrFail();   // 1108, bugün gelecek
        $target = DB::table('pms_rooms')->where('number', '1109')->value('id');
        $this->actingAs($this->user)->get("/reservations/{$ozturk->id}")->assertOk()->assertSee('data-room-locked', false)->assertSee('Do not move');
        // Kartta işaretlenir (oda aynı kalır)
        $this->actingAs($this->user)->put("/reservations/{$ozturk->id}", [
            'arrival_date' => $ozturk->arrival_date->format('d.m.Y'), 'departure_date' => $ozturk->departure_date->format('d.m.Y'), 'adults' => $ozturk->adults,
            'room_type_id' => $ozturk->room_type_id, 'room_id' => $ozturk->room_id, 'rate_code_id' => $ozturk->rate_code_id, 'reservation_type_id' => $ozturk->reservation_type_id,
            'market_segment_id' => $ozturk->market_segment_id, 'source_code_id' => $ozturk->source_code_id, 'guarantee_type' => $ozturk->guarantee_type ?? 'none',
            'is_room_locked' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $ozturk->fresh()->is_room_locked);
        $room = $ozturk->room->number;
        $move = fn () => $this->actingAs($this->user)->post("/room-rack/{$ozturk->id}/move", ['room_id' => $target, 'arrival_date' => $ozturk->arrival_date->toDateString(),
            'departure_date' => $ozturk->departure_date->toDateString()]);

        $move()->assertSessionHas('error', __('pms.res.err_room_locked', ['room' => $room]));
        $this->assertSame($room, $ozturk->fresh()->room->number);
        try {
            app(ReservationService::class)->update($ozturk->fresh(), ['room_id' => null]);
            $this->fail('İşaretli rezervasyonun odası kaldırıldı');
        } catch (ReservationException $e) {
            $this->assertStringContainsString('Do not move', $e->getMessage());
        }

        // Kartta: işaret dururken oda değişmez; aynı kayıtta işaret kaldırılıp oda değiştirilir (Düşük c)
        $card = fn (string $locked, int $roomId) => $this->actingAs($this->user)->from("/reservations/{$ozturk->id}")->put("/reservations/{$ozturk->id}", [
            'arrival_date' => $ozturk->arrival_date->format('d.m.Y'), 'departure_date' => $ozturk->departure_date->format('d.m.Y'), 'adults' => $ozturk->adults,
            'room_type_id' => DB::table('pms_rooms')->where('id', $roomId)->value('room_type_id'), 'room_id' => $roomId, 'rate_code_id' => $ozturk->rate_code_id, 'reservation_type_id' => $ozturk->reservation_type_id,
            'market_segment_id' => $ozturk->market_segment_id, 'source_code_id' => $ozturk->source_code_id, 'guarantee_type' => $ozturk->guarantee_type ?? 'none',
            'is_room_locked' => $locked,
        ]);
        $card('1', (int) $target)->assertSessionHasErrors(['reservation' => __('pms.res.err_room_locked', ['room' => $room])]);
        $this->assertSame($room, $ozturk->fresh()->room->number);
        $card('0', (int) $target)->assertSessionHasNoErrors();
        $this->assertSame([(int) $target, false], [(int) $ozturk->fresh()->room_id, (bool) $ozturk->fresh()->is_room_locked]);

        // Room Rack: işaret yokken taşınır (1108 YMF, kartta YMT'ye geçmişti: HATA-140 oda tipi değişikliği onaylı)
        $back = DB::table('pms_rooms')->where('number', $room)->value('id');
        $this->actingAs($this->user)->post("/room-rack/{$ozturk->id}/move", ['room_id' => $back, 'arrival_date' => $ozturk->arrival_date->toDateString(),
            'departure_date' => $ozturk->departure_date->toDateString(), 'change_room_type' => 1])->assertSessionHasNoErrors();
        $this->assertSame((int) $back, (int) $ozturk->fresh()->room_id);
    }

    public function test_drag_moves_room_and_dates_with_rules(): void
    {
        $res = fn (string $last) => Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $last))->firstOrFail();
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => DB::table('pms_rate_codes')->where('code', 'BAR')->value('id'), 'room_type_id' => null,
            'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_2' => 4200, 'price_1' => 4000]);   // örnek veride gece fiyatı elle; yeni geceler için
        $ozturk = $res('Öztürk');   // 01.12–04.12, 1108 YMF, bugün gelecek
        $target = DB::table('pms_rooms')->where('number', '1109')->value('id');

        // Başka odaya ve iki gün ileri (1109 YMT: HATA-140, oda tipi değişikliği onaylı)
        $this->actingAs($this->user)->post("/room-rack/{$ozturk->id}/move", ['room_id' => $target, 'arrival_date' => '2026-12-03', 'departure_date' => '2026-12-06', 'change_room_type' => 1])
            ->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        $ozturk->refresh();
        $this->assertSame([(int) $target, '2026-12-03', '2026-12-06', 3], [(int) $ozturk->room_id, $ozturk->arrival_date->toDateString(), $ozturk->departure_date->toDateString(), $ozturk->nightRows()->where('room_id', $target)->count()]);

        // İçerideki misafirin girişi değişmez; çıkışı uzatılabilir
        $yilmaz = $res('Yılmaz');
        $this->actingAs($this->user)->post("/room-rack/{$yilmaz->id}/move", ['room_id' => $yilmaz->room_id, 'arrival_date' => $yilmaz->arrival_date->addDay()->toDateString(),
            'departure_date' => $yilmaz->departure_date->addDay()->toDateString()])->assertSessionHas('error');
        $this->actingAs($this->user)->post("/room-rack/{$yilmaz->id}/move", ['room_id' => $yilmaz->room_id, 'arrival_date' => $yilmaz->arrival_date->toDateString(),
            'departure_date' => $yilmaz->departure_date->addDays(2)->toDateString()])->assertSessionHas('status');
        $this->assertSame($yilmaz->departure_date->addDays(2)->toDateString(), $yilmaz->fresh()->departure_date->toDateString());

        // Dolu odaya taşınamaz, hiçbir şey değişmez
        $occupied = DB::table('pms_rooms')->where('number', '2410')->value('id');   // Müller içeride
        $this->actingAs($this->user)->post("/room-rack/{$ozturk->id}/move", ['room_id' => $occupied, 'arrival_date' => '2026-12-03', 'departure_date' => '2026-12-06'])->assertSessionHas('error');
        $this->assertSame((int) $target, (int) $ozturk->fresh()->room_id);
    }

    public function test_new_reservation_from_empty_cells(): void
    {
        $room = DB::table('pms_rooms')->where('number', '1109')->first();
        $html = $this->actingAs($this->user)->get("/reservations/new?room={$room->id}&arrival=03.12.2026&departure=06.12.2026")->assertOk()->getContent();
        $this->assertStringContainsString('value="03.12.2026"', $html);
        $this->assertStringContainsString('value="06.12.2026"', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$room->id.'"[^>]*selected/', $html);
    }

    public function test_group_by_type_and_quick_posting(): void
    {
        $html = $this->actingAs($this->user)->get('/room-rack?group=1')->assertOk()->getContent();
        $this->assertGreaterThan(5, substr_count($html, 'data-type-group="'));
        $this->assertStringContainsString('id="rack-post-dialog"', $html);
        $yilmaz = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Yılmaz')->value('r.id');
        $this->assertMatchesRegularExpression('/data-bar="'.$yilmaz.'"[^>]*data-actions=\'[^\']*post/', $html);

        $before = (float) DB::table('pms_folios')->where('reservation_id', $yilmaz)->where('window', 1)->value('balance');
        $this->actingAs($this->user)->from('/room-rack?group=1')->post('/folios/postings', ['reservation_id' => $yilmaz, 'window' => 1, 'code' => '510', 'amount' => '100', 'quantity' => '1'])
            ->assertRedirect('/room-rack?group=1')->assertSessionHas('status');
        $this->assertSame($before + 100, (float) DB::table('pms_folios')->where('reservation_id', $yilmaz)->where('window', 1)->value('balance'));

        // Türkçe yazılan tutar: 1.250,50 ve 1.000 (bin) — ekranlar tutarı böyle gösterir
        foreach (['1.250,50' => 1250.5, '1.000' => 1000.0, '12.5' => 12.5] as $typed => $amount) {
            $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $yilmaz, 'window' => 1, 'code' => '510', 'amount' => $typed, 'quantity' => '1'])
                ->assertSessionHasNoErrors();
            $this->assertSame($amount, (float) DB::table('pms_postings')->where('folio_id', DB::table('pms_folios')->where('reservation_id', $yilmaz)->where('window', 1)->value('id'))
                ->orderByDesc('id')->value('amount'), $typed);
        }
    }
}
