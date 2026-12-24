<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Fatura talimatıyla yönlendirme (Routing), bakiyeli check-out → hesap, 0 tutarlı kayıtlar, arrangement, günlük bakım. */
class RoutingAndCheckoutTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function guest(string $room = '1102'): Reservation
    {
        return Reservation::whereHas('room', fn ($q) => $q->where('number', $room))->where('status', 'in_house')->firstOrFail();
    }

    private function tc(string $code): TransactionCode
    {
        return TransactionCode::where('property_id', $this->property)->where('code', $code)->firstOrFail();
    }

    public function test_billing_instruction_routes_listed_department_codes_to_window_two(): void
    {
        $r = $this->guest();
        $hb = DB::table('pms_billing_instruction_codes')->where('code', 'HB')->value('id');   // 130, 110, 100
        $this->actingAs($this->user)->post("/reservations/{$r->id}/routing", ['billing_instruction_code_id' => $hb, 'target_type' => 'window', 'target_window' => 2])
            ->assertSessionHas('status');
        $this->actingAs($this->user)->get('/reservations/'.$r->id)->assertOk()->assertSee('data-routing', false)->assertSee('Half Board (130, 110, 100)');

        $w1 = Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        $postings = app(PostingService::class);
        $dinner = $postings->charge($w1, $this->tc('130'), 250);
        $tel = $postings->charge($w1, $this->tc('400'), 40);
        $this->assertSame(2, (int) Folio::find($dinner->folio_id)->window);   // talimattaki kod → 2. pencere
        $this->assertSame(1, (int) Folio::find($tel->folio_id)->window);      // talimatta olmayan kod 1. pencerede kalır

        $rule = DB::table('pms_routing_rules')->where('source_reservation_id', $r->id)->value('id');
        $this->actingAs($this->user)->delete("/reservations/{$r->id}/routing/{$rule}")->assertSessionHas('status');
        $this->assertSame(1, (int) Folio::find($postings->charge($w1, $this->tc('130'), 10)->folio_id)->window);
    }

    /** HATA-113: başka misafirin harcamaları yönlendirilen misafirin çıkışında uyarı; çıkıştan sonra harcamalar kaynağın folyosunda kalır. */
    public function test_check_out_warns_about_incoming_routing(): void
    {
        $source = $this->guest('1102');
        $target = $this->guest('1103');
        $this->actingAs($this->user)->post("/reservations/{$source->id}/routing", ['code' => '130', 'target_type' => 'reservation', 'target' => $target->confirmation_number])
            ->assertSessionHas('status');
        $w1 = Folio::where('reservation_id', $source->id)->where('window', 1)->firstOrFail();
        $this->assertSame((int) $target->id, (int) Folio::find(app(PostingService::class)->charge($w1, $this->tc('130'), 50)->folio_id)->reservation_id);

        $msg = __('pms.opt.routing_incoming', ['room' => '1102', 'name' => $source->profile->display_name, 'no' => $source->confirmation_number]);
        $this->actingAs($this->user)->post("/folios/reservations/{$target->id}/check-out", ['to_account' => 1])
            ->assertSessionHas('alerts', fn ($a) => in_array($msg, $a, true));
        $this->assertSame('in_house', $target->fresh()->status);
        $this->actingAs($this->user)->post("/folios/reservations/{$target->id}/check-out", ['to_account' => 1, 'alerts_seen' => 1])->assertSessionHas('status');
        $this->assertSame('checked_out', $target->fresh()->status);
        $this->assertSame((int) $source->id, (int) Folio::find(app(PostingService::class)->charge($w1, $this->tc('130'), 20)->folio_id)->reservation_id);
    }

    public function test_check_out_with_balance_moves_it_to_a_new_account(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Europe/Nicosia'));   // resmî çıkış saatinden önce
        $r = $this->guest();
        $w1 = Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->charge($w1, $this->tc('400'), 75);
        $balance = (float) $r->folios()->where('status', 'open')->sum('balance');
        $this->assertGreaterThan(0, $balance);
        $this->actingAs($this->user)->get("/folios/reservations/{$r->id}")->assertOk()->assertSee('data-to-account', false);

        $this->actingAs($this->user)->post("/folios/reservations/{$r->id}/check-out", ['to_account' => 1])->assertSessionHas('status');
        $r->refresh();
        $this->assertSame('checked_out', $r->status);
        $account = Folio::whereNull('reservation_id')->where('payee_profile_id', $r->profile_id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta($balance, (float) $account->balance, 0.001);
        $this->assertSame(0.0, (float) $r->folios()->sum('balance'));

        GlobalSettings::save($this->property, 'billing', ['auto_fa_on_checkout' => false], null);   // kapalıysa eski kural: bakiye varken çıkış yok
        $other = $this->guest('1103');
        $w = Folio::where('reservation_id', $other->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->charge($w, $this->tc('400'), 10);
        $this->actingAs($this->user)->post("/folios/reservations/{$other->id}/check-out", ['to_account' => 1])->assertSessionHas('error');
    }

    /** docs/29: çıkış saati uyarısından sonra "yine de" formu bakiyeyi hesaba aktarma seçimini taşır */
    public function test_late_check_out_confirmation_keeps_the_move_to_account_choice(): void
    {
        $r = $this->guest();
        DB::table('pms_reservations')->where('id', $r->id)->update(['departure_date' => '2026-12-01']);
        app(PostingService::class)->charge(Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail(), $this->tc('400'), 75);
        $url = "/folios/reservations/{$r->id}/check-out";
        $this->actingAs($this->user)->post($url, ['to_account' => 1])->assertSessionHas('alerts')->assertSessionHas('alerts_fields', ['to_account' => 1]);
        $this->assertSame('in_house', $r->fresh()->status);
        $this->actingAs($this->user)->post($url, ['to_account' => 1, 'alerts_seen' => 1])->assertSessionHas('status');
        $this->assertSame('checked_out', $r->fresh()->status);
    }

    public function test_zero_postings_hidden_unless_setting_on(): void
    {
        $r = $this->guest();
        $w1 = Folio::where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->charge($w1, $this->tc('400'), 0, 1, 'Zero call test');
        $this->actingAs($this->user)->get("/folios/reservations/{$r->id}")->assertDontSee('Zero call test');
        GlobalSettings::save($this->property, 'billing', ['show_zero_postings' => true], null);
        $this->actingAs($this->user)->get("/folios/reservations/{$r->id}")->assertSee('Zero call test');
    }

    public function test_arrangement_codes_inferred_and_room_status_mapping_editable(): void
    {
        $this->assertSame('ACC', $this->tc('100')->arrangement_code);
        $this->assertSame('EXT', $this->tc('400')->arrangement_code);
        $this->assertSame('CL', TransactionCode::where('property_id', $this->property)->where('payment_kind', 'city_ledger')->value('arrangement_code'));

        $pbx = DB::table('pms_pbx_interfaces')->where('kind', 'pbx')->first();
        DB::table('pms_pbx_rights')->where('kind', 'rs')->where('code', 'CL3')->update(['code' => 'INS3']);   // otel: RS 3 = kontrol edildi
        app(PbxService::class)->handle($pbx, new FiasRecord('RE', ['RN' => '1101', 'RS' => '3']));
        $this->assertSame('inspected', DB::table('pms_rooms')->where('number', '1101')->value('hk_status'));
    }

    public function test_daily_housekeeping_deletes_old_logs_and_never_touches_guests(): void
    {
        DB::table('pms_audit_logs')->insert(['property_id' => $this->property, 'auditable_type' => 'x', 'auditable_id' => 1, 'action' => 'updated', 'created_at' => now()->subDays(1200)]);
        $old = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Old, Guest', 'status' => 'active',
            'created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400)]);
        $this->artisan('pms:daily-housekeeping')->assertSuccessful();
        $this->assertSame(0, DB::table('pms_audit_logs')->where('created_at', '<', now()->subDays(999))->count());
        $this->assertSame('active', DB::table('pms_profiles')->where('id', $old)->value('status'));   // otel kararı: kimse pasife alınmaz
        $this->assertSame('active', DB::table('pms_profiles')->where('id', $this->guest()->profile_id)->value('status'));   // içerideki misafir değil
    }
}
