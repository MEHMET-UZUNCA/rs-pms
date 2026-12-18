<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class ReservationCardTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'last_name' => 'Kara', 'first_name' => 'Deniz', 'nationality_code' => 'TR', 'phone' => '+90 533 000 00 99', 'email' => 'deniz@example.com',
            'arrival_date' => '+3', 'departure_date' => '+6', 'adults' => 2, 'children' => 1,
            'room_type_id' => $this->id('pms_room_types', 'YMF'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'manual_amount' => '4500', 'manual_reason_code_id' => $this->rateReason(),
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'credit_card', 'room_charges_allowed' => '1',
            'guest_comments' => 'Deniz manzaralı oda istiyor',
        ], $override);
    }

    public function test_card_shows_ten_tabs_with_fidelio_shortcuts(): void
    {
        $html = $this->actingAs($this->user)->get('/reservations/new')->assertOk()->getContent();
        foreach (['Reservation', 'Inventory', 'Profiles', 'Packages', 'Rate Grid', 'Features', 'Credit Card', 'Fixed Charges', 'Notes', 'Meal Plan'] as $tab) {
            $this->assertStringContainsString($tab, $html);
        }
        foreach (range(0, 9) as $key) {
            $this->assertStringContainsString('data-hotkey="alt+'.$key.'"', $html);   // SORU-15
        }
        $this->assertStringContainsString('value="01.12.2026"', $html);   // yeni kartta geliş = iş günü
        $this->actingAs($this->user)->get('/reservations')->assertSee(route('reservations.create'), false)->assertSee('data-hotkey="ctrl+n alt+n"', false);
    }

    /** Suite8 Copy Reservation: kart "Kopyala" ile aynı misafir ve kodlarla yeni kart açılır; oda kopyalanmaz, kaydedince ayrı rezervasyon. */
    public function test_copy_reservation_prefills_new_card(): void
    {
        $src = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Öztürk'))->firstOrFail();
        $src->update(['company_profile_id' => DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'company')->value('id')]);
        $this->actingAs($this->user)->get("/reservations/{$src->id}")->assertOk()->assertSee(route('reservations.create', ['copy' => $src->id]), false);

        $html = $this->actingAs($this->user)->get('/reservations/new?copy='.$src->id.'&arrival=10.12.2026')->assertOk()->getContent();
        $this->assertStringContainsString('name="profile_id" value="'.$src->profile_id.'"', $html);
        $this->assertMatchesRegularExpression('/data-profile-chosen>'.preg_quote($src->profile->display_name, '/').'</', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$src->rate_code_id.'"[^>]*selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$src->company_profile_id.'"[^>]*selected/', $html);
        $this->assertStringContainsString('value="'.CarbonImmutable::parse('2026-12-10')->addDays($src->nights)->format('d.m.Y').'"', $html);   // aynı gece sayısı

        // Başka otelin rezervasyonu kopyalanmaz
        $this->actingAs($this->user)->get('/reservations/new?copy=999999')->assertOk()->assertSee('name="profile_id" value=""', false);
    }

    public function test_new_reservation_with_new_guest_and_fidelio_dates(): void
    {
        $this->actingAs($this->user)->post('/reservations', $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Kara'))->firstOrFail();
        $this->assertSame(['2026-12-04', '2026-12-07', 3, 2, 1], [$r->arrival_date->toDateString(), $r->departure_date->toDateString(), $r->nights, $r->adults, $r->children]);
        $this->assertSame('Kara, Deniz', $r->profile->display_name);
        $this->assertSame(['+90 533 000 00 99', 'deniz@example.com'], $r->profile->communications()->orderBy('id')->pluck('value')->all());
        $this->assertSame(3, $r->nightRows()->count());
        $this->assertSame(13500.0, (float) $r->total_room_amount);
        $this->assertSame('credit_card', $r->guarantee_type);
        $this->assertSame('confirmed', $r->status);

        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()
            ->assertSee('Kara, Deniz')->assertSee('04.12.2026')->assertSee('4.500,00')->assertSee('Deniz manzaralı oda istiyor');
    }

    public function test_existing_profile_is_found_and_reused(): void
    {
        $this->actingAs($this->user)->getJson('/reservations/profiles?q=yıl')->assertOk()->assertJsonFragment(['display_name' => 'Yılmaz, Ahmet']);
        $this->actingAs($this->user)->getJson('/reservations/profiles?q=Örnek&type=company')->assertJsonFragment(['display_name' => 'Örnek Holding A.Ş.']);

        $profile = DB::table('pms_profiles')->where('display_name', 'Yılmaz, Ahmet')->value('id');
        $before = DB::table('pms_profiles')->count();
        $this->actingAs($this->user)->post('/reservations', $this->payload(['profile_id' => $profile, 'last_name' => '']))->assertSessionHasNoErrors();
        $this->assertSame($before, DB::table('pms_profiles')->count());
        $this->assertSame(2, Reservation::where('profile_id', $profile)->count());
    }

    public function test_edit_changes_dates_room_and_rate_keeping_rules(): void
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // +2, 4 gece, ESU, oda yok
        $room = DB::table('pms_rooms')->where('number', '2509')->value('id');
        $this->actingAs($this->user)->put("/reservations/{$r->id}", $this->payload([
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->arrival_date->addDays(5)->format('d.m.Y'),
            'room_type_id' => $r->room_type_id, 'room_id' => $room, 'adults' => 2, 'children' => 2, 'manual_amount' => '7000', 'manual_reason_code_id' => $this->rateReason(),
        ]))->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame(5, $r->nights);
        $this->assertSame((int) $room, (int) $r->room_id);
        $this->assertSame(5, $r->nightRows()->where('room_id', $room)->count());
        $this->assertSame(35000.0, (float) $r->total_room_amount);

        // Dolu odaya atama kuralı servisten gelir
        $occupied = DB::table('pms_rooms')->where('number', '2410')->value('id');   // Müller içeride
        $this->actingAs($this->user)->put("/reservations/{$r->id}", $this->payload([
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'room_type_id' => $r->room_type_id, 'room_id' => $occupied,
        ]))->assertSessionHasErrors('reservation');
    }

    /** HATA-115: kartın Packages sekmesinde ek paket ekle / kaldır. */
    public function test_add_on_packages_on_card(): void
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $spa = DB::table('pms_packages')->insertGetId(['property_id' => $r->property_id, 'code' => 'SPAX', 'name' => 'Spa paketi', 'type' => 'addon', 'posting_rhythm' => 'once', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $spa, 'transaction_code_id' => $this->id('pms_transaction_codes', '110'), 'calc' => 'per_room', 'amount_adult' => 300, 'amount_child' => 0]);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()->assertSee('data-addon-packages', false)->assertSee('SPAX Spa paketi')->assertSee('No add-on packages on this reservation.');

        $add = fn (array $o) => $this->actingAs($this->user)->post("/reservations/{$r->id}/packages", array_merge([
            'package_id' => $spa, 'quantity' => '2', 'date_from' => $r->arrival_date->format('d.m.Y'), 'date_to' => $r->departure_date->subDay()->format('d.m.Y'), 'amount_override' => '',
        ], $o));
        $add(['date_to' => $r->departure_date->format('d.m.Y')])->assertSessionHas('error');   // çıkış gecesi konaklama dışında
        $add(['package_id' => 999999])->assertSessionHasErrors('package_id');
        $add([])->assertSessionHas('status')->assertSessionHasNoErrors();
        $row = DB::table('pms_reservation_packages')->where('reservation_id', $r->id)->sole();
        $this->assertSame([2, null], [(int) $row->quantity, $row->amount_override]);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('data-addon-row="'.$row->id.'"', false)->assertSee('Once');
        $this->actingAs($this->user)->delete("/reservations/{$r->id}/packages/{$row->id}")->assertRedirect();
        $this->assertSame(0, DB::table('pms_reservation_packages')->where('reservation_id', $r->id)->count());
    }

    public function test_fixed_charges_tab_and_late_check_out(): void
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // +2, 4 gece
        $code = $this->id('pms_transaction_codes', '110');
        $html = $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertOk()->getContent();
        $this->assertStringContainsString('New fixed charge', $html);
        $this->assertStringContainsString('No fixed charges.', $html);

        $add = fn (array $o) => $this->actingAs($this->user)->post("/reservations/{$r->id}/fixed-charges", array_merge([
            'transaction_code_id' => $code, 'description' => 'Parking', 'quantity' => '1', 'amount' => '75,50', 'frequency' => 'daily',
            'date_from' => $r->arrival_date->format('d.m.Y'), 'date_to' => $r->departure_date->subDay()->format('d.m.Y'), 'folio_window' => '2',
        ], $o));
        $add([])->assertSessionHas('status')->assertSessionHasNoErrors();
        $add(['date_to' => $r->departure_date->format('d.m.Y')])->assertSessionHas('error');                 // çıkış gecesi konaklama dışında
        $add(['transaction_code_id' => $this->id('pms_transaction_codes', '900')])->assertSessionHasErrors('transaction_code_id');   // ödeme kodu
        $add(['amount' => '0'])->assertSessionHasErrors('amount');

        $fc = DB::table('pms_fixed_charges')->where('reservation_id', $r->id)->sole();
        $this->assertSame([75.5, 'daily', 2], [(float) $fc->amount, $fc->frequency, (int) $fc->folio_window]);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('Parking')->assertSee('75,50');
        $this->actingAs($this->user)->delete("/reservations/{$r->id}/fixed-charges/{$fc->id}")->assertRedirect();
        $this->assertSame(0, DB::table('pms_fixed_charges')->where('reservation_id', $r->id)->count());

        // Geliş / çıkış saati: çıkış saati seçenekteki saatten (12:00) sonraysa Late C/O
        $this->actingAs($this->user)->put("/reservations/{$r->id}", $this->payload([
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'room_type_id' => $r->room_type_id,
            'eta' => '16:30', 'etd' => '15:00',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(['16:30', '15:00'], [substr((string) $r->fresh()->eta, 0, 5), substr((string) $r->fresh()->etd, 0, 5)]);
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('Late C/O');
    }

    public function test_validation_and_closed_reservations(): void
    {
        $this->actingAs($this->user)->post('/reservations', $this->payload(['last_name' => '', 'departure_date' => '-1']))
            ->assertSessionHasErrors(['last_name', 'departure_date']);

        $done = Reservation::where('status', 'checked_out')->firstOrFail();
        $this->actingAs($this->user)->get("/reservations/{$done->id}")->assertOk()->assertDontSee('data-hotkey="f10 ctrl+enter"', false);
    }

    public function test_permission_and_turkish_card(): void
    {
        $this->user->update(['locale' => 'tr']);
        $this->actingAs($this->user)->get('/reservations/new')->assertSee('Gece fiyatları')->assertSee('Yemek planı')->assertSee('Yeni rezervasyon');

        $viewer = User::create(['username' => 'V', 'name' => 'V', 'email' => 'v@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $role = DB::table('pms_roles')->insertGetId(['code' => 'viewer', 'name' => 'Görüntüleme']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', 'reservations.view')->value('id')]);
        DB::table('pms_user_properties')->insert(['user_id' => $viewer->id, 'property_id' => $this->property, 'role_id' => $role]);
        $this->actingAs($viewer)->get('/reservations')->assertOk()->assertDontSee(route('reservations.create'), false);
        $this->actingAs($viewer)->get('/reservations/new')->assertForbidden();
    }
}
