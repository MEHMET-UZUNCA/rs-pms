<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Domain\DomainTestCase;

/** docs/29: Suite8 Global Settings → Reservation ile alan alan karşılaştırmada düzeltilen ve eklenen seçenekler. */
class ReservationGlobalSettingsTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026, saat 02.12.2026 03:00
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
    }

    private function res(string $last): Reservation
    {
        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $last))->firstOrFail();
    }

    private function set(array $options): void
    {
        ReservationOptions::save($this->property, $options, null);
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    /** Tek odalı tip ve fiyatı. @return array{0: int, 1: int} tip, fiyat kodu */
    private function single(int $rooms = 1): array
    {
        $type = $this->roomType('TEK', $rooms);
        $rate = $this->rateCode('ZTEK');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 100, 'price_2' => 100]);

        return [$type, $rate];
    }

    private function book(int $type, int $rate, array $extra = []): TestResponse
    {
        return $this->post('/reservations', $extra + ['last_name' => 'Yeni'.uniqid(), 'duplicates_confirmed' => 1, 'arrival_date' => '10.12.2026', 'departure_date' => '12.12.2026',
            'adults' => 1, 'room_type_id' => $type, 'rate_code_id' => $rate, 'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'),
            'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none']);
    }

    private function last(): Reservation
    {
        return Reservation::query()->latest('id')->firstOrFail();
    }

    public function test_default_check_in_and_out_times_are_filled_on_a_new_reservation(): void
    {
        $this->set(['check_in_time' => '15:00', 'check_out_time' => '11:00', 'day_use_check_out_time' => '17:00']);
        $this->get('/reservations/new')->assertOk()->assertSee('id="eta" name="eta" type="time" value="15:00"', false);
        [$type, $rate] = $this->single(3);
        $this->book($type, $rate, ['eta' => '15:00', 'etd' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['15:00', '11:00'], [substr($this->last()->eta, 0, 5), substr($this->last()->etd, 0, 5)]);
        $this->book($type, $rate, ['etd' => '09:30'])->assertSessionHasNoErrors();   // girilen saat değişmez
        $this->assertSame('09:30', substr($this->last()->etd, 0, 5));
        $this->book($type, $rate, ['is_day_use' => 1, 'departure_date' => '10.12.2026'])->assertSessionHasNoErrors();
        $this->assertSame('17:00', substr($this->last()->etd, 0, 5));
        $this->get('/reservations/'.$this->last()->id)->assertOk()->assertDontSee('Late C/O');   // günübirlikte Day use saatiyle karşılaştırılır
    }

    public function test_cashier_is_warned_when_check_out_time_is_exceeded(): void
    {
        $r = $this->res('Yılmaz');
        DB::table('pms_reservations')->where('id', $r->id)->update(['departure_date' => '2026-12-01']);
        $late = fn () => collect(app(ReservationOptionsService::class)->messagesFor($r->fresh(), 'check_out'))->contains(fn ($m) => str_contains($m, 'has been exceeded'));
        $at = fn (string $t) => $this->travelTo(CarbonImmutable::parse($t, 'Europe/Nicosia'));
        $at('2026-12-01 11:59');
        $this->assertFalse($late());
        $at('2026-12-01 12:01');
        $this->assertTrue($late());
        $this->post("/folios/reservations/{$r->id}/check-out")->assertSessionHas('alerts', fn ($a) => str_contains(implode(' ', $a), '12:00'));
        $this->assertSame('in_house', $r->fresh()->status);
        DB::table('pms_reservations')->where('id', $r->id)->update(['is_day_use' => true]);
        $this->assertFalse($late());   // Day use 18:00
        DB::table('pms_reservations')->where('id', $r->id)->update(['is_day_use' => false, 'departure_date' => '2026-12-02']);
        $this->assertFalse($late());   // erken çıkış
        DB::table('pms_reservations')->where('id', $r->id)->update(['departure_date' => '2026-12-01']);
        $at('2026-12-05 13:00');
        $this->assertFalse($late());   // iş günü geride: saat karşılaştırılmaz
    }

    public function test_default_room_type_and_rate_code_are_selected_on_a_new_reservation(): void
    {
        [$type, $rate] = $this->single();
        $this->get('/reservations/new')->assertDontSee('<option value="'.$type.'" selected', false);
        $this->put('/settings/reservation-options', ['tab' => 'general', 'default_room_type' => 'YOK'] + $this->general())->assertSessionHasErrors('default_room_type');
        $this->put('/settings/reservation-options', ['tab' => 'general', 'default_room_type' => 'TEK', 'default_rate_code' => 'ZTEK'] + $this->general())->assertSessionHasNoErrors();
        $this->get('/reservations/new')->assertSee('<option value="'.$type.'" selected', false)->assertSee('<option value="'.$rate.'" data-code="ZTEK" selected', false);
        $other = $this->id('pms_rate_codes', 'BAR');
        $this->get('/reservations/new?rate='.$other)->assertSee('<option value="'.$other.'" data-code="BAR" selected', false);   // seçilen fiyat öncelikli
    }

    private function general(): array
    {
        return ['check_in_time' => '14:00', 'check_out_time' => '12:00', 'day_use_check_in_time' => '14:00', 'day_use_check_out_time' => '18:00'];
    }

    public function test_only_room_of_a_type_is_assigned_when_the_option_is_on(): void
    {
        [$type, $rate] = $this->single();
        $this->book($type, $rate, ['arrival_date' => '05.12.2026', 'departure_date' => '06.12.2026'])->assertSessionHasNoErrors();
        $this->assertNull($this->last()->room_id);   // kapalı: önceki davranış
        $this->set(['assign_only_room' => true]);
        $this->book($type, $rate)->assertSessionHasNoErrors();
        $this->assertSame('TEK1', $this->last()->room->number);
        DB::table('pms_rooms')->insert(['property_id' => $this->property, 'room_type_id' => $type, 'number' => 'TEK2']);
        $this->book($type, $rate, ['arrival_date' => '20.12.2026', 'departure_date' => '21.12.2026'])->assertSessionHasNoErrors();
        $this->assertNull($this->last()->room_id);   // iki oda: atanmaz
    }

    public function test_in_house_room_move_needs_a_reason_when_mandatory(): void
    {
        $r = $this->res('Yılmaz');   // içeride 1102
        $target = DB::table('pms_rooms')->where('room_type_id', $r->room_type_id)->where('fo_status', 'vacant')->whereNull('current_reservation_id')->where('id', '<>', $r->room_id)->orderBy('number')->value('id');
        $this->set(['room_move_reason_mandatory' => true]);
        $move = ['room_id' => $target, 'arrival_date' => $r->arrival_date->toDateString(), 'departure_date' => $r->departure_date->toDateString()];
        $this->post("/room-rack/{$r->id}/move", $move)->assertSessionHas('rack_confirm', fn ($c) => $c['kind'] === 'reason' && count($c['reasons']) > 0);
        $this->assertSame((int) $r->room_id, (int) $r->fresh()->room_id);
        $this->withSession(['rack_confirm' => session('rack_confirm')])->get('/room-rack')->assertOk()->assertSee('data-move-reason', false);
        $reason = $this->id('pms_reason_codes', 'GUEST');
        $this->post("/room-rack/{$r->id}/move", $move + ['room_move_reason_id' => $reason])->assertSessionHas('status');
        $this->assertSame((int) $target, (int) $r->fresh()->room_id);
        $this->assertSame($reason, (int) DB::table('pms_reservation_room_moves')->where('reservation_id', $r->id)->latest('id')->value('reason_code_id'));
        app(ReservationService::class)->assignRoom($this->res('Öztürk'), $this->res('Öztürk')->room, null);   // içeride olmayan etkilenmez
    }

    public function test_billing_opens_and_credit_card_is_asked_after_check_in(): void
    {
        $r = $this->res('Öztürk');
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);
        DB::table('pms_reservations')->where('id', $r->id)->update(['payment_token_id' => null]);
        $this->set(['show_billing_after_check_in' => true, 'ask_credit_card_at_check_in' => true]);
        $this->from('/reservations')->post("/reservations/{$r->id}/check-in")->assertRedirect(route('billing.reservation', $r))
            ->assertSessionHas('alerts', fn ($a) => in_array(__('pms.opt.no_credit_card'), $a, true));
    }

    public function test_check_in_returns_to_the_navigator_by_default(): void
    {
        $r = $this->res('Öztürk');
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);
        $this->from('/reservations')->post("/reservations/{$r->id}/check-in")->assertRedirect('/reservations');
        $this->assertFalse(in_array(__('pms.opt.no_credit_card'), (array) session('alerts'), true));
    }

    public function test_linked_guest_documents_age_and_children_rules(): void
    {
        $r = $this->res('Öztürk');
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);
        DB::table('pms_reservations')->where('id', $r->id)->update(['adults' => 1, 'children' => 1]);
        DB::table('pms_profiles')->where('id', $r->profile_id)->update(['birth_date' => '1980-01-01', 'birth_place' => 'İzmir', 'nationality_code' => 'TR']);
        $refused = function (string $text) use ($r) {
            try {
                app(ReservationService::class)->checkIn($r->fresh(), null, true);
            } catch (ReservationException $e) {
                return $this->assertStringContainsString($text, $e->getMessage());
            }
            $this->fail('giriş reddedilmeliydi: '.$text);
        };
        // Alt seçenekler üst seçenek kapalıyken geçersizdir
        $this->set(['match_children_number' => true, 'guest_documents_warn' => true, 'guest_documents_deny_check_in' => true, 'guest_age_warn' => true, 'guest_age_deny_check_in' => true]);
        $this->post("/reservations/{$r->id}/guests", ['last_name' => 'Küçük', 'role' => 'child', 'duplicates_confirmed' => 1])->assertSessionHas('status')->assertSessionHas('warning', []);
        $guest = DB::table('pms_reservation_guests')->where('reservation_id', $r->id)->where('role', 'child');
        $this->set(['adults_match_linked_guests' => true, 'show_guest_age' => true]);
        $refused('Küçük');
        $refused('Age of accompanying guest');
        DB::table('pms_reservations')->where('id', $r->id)->update(['children' => 2]);
        $refused('(3)');   // 1 yetişkin + 2 çocuk, bağlı 2
        DB::table('pms_reservations')->where('id', $r->id)->update(['children' => 1]);
        DB::table('pms_profiles')->where('id', $guest->value('profile_id'))->update(['birth_date' => '2020-01-01', 'birth_place' => 'İzmir', 'nationality_code' => 'TR']);
        $guest->update(['age' => 6]);
        app(ReservationService::class)->checkIn($r->fresh(), null, true);
        $this->assertSame('in_house', $r->fresh()->status);
    }

    public function test_dependent_options_are_shown_under_their_parent(): void
    {
        $this->get('/settings/reservation-options?tab=guests')->assertOk()->assertSee('data-show-when="adults_match_linked_guests"', false)->assertSee('Deny check in if age is not entered');
    }
}
