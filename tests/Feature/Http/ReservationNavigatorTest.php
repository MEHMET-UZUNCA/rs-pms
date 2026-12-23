<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use App\Support\BusinessDateInput;
use App\Support\UserPreferences;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ReservationNavigatorTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; içeride, gelecek, giden, çıkmış, ileri, iptal, FA
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function res(string $lastName): Reservation
    {
        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $lastName))->firstOrFail();
    }

    public function test_demo_data_is_built_through_real_services(): void
    {
        $this->assertSame(6, Reservation::where('status', 'in_house')->count());
        $this->assertSame(2, Reservation::where('status', 'checked_out')->count());
        $this->assertSame(1, Reservation::where('status', 'cancelled')->count());
        $this->assertSame('occupied', DB::table('pms_rooms')->where('number', '1102')->value('fo_status'));
        $this->assertSame('dirty', DB::table('pms_rooms')->where('number', '1107')->value('hk_status'));   // çıkış yapan odası kirli
        $this->assertSame(3 * 4200 + 850.0, (float) $this->res('Yılmaz')->folios()->sum('balance'));
    }

    public function test_default_filter_is_in_house_and_quick_filters_work(): void
    {
        $this->actingAs($this->user)->get('/reservations')->assertOk()
            ->assertSee('Yılmaz, Ahmet')->assertSee('Cohen, David')->assertDontSee('Öztürk, Zeynep')->assertSee('01.12.2026')
            ->assertSee('data-hotkey="alt+1"', false)->assertSee('data-hotkey="alt+0"', false);

        $this->actingAs($this->user)->get('/reservations?f=upcoming')->assertSee('Öztürk, Zeynep')->assertSee('Levi, Noa')->assertDontSee('Yılmaz, Ahmet');
        $this->actingAs($this->user)->get('/reservations?f=departing')->assertSee('Smith, John')->assertDontSee('Müller, Thomas');   // 2 gece, bugün çıkıyor
        $this->actingAs($this->user)->get('/reservations?f=departed')->assertSee('Kaya, Mehmet')->assertSee('Brown, Emma')->assertDontSee('Smith, John');
        $this->actingAs($this->user)->get('/reservations?f=future')->assertSee('Şahin, Elif')->assertDontSee('Öztürk, Zeynep')->assertDontSee('Aydın, Burak');
        $this->actingAs($this->user)->get('/reservations?f=fa')->assertSee('Ön büro kasa hesabı')->assertDontSee('Örnek Holding toplantısı');
        $this->actingAs($this->user)->get('/reservations?f=fa-future')->assertSee('Örnek Holding toplantısı');
    }

    public function test_query_fields_search_all_statuses(): void
    {
        $this->actingAs($this->user)->get('/reservations?name=ayd')->assertSee('Aydın, Burak')->assertSee('Cancelled');
        $this->actingAs($this->user)->get('/reservations?room=1104')->assertSee('Ivanova, Elena')->assertDontSee('Yılmaz, Ahmet');
        $this->actingAs($this->user)->get('/reservations?company=holding')->assertSee('Smith, John')->assertSee('Wilson, James')->assertDontSee('Ivanova');
        $this->actingAs($this->user)->get('/reservations?arrival=%2B5')->assertSee('Schmidt, Anna')->assertSee('06.12.2026')->assertDontSee('Şahin, Elif');
        $no = $this->res('Petrov')->confirmation_number;
        $this->actingAs($this->user)->get('/reservations?no='.$no)->assertSee('Petrov, Sergei')->assertDontSee('Öztürk');
    }

    public function test_summary_panel_shows_folio_profiles_and_contact(): void
    {
        $smith = $this->res('Smith');
        $this->actingAs($this->user)->get("/reservations/{$smith->id}/summary")->assertOk()
            ->assertSee('john.smith@example.com')->assertSee('Örnek Holding A.Ş.')->assertSee('window 1')->assertSee('1103');

        $fa = DB::table('pms_folios')->where('folio_number', 'FA-DEMO-1')->value('id');
        $this->actingAs($this->user)->get("/reservations/account/{$fa}/summary")->assertOk()->assertSee('Otopark (örnek)')->assertSee('300,00');
    }

    public function test_check_in_from_navigator(): void
    {
        $oz = $this->res('Öztürk');   // bugün geliyor, oda 104 atanmış
        $this->actingAs($this->user)->get('/reservations?f=upcoming')->assertSee(route('reservations.check-in', $oz), false);
        $this->actingAs($this->user)->post("/reservations/{$oz->id}/check-in")->assertSessionHas('status');
        $this->assertSame('in_house', $oz->fresh()->status);

        $petrov = $this->res('Petrov');   // oda atanmamış
        $this->actingAs($this->user)->post("/reservations/{$petrov->id}/check-in")->assertSessionHas('error', 'Assign a room before check-in.');
    }

    /** Suite8: odasız gelişte Giriş nedenini söyler ve oda seçtirir; atama + giriş mevcut servislerle, giriş olmazsa atama da geri alınır. */
    public function test_check_in_without_room_asks_for_a_room_and_uses_existing_checks(): void
    {
        $petrov = $this->res('Petrov');   // bugün geliyor, YMT, oda yok
        $this->assertNull($petrov->room_id);
        $html = $this->actingAs($this->user)->get('/reservations?f=upcoming')->assertOk()->getContent();
        $this->assertStringContainsString('data-url-check-in-rooms="'.route('reservations.check-in-rooms', $petrov).'"', $html);
        $this->assertStringContainsString('data-reason-checkin="'.e(__('pms.res.check_in_reason_no_room')).'"', $html);
        $this->assertStringContainsString('id="check-in-room-dialog"', $html);

        $list = $this->actingAs($this->user)->get(route('reservations.check-in-rooms', $petrov))->assertOk()->getContent();
        preg_match_all('/name="room_id" value="(\d+)"/', $list, $m);
        $this->assertNotEmpty($m[1], 'boş YMT odaları listelenir');
        $free = (int) $m[1][0];
        $this->assertSame([(int) $petrov->room_type_id], DB::table('pms_rooms')->whereIn('id', $m[1])->distinct()->pluck('room_type_id')->map(fn ($v) => (int) $v)->all());

        // Dolu oda (o tarihte başka rezervasyonda): atama servisi reddeder, giriş yok
        $busy = Reservation::query()->where('status', 'in_house')->where('room_type_id', $petrov->room_type_id)->whereNotNull('room_id')->value('room_id')
            ?? Reservation::query()->where('status', 'in_house')->whereNotNull('room_id')->value('room_id');
        $this->actingAs($this->user)->post(route('reservations.check-in', $petrov), ['room_id' => $busy])->assertSessionHas('error');
        $this->assertNull($petrov->fresh()->room_id);
        $this->assertSame('confirmed', $petrov->fresh()->status);

        // Kirli oda "uyar" kipinde: soru gelir, atama geri alınır; onay oda numarasıyla aynı yoldan
        ReservationOptions::save($this->property, ['dirty_room_check_in' => 'warn'], null);
        DB::table('pms_rooms')->where('id', $free)->update(['hk_status' => 'dirty']);
        $this->actingAs($this->user)->post(route('reservations.check-in', $petrov), ['room_id' => $free])
            ->assertSessionHas('alerts_fields', ['dirty_ok' => '1', 'room_id' => $free]);
        $this->assertNull($petrov->fresh()->room_id, 'giriş olmadı, oda da atanmadı');
        $this->actingAs($this->user)->post(route('reservations.check-in', $petrov), ['room_id' => $free, 'dirty_ok' => '1'])->assertSessionHas('status');
        $this->assertSame('in_house', $petrov->fresh()->status);
        $this->assertSame($free, (int) $petrov->fresh()->room_id);

        // Odası olan rezervasyonda room_id yok sayılır (oda değişikliği kartta / oda planında)
        $oz = $this->res('Öztürk');
        $room = $oz->room_id;
        $this->actingAs($this->user)->post(route('reservations.check-in', $oz), ['room_id' => $free])->assertSessionHas('status');
        $this->assertSame((int) $room, (int) $oz->fresh()->room_id);
    }

    /** HATA-158: bugün çıkacak ama hâlâ içeride misafiri olan oda girişte seçilemez, en sonda "Dolu · çıkış bekleniyor"; kart listesi değişmez. */
    public function test_check_in_room_list_puts_occupied_departing_room_last_and_disabled(): void
    {
        $smith = $this->res('Smith');   // içeride, bugün çıkıyor
        $this->assertSame('in_house', $smith->status);
        $petrov = $this->res('Petrov');
        $petrov->update(['room_type_id' => $smith->room_type_id]);
        $list = $this->actingAs($this->user)->get(route('reservations.check-in-rooms', $petrov))->assertOk()->getContent();
        $this->assertStringContainsString('data-occupied-room="'.$smith->room_id.'"', $list);
        $this->assertStringContainsString(e(__('pms.res.check_in_room_occupied')), $list);
        $this->assertDoesNotMatchRegularExpression('/name="room_id" value="'.$smith->room_id.'" required/', $list);
        preg_match_all('/name="room_id" value="(\d+)"( disabled)?/', $list, $m, PREG_SET_ORDER);
        $this->assertSame((string) $smith->room_id, end($m)[1], 'dolu oda en sonda');
        // Kartın oda listesi (ileri tarih) değişmez: aynı oda orada seçilebilir kalır
        $this->actingAs($this->user)->get(route('reservations.edit', $petrov))->assertOk()->assertSee('data-pick-room="'.$smith->room_id.'"', false);
        // Sunucu da reddeder
        $this->actingAs($this->user)->post(route('reservations.check-in', $petrov), ['room_id' => $smith->room_id])->assertSessionHas('error');
        $this->assertNull($petrov->fresh()->room_id);
    }

    public function test_permissions(): void
    {
        $clerk = User::create(['username' => 'X', 'name' => 'X', 'email' => 'x@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->insertGetId(['code' => 'none', 'name' => 'Yetkisiz'])]);
        $this->actingAs($clerk)->get('/reservations')->assertForbidden();
    }

    public function test_fidelio_date_input(): void
    {
        $bd = CarbonImmutable::parse('2026-11-25');
        $this->assertSame('2026-11-25', BusinessDateInput::parse('t', $bd)->toDateString());
        $this->assertSame('2026-11-26', BusinessDateInput::parse('+1', $bd)->toDateString());
        $this->assertSame('2026-11-18', BusinessDateInput::parse('-7', $bd)->toDateString());
        $this->assertSame('2026-12-03', BusinessDateInput::parse('3.12', $bd)->toDateString());
        $this->assertSame('2027-01-05', BusinessDateInput::parse('05.01.27', $bd)->toDateString());
        $this->assertSame('2026-11-30', BusinessDateInput::parse('30', $bd)->toDateString());
        $this->assertNull(BusinessDateInput::parse('31.02.2026', $bd));
        $this->assertNull(BusinessDateInput::parse('abc', $bd));
    }

    public function test_cancel_from_navigator_with_reason(): void
    {
        $res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // +2, gelecek
        $inHouse = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        $html = $this->actingAs($this->user)->get('/reservations?f=future')->assertOk()->getContent();
        $this->assertStringContainsString('id="cancel-dialog"', $html);
        $this->assertStringContainsString('data-url-cancel="'.route('reservations.cancel', $res).'"', $html);
        $this->assertStringNotContainsString('data-url-cancel="'.route('reservations.cancel', $inHouse).'"', $this->actingAs($this->user)->get('/reservations?f=in-house')->getContent());

        $this->actingAs($this->user)->post("/reservations/{$res->id}/cancel", [])->assertSessionHasErrors('reason_code_id');
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post("/reservations/{$res->id}/cancel", ['reason_code_id' => $reason])->assertSessionHas('status');
        $res->refresh();
        $this->assertSame(['cancelled', (int) $reason], [$res->status, (int) $res->cancel_reason_code_id]);
        $this->assertNotNull($res->cancellation_number);
        $this->assertSame(0, $res->nightRows()->where('status', 'expected')->count());
        $this->assertSame('cancelled', DB::table('pms_reservation_status_logs')->where('reservation_id', $res->id)->orderByDesc('id')->value('to_status'));

        // İçerideki rezervasyon iptal edilemez
        $this->actingAs($this->user)->post("/reservations/{$inHouse->id}/cancel", ['reason_code_id' => $reason])->assertSessionHas('error');
        $this->assertSame('in_house', $inHouse->fresh()->status);
    }

    public function test_operational_views_tentative_cancelled_no_show(): void
    {
        $res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $res->update(['status' => 'tentative']);
        $this->actingAs($this->user)->get('/reservations?f=tentative')->assertOk()->assertSee('Arslan, Can')->assertSee('Tentative');
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post("/reservations/{$res->id}/cancel", ['reason_code_id' => $reason]);
        $this->actingAs($this->user)->get('/reservations?f=cancelled')->assertSee('Arslan, Can');
        $this->actingAs($this->user)->get('/reservations?f=tentative')->assertDontSee('Arslan, Can');
        $this->actingAs($this->user)->get('/reservations?f=no-show')->assertOk();
        $this->actingAs($this->user)->get('/reservations?f=departing')->assertSee('data-url-checkout=', false);
    }

    /** Düşük z (Varsayılan (Suite8)): "bugün iptal edilen" iş gününe bağlı; önceki gece kapanışının bitişinden şimdiye. */
    public function test_cancelled_today_follows_the_business_day(): void
    {
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $prev = $bd->subDay()->toDateString();
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => $prev, 'status' => 'completed',
            'started_at' => $bd->format('Y-m-d').' 02:00:00', 'finished_at' => $bd->format('Y-m-d').' 02:10:00', 'created_at' => now(), 'updated_at' => now()]);
        $past = Reservation::query()->where('property_id', $this->property)->orderBy('id')->limit(2)->get();
        // Gelişi geçmişte iki iptal: biri önceki iş gününde (kapanış bitmeden), biri bu iş gününün akşamında
        DB::table('pms_reservations')->where('id', $past[0]->id)->update(['status' => 'cancelled', 'arrival_date' => $bd->subDays(5)->toDateString(),
            'departure_date' => $bd->subDays(3)->toDateString(), 'cancelled_at' => $bd->format('Y-m-d').' 01:00:00']);
        DB::table('pms_reservations')->where('id', $past[1]->id)->update(['status' => 'cancelled', 'arrival_date' => $bd->subDays(5)->toDateString(),
            'departure_date' => $bd->subDays(3)->toDateString(), 'cancelled_at' => $bd->format('Y-m-d').' 23:00:00']);
        $this->travelTo(CarbonImmutable::parse($bd->addDay()->format('Y-m-d').' 01:30:00'));   // takvim ertesi gün, kapanış henüz yok

        $html = $this->actingAs($this->user)->get('/reservations?f=cancelled')->assertOk()->getContent();
        $this->assertStringContainsString('data-id="'.$past[1]->id.'"', $html);
        $this->assertStringNotContainsString('data-id="'.$past[0]->id.'"', $html);
    }

    public function test_user_column_and_panel_preferences(): void
    {
        $html = $this->actingAs($this->user)->get('/reservations')->getContent();
        $this->assertStringContainsString('id="columns-dialog"', $html);
        $this->assertStringNotContainsString('<th >Rate Code</th>', $html);
        preg_match('/<thead><tr>(.*?)<\/tr><\/thead>/s', explode('id="res-grid"', $html)[1], $m);
        $this->assertSame(['Room', 'Guest', 'Arrival', 'Departure', 'Room Type', 'Pax', 'Company / Agent', 'Status', 'Balance', 'Conf. No.'], array_map('trim', array_map('strip_tags', explode('</th>', trim(str_replace('</th>', '</th>', $m[1])), -1))));

        $this->actingAs($this->user)->post('/reservations/preferences', ['cols' => ['guest', 'room', 'rate_code', 'balance'], 'panel' => 'none'])->assertSessionHas('status');
        $html = $this->actingAs($this->user)->get('/reservations')->getContent();
        preg_match('/<thead><tr>(.*?)<\/tr><\/thead>/s', explode('id="res-grid"', $html)[1], $m);
        $this->assertSame(['Guest', 'Room', 'Rate Code', 'Balance'], array_map('trim', array_map('strip_tags', explode('</th>', $m[1], -1))));
        $this->assertMatchesRegularExpression('/id="res-detail"[^>]*hidden/', $html);

        // Başka kullanıcı etkilenmez; varsayılana dönülür
        $this->actingAs($this->user)->post('/reservations/preferences', ['reset' => '1']);
        preg_match('/<thead><tr>(.*?)<\/tr><\/thead>/s', explode('id="res-grid"', $this->actingAs($this->user)->get('/reservations')->getContent())[1], $m);
        $this->assertCount(10, explode('</th>', $m[1], -1));
        $this->actingAs($this->user)->post('/reservations/preferences', ['cols' => ['nope']])->assertSessionHasErrors('cols.0');
    }

    public function test_reinstate_and_undo_check_in(): void
    {
        $res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // +2, gelecek
        $nights = $res->nightRows()->count();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post("/reservations/{$res->id}/cancel", ['reason_code_id' => $reason])->assertSessionHas('status');
        $this->assertStringContainsString('data-url-reinstate="'.route('reservations.reinstate', $res).'"', $this->actingAs($this->user)->get('/reservations?f=cancelled')->getContent());

        $cxl = $res->fresh()->cancellation_number;
        $this->assertNotNull($cxl);
        $this->actingAs($this->user)->post("/reservations/{$res->id}/reinstate")->assertSessionHas('status');
        $res->refresh();
        $this->assertSame(['confirmed', null, $nights, null], [$res->status, $res->cancelled_at, $res->nightRows()->where('status', 'expected')->count(), $res->cancellation_number]);
        // low d: eski iptal numarası durum geçmişinde kalır
        $this->assertSame($cxl, DB::table('pms_reservation_status_logs')->where('reservation_id', $res->id)->orderByDesc('id')->value('note'));
        $this->actingAs($this->user)->get("/reservations/{$res->id}")->assertOk()->assertSee('data-history-cancellation-no', false)->assertSee('cancellation no. '.$cxl);
        $this->assertSame(['cancelled', 'confirmed'], DB::table('pms_reservation_status_logs')->where('reservation_id', $res->id)->orderByDesc('id')->limit(2)->pluck('to_status')->reverse()->values()->all());
        $this->actingAs($this->user)->post("/reservations/{$res->id}/reinstate")->assertSessionHas('error');   // zaten kesin

        // Undo check-in: bugün giriş yapan, folyosunda kayıt yok
        $ozturk = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Öztürk'))->firstOrFail();   // bugün gelecek, oda 1108
        $this->actingAs($this->user)->post("/reservations/{$ozturk->id}/check-in")->assertSessionHas('status');
        $this->assertSame('in_house', $ozturk->fresh()->status);
        $this->assertStringContainsString('data-url-undo="', $this->actingAs($this->user)->get('/reservations?f=in-house')->getContent());
        $this->actingAs($this->user)->post("/reservations/{$ozturk->id}/undo-check-in")->assertSessionHas('status');
        $ozturk->refresh();
        $this->assertSame(['confirmed', null], [$ozturk->status, $ozturk->check_in_business_date]);
        $this->assertSame('vacant', DB::table('pms_rooms')->where('id', $ozturk->room_id)->value('fo_status'));

        // Kayıt atılmışsa geri alınamaz
        $yilmaz = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        $this->actingAs($this->user)->post("/reservations/{$yilmaz->id}/undo-check-in")->assertSessionHas('error');
    }

    public function test_grouping_by_room_type_with_subtotals_is_remembered(): void
    {
        $inHouse = Reservation::where('status', 'in_house')->with('roomType')->get();
        $html = $this->actingAs($this->user)->get('/reservations?f=in-house&group=room_type')->assertOk()->getContent();
        $types = $inHouse->groupBy(fn ($r) => $r->roomType->code);
        $this->assertSame($types->count(), substr_count($html, 'data-group-row'));
        foreach ($types as $code => $list) {
            $pax = $list->sum('adults') + $list->sum('children');
            $this->assertStringContainsString("<b>{$code}</b>", $html);
            $this->assertStringContainsString($list->count().' res. · '.$pax.' pax', $html);
        }
        // Tercih saklanır: süzgeç değişince de gruplu; "none" kapatır
        $this->assertSame('room_type', UserPreferences::get($this->user, 'navigator.group'));
        $this->assertStringContainsString('data-group-row', $this->actingAs($this->user)->get('/reservations?f=in-house')->getContent());
        $this->assertStringNotContainsString('data-group-row', $this->actingAs($this->user)->get('/reservations?f=in-house&group=none')->getContent());
    }
}
