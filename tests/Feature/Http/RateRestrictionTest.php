<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateRestrictionService;
use App\Domain\Reservations\Services\BookingRules;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 6: günlük fiyat kısıtlamaları (Suite8 Rate Restrictions) — toplu giriş, takvim, kart (uyarı + yetkiliye "yine de kaydet"), hızlı sorgu, web API. */
class RateRestrictionTest extends DomainTestCase
{
    private User $admin;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->flatRate('BAR', 5000);   // HATA-95: kart elle fiyatı yetki ister; fiyat koddan
        $this->admin = $this->user('ADMIN', 'admin');
        $this->clerk = $this->user('KATIP', 'FOA');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function restrict(array $data)
    {
        return $this->actingAs($this->admin)->post('/settings/rate-restrictions', $data + ['weekdays' => range(1, 7), 'action' => 'apply']);
    }

    private function book(User $user, array $extra = [])
    {
        return $this->actingAs($user)->post('/reservations', array_merge([
            'last_name' => 'Kisit', 'first_name' => 'Test', 'arrival_date' => '05.12.2026', 'departure_date' => '07.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YSU'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ], $extra));
    }

    private function saved(): bool
    {
        return DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Kisit')->exists();
    }

    public function test_bulk_entry_with_weekdays_calendar_and_clear(): void
    {
        $bar = $this->id('pms_rate_codes', 'BAR');
        // 07.12.2026 Pazartesi … 13.12.2026 Pazar: yalnız Cumartesi / Pazar kapalı
        $this->restrict(['from' => '07.12.2026', 'to' => '13.12.2026', 'weekdays' => [6, 7], 'rate_code_id' => $bar, 'is_closed' => '1', 'min_los' => '2'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', __('pms.rr.applied', ['count' => 2]));
        $this->assertEqualsCanonicalizing(['2026-12-12', '2026-12-13'], DB::table('pms_rate_restrictions')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        // aynı kapsam yeniden yazılınca satır çoğalmaz, değer değişir
        $this->restrict(['from' => '12.12.2026', 'to' => '12.12.2026', 'rate_code_id' => $bar, 'closed_to_arrival' => '1'])->assertSessionHasNoErrors();
        $row = DB::table('pms_rate_restrictions')->where('date', '2026-12-12')->get();
        $this->assertCount(1, $row);
        $this->assertSame([false, true, null], [(bool) $row[0]->is_closed, (bool) $row[0]->closed_to_arrival, $row[0]->min_los]);

        $this->actingAs($this->admin)->get('/settings/rate-restrictions?date=07.12.2026&rate_code='.$bar)->assertOk()
            ->assertSee('data-restriction="0:2026-12-13"', false)->assertSee('CTA');
        $this->actingAs($this->admin)->get('/settings/rate-restrictions?date=07.12.2026')->assertOk()->assertDontSee('data-restriction="0:2026-12-13"', false);   // bütün kodlar kapsamı boş

        $this->restrict(['from' => '01.11.2026', 'to' => '02.11.2026'])->assertSessionHasErrors('from');   // geçmiş
        $this->restrict(['from' => '10.12.2026', 'to' => '11.12.2026', 'min_los' => '5', 'max_los' => '3'])->assertSessionHasErrors('max_los');
        $this->actingAs($this->clerk)->get('/settings/rate-restrictions')->assertForbidden();

        // ileti silinen satır sayısını verir (kısıtlaması olmayan gün sayılmaz)
        $rows = DB::table('pms_rate_restrictions')->where('rate_code_id', $bar)->whereBetween('date', ['2026-12-07', '2026-12-13'])->count();
        $this->assertLessThan(7, $rows);
        $this->restrict(['from' => '07.12.2026', 'to' => '13.12.2026', 'rate_code_id' => $bar, 'action' => 'clear'])->assertSessionHas('status', __('pms.rr.cleared', ['count' => $rows]));
        $this->assertSame(0, DB::table('pms_rate_restrictions')->count());
    }

    public function test_card_blocks_restricted_stay_and_supervisor_saves_anyway(): void
    {
        // bütün kodlar, yalnız YSU: 06.12 kapalı
        $this->restrict(['from' => '06.12.2026', 'to' => '06.12.2026', 'room_type_id' => $this->id('pms_room_types', 'YSU'), 'is_closed' => '1']);
        $this->book($this->clerk)->assertSessionHasErrors(['reservation' => '⚑ '.__('pms.rules.not_sellable_denied', ['code' => 'BAR', 'reasons' => __('pms.rr.err_closed', ['dates' => '06.12.2026'])])]);
        $this->assertFalse($this->saved());
        $this->book($this->clerk, ['room_type_id' => $this->id('pms_room_types', 'YMF'), 'last_name' => 'Baska'])->assertSessionHasNoErrors();   // başka tip satılır

        // geliş gününe CTA ve en az 3 gece; ayrılış gününe CTD
        DB::table('pms_rate_restrictions')->delete();
        $this->restrict(['from' => '05.12.2026', 'to' => '05.12.2026', 'closed_to_arrival' => '1', 'min_los' => '3']);
        $this->restrict(['from' => '07.12.2026', 'to' => '07.12.2026', 'closed_to_departure' => '1']);
        $issues = implode('; ', [__('pms.rr.err_cta', ['date' => '05.12.2026']), __('pms.rr.err_ctd', ['date' => '07.12.2026']),
            __('pms.rr.err_min_los', ['n' => 3, 'date' => '05.12.2026'])]);
        $fom = $this->user('AMIR', 'FOM');
        $this->book($fom)->assertSessionHasErrors(['reservation' => '⚑ '.__('pms.rules.not_sellable', ['code' => 'BAR', 'reasons' => $issues])])->assertSessionHas('rate_rule', true);
        $this->book($fom, ['rate_override' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($this->saved());
        $log = DB::table('pms_audit_logs')->where('action', 'rate_rules_override')->sole();   // Suite8 gibi yetkili geçiş denetimde
        $this->assertSame([(int) $fom->id, 'BAR', 3], [(int) $log->user_id, json_decode($log->new_values, true)['rate_code'], count(json_decode($log->new_values, true)['issues'])]);

        // hızlı rezervasyon (fiyat sorgusu) kısıtlamayı gösterir
        $this->actingAs($this->clerk)->get('/quick-reservation?gelis=05.12.2026&gece=2&fiyat='.$this->id('pms_rate_codes', 'BAR'))->assertOk()->assertSee('data-quick-restricted', false);
    }

    /** Türetilmiş fiyat kodu, üst kodun kısıtlamasını miras alır; kendi satırı varsa o gün üst kodunki geçmez (override). */
    public function test_derived_rate_inherits_base_restrictions_unless_overridden(): void
    {
        $bar = RateCode::where('code', 'BAR')->firstOrFail();
        $derived = $bar->replicate(['legacy_id'])->fill(['code' => 'BARD', 'name' => 'BAR -10', 'parent_rate_code_id' => $bar->id, 'derive_type' => 'percent', 'derive_value' => -10]);
        $derived->save();
        $type = $this->id('pms_room_types', 'YSU');
        $this->restrict(['from' => '05.12.2026', 'to' => '05.12.2026', 'rate_code_id' => $bar->id, 'closed_to_arrival' => '1'])->assertSessionHasNoErrors();
        $rules = app(BookingRules::class);
        $bd = CarbonImmutable::parse('2026-12-01');
        $issues = fn (RateCode $r, string $arrival) => app(RateRestrictionService::class)
            ->issues($this->property, $r->id, $type, $bd, CarbonImmutable::parse($arrival), CarbonImmutable::parse($arrival)->addDays(2));
        $this->assertNotSame([], $issues($derived, '2026-12-05'));                    // üst kodun CTA'sı türetilmiş koda da geçer
        $this->assertFalse($rules->sellable($derived->fresh(), $bd, CarbonImmutable::parse('2026-12-05'), 2, $type));
        $this->assertSame([], $issues($derived, '2026-12-06'));

        // Türetilmiş kodun o gün kendi satırı (yalnız en az gece) üst kodun CTA'sını geçersiz kılar
        $this->restrict(['from' => '05.12.2026', 'to' => '05.12.2026', 'rate_code_id' => $derived->id, 'min_los' => '2'])->assertSessionHasNoErrors();
        $this->assertSame([], $issues($derived, '2026-12-05'));
        $this->assertNotSame([], $issues($bar, '2026-12-05'));
    }

    public function test_web_api_respects_restrictions(): void
    {
        Artisan::call('pms:api-client', ['name' => 'Web sitesi']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);
        $rate = RateCode::where('code', '27IND')->firstOrFail();
        $rate->update(['is_public' => true, 'valid_from' => '2026-01-01', 'valid_to' => '2027-12-31']);
        $amount = DB::table('pms_rate_amounts')->insertGetId(['rate_code_id' => $rate->id, 'date_from' => '2026-12-01', 'date_to' => '2027-12-31', 'weekdays' => 127,
            'price_1' => 620, 'price_2' => 640, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['YMF', 'YMT'] as $code) {
            DB::table('pms_rate_amount_room_types')->insert(['rate_amount_id' => $amount, 'room_type_id' => $this->id('pms_room_types', $code)]);
        }
        $api = fn (string $uri) => $this->withHeader('Authorization', 'Bearer '.$m[1])->getJson('/api/v1'.$uri);
        $types = fn () => collect($api('/availability?arrival=2026-12-10&departure=2026-12-12&adults=2')->assertOk()->json('data'))->pluck('room_type')->sort()->values()->all();
        $this->assertSame(['YMF', 'YMT'], $types());

        $this->restrict(['from' => '11.12.2026', 'to' => '11.12.2026', 'rate_code_id' => $rate->id, 'room_type_id' => $this->id('pms_room_types', 'YMF'), 'is_closed' => '1']);
        $this->assertSame(['YMT'], $types());

        ReservationOptions::save($this->property, ['web_reservation_type' => 'GTD', 'web_market' => 'IND', 'web_source' => 'DIR'], null);
        $this->withHeader('Authorization', 'Bearer '.$m[1])->postJson('/api/v1/reservations', ['external_reference' => 'W-77', 'arrival' => '2026-12-10', 'departure' => '2026-12-12',
            'adults' => 2, 'room_type' => 'YMF', 'rate_code' => '27IND', 'guest' => ['last_name' => 'Weber', 'email' => 'w@example.com']])
            ->assertStatus(409)->assertJsonPath('error', 'not_sellable');
    }

    /** HATA-141, Varsayılan (Suite8): Room Rack sürükle / uzat da kısıtlamaya uyar; yetkisiz reddedilir, yetkili onaylayıp geçer (denetim kaydı). */
    public function test_rack_date_change_respects_restrictions_and_override_right(): void
    {
        $this->book($this->clerk)->assertSessionHasNoErrors();
        $r = \App\Domain\Reservations\Models\Reservation::query()->whereHas('profile', fn ($q) => $q->where('last_name', 'Kisit'))->sole();
        $room = \App\Domain\Inventory\Models\Room::query()->where('room_type_id', $r->room_type_id)->where('is_active', true)->where('is_pseudo', false)->orderBy('number')->first();
        app(\App\Domain\Reservations\Services\ReservationService::class)->assignRoom($r, $room);
        $this->restrict(['from' => '08.12.2026', 'to' => '08.12.2026', 'room_type_id' => $r->room_type_id, 'is_closed' => '1']);
        $move = fn (User $u, array $extra = []) => $this->actingAs($u)->post("/room-rack/{$r->id}/move", ['room_id' => $room->id, 'arrival_date' => '2026-12-06', 'departure_date' => '2026-12-09'] + $extra);
        $issue = __('pms.rr.err_closed', ['dates' => '08.12.2026']);

        $move($this->clerk, ['rate_override' => 1])->assertSessionHas('error', '⚑ '.__('pms.rules.not_sellable_denied', ['code' => 'BAR', 'reasons' => $issue]))
            ->assertSessionMissing('rack_confirm');   // yetkisizin işareti yok sayılır
        $this->assertSame(['2026-12-05', '2026-12-07'], [$r->fresh()->arrival_date->toDateString(), $r->fresh()->departure_date->toDateString()]);

        $fom = $this->user('AMIR', 'FOM');
        $move($fom)->assertSessionHas('rack_confirm', fn ($c) => $c['kind'] === 'rate' && $c['fields']['rate_override'] === 1
            && $c['message'] === __('pms.rules.not_sellable', ['code' => 'BAR', 'reasons' => $issue]));
        $this->assertSame('2026-12-05', $r->fresh()->arrival_date->toDateString());
        $move($fom, ['rate_override' => 1])->assertSessionHas('status');
        $this->assertSame(['2026-12-06', '2026-12-09'], [$r->fresh()->arrival_date->toDateString(), $r->fresh()->departure_date->toDateString()]);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'rate_rules_override')->count());

        // Kart da aynı kuralı servis üzerinden uygular (tarih değişikliği): yetkisiz reddedilir
        DB::table('pms_rate_restrictions')->delete();
        $this->restrict(['from' => '10.12.2026', 'to' => '10.12.2026', 'room_type_id' => $r->room_type_id, 'is_closed' => '1']);
        $this->actingAs($this->clerk);
        $this->expectException(\App\Domain\Reservations\Exceptions\ReservationException::class);
        app(\App\Domain\Reservations\Services\ReservationService::class)->changeDates($r->fresh(), '2026-12-06', '2026-12-11');
    }
}
