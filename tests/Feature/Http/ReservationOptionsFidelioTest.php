<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Services\PromotionService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Otelin Fidelio Global Settings → Reservation değerleri (24.12.2026): oda durumu, gün tipi fiyatı migration'ı ve bizde karşılığı olan
 * Reservation 2 / 4 / Rates ayarları (ek misafir profilleri, yaş sütunu, öğün sayılarında misafirler, kopyalamada ek misafirler, yetişkin =
 * bağlı misafir, blok kodu biçimi, promosyon hesabı).
 */
class ReservationOptionsFidelioTest extends DomainTestCase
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

    private function res(string $last): Reservation
    {
        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $last))->firstOrFail();
    }

    private function hk(int $roomId): string
    {
        return (string) DB::table('pms_rooms')->where('id', $roomId)->value('hk_status');
    }

    private function companion(Reservation $r, string $name, string $role = 'accompanying', ?int $age = null): int
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => $name, 'last_name' => $name]);
        DB::table('pms_reservation_guests')->insert(['reservation_id' => $r->id, 'profile_id' => $profile, 'role' => $role, 'age' => $age, 'created_at' => now(), 'updated_at' => now()]);

        return $profile;
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_01_100000_reservation_options_hotel_values.php');
    }

    public function test_room_status_follows_hotel_values_and_shared_room_gets_no_dirty_warning(): void
    {
        $service = app(ReservationService::class);
        $ozturk = $this->res('Öztürk');   // bugün gelecek, 1108
        DB::table('pms_rooms')->where('id', $ozturk->room_id)->update(['hk_status' => 'inspected']);
        $service->checkIn($ozturk->fresh(), $this->user->id);
        $this->assertSame('dirty', $this->hk($ozturk->room_id));   // girişten sonra Dirty

        // içeride misafiri olan (kirli) odaya paylaşımla ikinci giriş: "uyar" kipinde soru yok, "engelle" kipinde de engellenmez
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $guest = $service->create(['property_id' => $this->property, 'profile_id' => $ozturk->profile_id, 'room_type_id' => $ozturk->room_type_id, 'rate_code_id' => $ozturk->rate_code_id,
            'arrival_date' => $bd, 'departure_date' => $ozturk->departure_date->toDateString(), 'adults' => 1, 'reservation_type_id' => $ozturk->reservation_type_id,
            'market_segment_id' => $ozturk->market_segment_id, 'source_code_id' => $ozturk->source_code_id, 'manual_amount' => 0], $this->user->id);
        $this->actingAs($this->user)->post("/reservations/{$guest->id}/share", ['partner' => $ozturk->confirmation_number])->assertSessionHas('status');
        foreach (['warn', 'block'] as $mode) {
            ReservationOptions::save($this->property, ['dirty_room_check_in' => $mode], null);
            $this->assertNull($service->dirtyRoomToConfirm($guest->fresh()), $mode);
        }
        $this->actingAs($this->user)->post("/reservations/{$guest->id}/check-in")->assertSessionHas('status')->assertSessionMissing('alerts');
        $this->assertSame('in_house', $guest->fresh()->status);

        // boş kirli odada uyarı devam eder
        ReservationOptions::save($this->property, ['dirty_room_check_in' => 'warn'], null);
        $other = Reservation::where('status', 'confirmed')->whereNotNull('room_id')->where('arrival_date', $bd)->where('id', '!=', $guest->id)->first();
        if ($other) {
            DB::table('pms_rooms')->where('id', $other->room_id)->update(['hk_status' => 'dirty', 'fo_status' => 'vacant']);
            $this->assertNotNull($service->dirtyRoomToConfirm($other->fresh()));
        }

        // çıkıştan sonra Dirty; kat listesinde ve house status'ta kirli dolu oda
        $this->actingAs($this->user)->get('/housekeeping')->assertOk()->assertSee(DB::table('pms_rooms')->where('id', $ozturk->room_id)->value('number'));
    }

    public function test_no_show_leaves_room_status(): void
    {
        $this->assertNull(ReservationOptions::roomStatus($this->property, 'status_after_no_show'));
    }

    public function test_migration_sets_hotel_room_statuses_once_with_audit(): void
    {
        ReservationOptions::save($this->property, ['status_after_check_in' => 'none', 'status_after_audit_occupied' => 'none', 'status_after_check_out' => 'dirty', 'check_in_time' => '15:00'], null);
        DB::table('pms_audit_logs')->delete();
        $this->migration()->up();
        $o = ReservationOptions::get($this->property);
        $this->assertSame(['dirty', 'dirty', 'dirty', 'none', '15:00', false], [$o['status_after_check_in'], $o['status_after_audit_occupied'], $o['status_after_check_out'],
            $o['status_after_no_show'], $o['check_in_time'], $o['day_type_rates']]);
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'settings')->where('action', 'updated')->sole();
        $this->assertStringContainsString('status_after_check_in', (string) $log->new_values);
        $this->migration()->up();   // ikinci çalıştırma bir şey yazmaz
        $this->assertSame(1, DB::table('pms_audit_logs')->count());
    }

    public function test_migration_turns_day_type_rates_on_only_when_prices_and_calendar_exist(): void
    {
        $type = DB::table('pms_day_types')->insertGetId(['property_id' => $this->property, 'code' => 'EV', 'name' => 'Etkinlik']);
        $bar = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'BAR')->value('id');
        $room = (int) DB::table('pms_room_types')->where('property_id', $this->property)->value('id');
        $stored = fn () => json_decode((string) DB::table('pms_settings')->where('property_id', $this->property)->where('key', 'reservation.options')->value('value'), true) ?? [];

        // yalnız takvim: kapalı kalır
        DB::table('pms_day_type_calendar')->insert(['property_id' => $this->property, 'date' => '2026-12-05', 'day_type_id' => $type]);
        $this->migration()->up();
        $this->assertArrayNotHasKey('day_type_rates', $stored());
        $this->assertFalse(ReservationOptions::get($this->property)['day_type_rates']);

        // yalnız fiyat satırı: kapalı kalır
        DB::table('pms_day_type_calendar')->delete();
        $amount = DB::table('pms_rate_amounts')->insertGetId(['rate_code_id' => $bar, 'room_type_id' => $room, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31',
            'day_type_id' => $type, 'price_1' => 9999, 'price_2' => 9999]);
        $this->migration()->up();
        $this->assertFalse(ReservationOptions::get($this->property)['day_type_rates']);

        // ikisi birden: açık yazılır, denetim kaydıyla; fiyat değişmez
        DB::table('pms_day_type_calendar')->insert(['property_id' => $this->property, 'date' => '2026-12-05', 'day_type_id' => $type]);
        $this->migration()->up();
        $this->assertTrue($stored()['day_type_rates']);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'settings')->where('new_values', 'like', '%day_type_rates%')->exists());
        $this->assertNotNull($amount);
    }

    public function test_meal_forecast_lists_guests_with_companions(): void
    {
        $yilmaz = $this->res('Yılmaz');   // içeride, 1102
        $hbd = (int) DB::table('pms_packages')->where('property_id', $this->property)->where('type', 'board')->where('code', 'HBD')->value('id');
        DB::table('pms_reservation_nights')->where('reservation_id', $yilmaz->id)->update(['package_id' => $hbd]);
        $this->companion($yilmaz, 'Refakatçi Ayşe');
        $day = '02.12.2026';
        $html = $this->actingAs($this->user)->get('/meal-counts?from=01.12.2026&days=3&day='.$day)->assertOk()->getContent();
        $this->assertStringContainsString('data-meal-guests="2026-12-02"', $html);
        $this->assertStringContainsString('data-meal-guest="'.$yilmaz->id.'"', $html);
        $this->assertStringContainsString('Refakatçi Ayşe', $html);

        ReservationOptions::save($this->property, ['meal_forecast_guests' => false], null);
        $this->actingAs($this->user)->get('/meal-counts?from=01.12.2026&days=3&day='.$day)->assertOk()
            ->assertSee('data-meal-guest="'.$yilmaz->id.'"', false)->assertDontSee('Refakatçi Ayşe');
    }

    public function test_multiple_guest_profile_and_age_column(): void
    {
        $r = $this->res('Öztürk');
        // yaş sütunu kapalı (otelin değeri): alan yok, gönderilen yaş yazılmaz
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('data-companion-add', false)->assertDontSee('data-companion-age', false);
        $this->actingAs($this->user)->post("/reservations/{$r->id}/guests", ['last_name' => 'Çocuk', 'role' => 'child', 'age' => 7, 'duplicates_confirmed' => 1])->assertSessionHas('status');
        $this->assertNull(DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->where('role', 'child')->value('age'));

        ReservationOptions::save($this->property, ['show_guest_age' => true], null);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('data-companion-age', false);
        $this->actingAs($this->user)->post("/reservations/{$r->id}/guests", ['last_name' => 'Bebek', 'role' => 'child', 'age' => 2, 'duplicates_confirmed' => 1])->assertSessionHas('status');
        $this->assertSame(2, (int) DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->whereNotNull('age')->value('age'));

        // ek misafir profilleri kapalı: ekleme yok, eklenmiş olanlar kalır
        ReservationOptions::save($this->property, ['multiple_guest_profile' => false], null);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('data-companions-off', false)->assertDontSee('data-companion-add', false)->assertSee('Bebek');
        $this->actingAs($this->user)->post("/reservations/{$r->id}/guests", ['last_name' => 'Yeni', 'duplicates_confirmed' => 1])->assertSessionHas('error', __('pms.companion.err_disabled'));
        $this->assertSame(2, DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->where('profile_id', '!=', $r->profile_id)->count());
    }

    public function test_copy_reservation_copies_accompanying_guests(): void
    {
        $src = $this->res('Öztürk');
        $this->flatRate('BAR', 4200, '2026-12-05', '2026-12-31');
        $p1 = $this->companion($src, 'Eş Ali');
        $p2 = $this->companion($src, 'Çocuk Can', 'child', 6);
        $payload = fn (array $o = []) => array_merge([
            'profile_id' => $src->profile_id, 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $src->room_type_id, 'rate_code_id' => $src->rate_code_id, 'reservation_type_id' => $src->reservation_type_id,
            'market_segment_id' => $src->market_segment_id, 'source_code_id' => $src->source_code_id, 'guarantee_type' => 'credit_card', 'copy_from' => $src->id,
        ], $o);
        $html = $this->actingAs($this->user)->get('/reservations/new?copy='.$src->id)->assertOk()->getContent();
        $this->assertStringContainsString('name="copy_from" value="'.$src->id.'"', $html);

        $this->actingAs($this->user)->post('/reservations', $payload())->assertSessionHasNoErrors();
        $new = Reservation::where('profile_id', $src->profile_id)->where('arrival_date', '2026-12-10')->sole();
        $this->assertEqualsCanonicalizing([[$p1, 'accompanying', null], [$p2, 'child', 6]], DB::table('pms_reservation_guests')->where('reservation_id', $new->id)
            ->where('profile_id', '!=', $new->profile_id)->get()->map(fn ($g) => [(int) $g->profile_id, $g->role, $g->age === null ? null : (int) $g->age])->all());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $new->id)->where('action', 'companions_copied')->exists());

        ReservationOptions::save($this->property, ['copy_guests_to_add_on' => false], null);
        $this->actingAs($this->user)->post('/reservations', $payload(['arrival_date' => '20.12.2026', 'departure_date' => '22.12.2026']))->assertSessionHasNoErrors();
        $off = Reservation::where('profile_id', $src->profile_id)->where('arrival_date', '2026-12-20')->sole();
        $this->assertSame(0, DB::table('pms_reservation_guests')->where('reservation_id', $off->id)->where('profile_id', '!=', $off->profile_id)->count());
    }

    public function test_adults_must_match_linked_guests_when_on(): void
    {
        $r = $this->res('Öztürk');
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);
        DB::table('pms_reservations')->where('id', $r->id)->update(['adults' => 2]);
        ReservationOptions::save($this->property, ['adults_match_linked_guests' => true], null);
        try {
            app(ReservationService::class)->checkIn($r->fresh(), $this->user->id);
            $this->fail('girilmemeliydi');
        } catch (ReservationException $e) {
            $this->assertSame(__('pms.companion.err_adults_match', ['adults' => 2, 'linked' => 1]), $e->getMessage());
        }
        $this->companion($r, 'Çocuk', 'child');   // çocuk sayılmaz
        $this->companion($r, 'Eş');
        app(ReservationService::class)->checkIn($r->fresh(), $this->user->id);
        $this->assertSame('in_house', $r->fresh()->status);
    }

    public function test_new_block_code_follows_format_and_gets_sequence_on_collision(): void
    {
        $agent = DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'travel_agent')->first();
        $id = fn (string $t, string $c) => (int) DB::table($t)->where('property_id', $this->property)->where('code', $c)->value('id');
        $payload = fn (array $o = []) => array_merge(['code' => '', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'TEN', 'profile_id' => $agent->id,
            'start_date' => '17.07.2027', 'end_date' => '20.07.2027', 'cutoff_date' => '', 'rate_code_id' => $id('pms_rate_codes', 'BAR'),
            'market_segment_id' => $id('pms_market_segments', 'IND'), 'source_code_id' => $id('pms_source_codes', 'DIR')], $o);
        $expected = ReservationOptions::blockCode('CCCMMYY', $agent->display_name, 'QA Grup', null, CarbonImmutable::parse('2027-07-17'));
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{1,3}0727$/', $expected);

        $this->actingAs($this->user)->get('/blocks/new')->assertOk()->assertSee('data-block-code-format="CCCMMYY"', false);
        $this->actingAs($this->user)->post('/blocks', $payload())->assertSessionHasNoErrors();
        $this->actingAs($this->user)->post('/blocks', $payload(['code' => 'ELLE', 'code_auto' => '1']))->assertSessionHasNoErrors();   // biçimden dolduysa sunucu üretir
        $this->actingAs($this->user)->post('/blocks', $payload(['code' => 'ELLE1']))->assertSessionHasNoErrors();   // elle yazılan kalır
        $this->assertSame([$expected, $expected.'2', 'ELLE1'], DB::table('pms_blocks')->where('property_id', $this->property)->where('name', 'QA Grup')->orderBy('id')->pluck('code')->all());
    }

    public function test_promotions_off_are_not_calculated_or_selectable(): void
    {
        $r = $this->res('Öztürk');
        $promo = DB::table('pms_promotions')->insertGetId(['property_id' => $this->property, 'code' => 'P10', 'name' => 'Yüzde on', 'rule_type' => 'percent', 'value' => 10, 'is_active' => true]);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('name="promotion_id"', false);
        ReservationOptions::save($this->property, ['calculate_rate_promotions' => false], null);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertDontSee('name="promotion_id"', false);
        $this->expectException(ReservationException::class);
        app(PromotionService::class)->change($r, null, $promo, $this->user->id);
    }
}
