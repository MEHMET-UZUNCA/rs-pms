<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\EarlyLateFeeService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Early Arrival / Late Departure ücretleri (EarlyLateFeeService, docs/22). İş günü 01.12.2026, giriş 14:00, çıkış 12:00. */
class EarlyLateFeeTest extends DomainTestCase
{
    private User $admin;

    private User $clerk;

    private int $type;

    private int $rate;

    private int $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->user('ADMIN', 'admin');
        $this->clerk = $this->user('KATIP', 'FOA');   // resepsiyon: giriş / çıkış ve ücret yazma var, iki ücret yetkisi yok
        $this->type = $this->roomType('ELF', 6);
        DB::table('pms_rooms')->where('room_type_id', $this->type)->update(['hk_status' => 'inspected']);
        $this->rate = $this->rateCode('ELF');
        // Kılavuz s. 173 örneği: 1–5 saat 10–50, sonrası saat başına 10; geç ayrılış 1 saat % 10, 2 saat % 15
        $this->policy = $this->policy('STD', [['early_arrival', 'hours', 1, 10], ['early_arrival', 'hours', 2, 20], ['early_arrival', 'hours', 4, 40], ['early_arrival', 'default_hourly', null, 11],
            ['late_departure', 'hours', 1, 10, 'percent'], ['late_departure', 'hours', 2, 15, 'percent'], ['late_departure', 'hours', 3, 300], ['late_departure', 'flat', null, 25]], ['is_default' => true]);
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** @param list<array{0: string, 1: string, 2: ?int, 3: float, 4?: string}> $rules */
    private function policy(string $code, array $rules, array $extra = []): int
    {
        $id = DB::table('pms_early_late_policies')->insertGetId(['property_id' => $this->property, 'code' => $code, 'name' => $code] + $extra);
        foreach ($rules as $r) {
            DB::table('pms_early_late_policy_rules')->insert(['policy_id' => $id, 'rule_type' => $r[0], 'fee_basis' => $r[1], 'hours' => $r[2], 'amount_value' => $r[3], 'amount_type' => $r[4] ?? 'amount']);
        }

        return $id;
    }

    private function settings(array $values): void
    {
        GlobalSettings::save($this->property, 'early_late', $values + ['early_arrival_code' => '100', 'late_departure_code' => '100'], null);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Europe/Nicosia'));
    }

    /** Bugün gelen, odası atanmış rezervasyon. */
    private function arrival(int $room = 1, array $extra = []): Reservation
    {
        $id = $this->reservation($this->type, $this->rate, '2026-12-01', 1);
        DB::table('pms_reservations')->where('id', $id)->update(['room_id' => $this->room($room)] + $extra);
        DB::table('pms_reservation_nights')->where('reservation_id', $id)->update(['room_id' => $this->room($room), 'amount' => 1000]);

        return Reservation::findOrFail($id);
    }

    /** Dün gelmiş, bugün çıkacak misafir. */
    private function departure(int $room = 1, array $extra = []): Reservation
    {
        $id = $this->reservation($this->type, $this->rate, '2026-11-30', 1, 'in_house');
        DB::table('pms_reservations')->where('id', $id)->update(['room_id' => $this->room($room), 'checked_in_at' => '2026-11-30 15:00:00', 'check_in_business_date' => '2026-11-30'] + $extra);
        DB::table('pms_reservation_nights')->where('reservation_id', $id)->update(['room_id' => $this->room($room), 'amount' => 1000]);
        DB::table('pms_rooms')->where('id', $this->room($room))->update(['current_reservation_id' => $id]);

        return Reservation::findOrFail($id);
    }

    private function room(int $n): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', 'ELF'.$n)->value('id');
    }

    private function fees(Reservation $r): array
    {
        return DB::table('pms_early_late_fees')->where('reservation_id', $r->id)->orderBy('id')->get()->map(fn ($f) => [$f->type, (int) $f->hours, (float) $f->amount])->all();
    }

    private function service(): EarlyLateFeeService
    {
        return app(EarlyLateFeeService::class);
    }

    private function pay(Reservation $r): void
    {
        $folio = app(FolioService::class)->window($r->fresh(), 1);
        $cash = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->where('is_active', true)->orderBy('id')->value('id');
        $this->actingAs($this->admin)->post('/folios/payments', ['reservation_id' => $r->id, 'window' => 1, 'payment_code_id' => $cash, 'amount' => number_format((float) $folio->fresh()->balance, 2, ',', '')])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    public function test_hotel_default_is_do_nothing_and_no_fee_is_posted(): void
    {
        $this->assertSame(['none', 0, 'none', 0], [EarlyLateFeeService::action($this->property, 'early_arrival'), GlobalSettings::value($this->property, 'early_late', 'early_arrival_buffer'),
            EarlyLateFeeService::action($this->property, 'late_departure'), GlobalSettings::value($this->property, 'early_late', 'late_departure_buffer')]);
        [$in, $out] = [$this->arrival(), $this->departure(2)];
        $this->at('2026-12-01 08:00');
        $this->actingAs($this->admin)->post("/reservations/{$in->id}/check-in")->assertSessionHas('status')->assertSessionMissing('early_late_fee');
        $this->at('2026-12-01 20:00');
        $this->actingAs($this->admin)->post("/folios/reservations/{$out->id}/check-out", ['alerts_seen' => 1])->assertSessionHas('status')->assertSessionMissing('early_late_fee');
        $this->assertSame(['in_house', 'checked_out', 0], [$in->fresh()->status, $out->fresh()->status, DB::table('pms_early_late_fees')->count()]);
        $this->assertSame(0, DB::table('pms_postings')->whereIn('source', EarlyLateFeeService::SOURCES)->count());
    }

    /** @return array<string, array{string, int, int}> */
    public static function departures(): array
    {
        return ['vaktinde' => ['12:00', 0, 0], 'bir dakika' => ['12:01', 0, 1], 'kılavuz: 15 dk tampon, 12:10' => ['12:10', 15, 0], 'tampon sınırı' => ['12:15', 15, 0], 'saniye sayılmaz' => ['12:15:40', 15, 0],
            'tampon aşıldı' => ['12:16', 15, 1], 'bir saat dolmadı' => ['13:15', 15, 1], 'ikinci saat' => ['13:16', 15, 2], 'kılavuz örneği 15:00' => ['15:00', 15, 3], 'tamponsuz 13:00' => ['13:00', 0, 1], 'erken çıkış' => ['09:00', 0, 0]];
    }

    #[DataProvider('departures')]
    public function test_hours_and_buffer(string $time, int $buffer, int $hours): void
    {
        $this->settings(['late_departure_buffer' => $buffer]);
        $this->at('2026-12-01 '.$time);
        $this->assertSame($hours, $this->service()->quote($this->departure(), 'late_departure')['hours']);
    }

    public function test_amount_by_hour_rule_default_hourly_highest_below_and_flat(): void
    {
        $r = $this->arrival();
        $quote = function (string $time, string $type = 'early_arrival') use ($r) {
            $this->at('2026-12-01 '.$time);
            $q = $this->service()->quote($r, $type);

            return [$q['hours'], $q['amount']];
        };
        $this->assertSame([2, 20.0], $quote('12:00'));
        $this->assertSame([3, 33.0], $quote('11:00'));   // 3 saatin kuralı yok: 3 × varsayılan saatlik 11
        $this->assertSame([4, 40.0], $quote('10:00'));
        $this->assertSame([0, 0.0], $quote('14:00'));

        $d = $this->departure(2);
        $late = function (string $time) use ($d) {
            $this->at('2026-12-01 '.$time);

            return $this->service()->quote($d, 'late_departure')['amount'];
        };
        $this->assertSame([100.0, 150.0, 300.0, 300.0], [$late('13:00'), $late('14:00'), $late('15:00'), $late('18:00')]);   // % 10 ve % 15 konaklamadan; üstünde en yüksek kural

        $flat = $this->policy('FLAT', [['late_departure', 'flat', null, 75]]);
        DB::table('pms_reservations')->where('id', $d->id)->update(['early_late_policy_id' => $flat]);
        $d->refresh();
        $this->assertSame([75.0, 75.0], [$late('13:00'), $late('18:00')]);
        // Tabandaki saat altında kural yok, varsayılan saatlik yok: ücret yok
        $high = $this->policy('HIGH', [['late_departure', 'hours', 3, 90]]);
        DB::table('pms_reservations')->where('id', $d->id)->update(['early_late_policy_id' => $high]);
        $d->refresh();
        $this->assertSame([0.0, 90.0], [$late('13:00'), $late('15:00')]);
    }

    public function test_policy_comes_from_reservation_then_rate_code_then_group_or_individual_default(): void
    {
        [$rate, $own, $group] = [$this->policy('RATE', []), $this->policy('OWN', []), $this->policy('GRP', [], ['is_group_default' => true])];
        $r = $this->arrival();
        $this->assertSame($this->policy, $this->service()->policyId($r));
        $this->assertSame($group, $this->service()->policyId($this->arrival(2, ['group_profile_id' => $r->profile_id])));
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['early_late_policy_id' => $rate]);
        $this->assertSame($rate, $this->service()->policyId($r));
        DB::table('pms_reservations')->where('id', $r->id)->update(['early_late_policy_id' => $own]);
        $this->assertSame($own, $this->service()->policyId($r->fresh()));
    }

    public function test_after_midnight_arrival_is_not_early_and_late_checkout_after_midnight_counts(): void
    {
        $this->at('2026-12-02 01:00');   // iş günü hâlâ 01.12
        $this->assertSame(0, $this->service()->quote($this->arrival(), 'early_arrival')['hours']);
        $this->assertSame(13, $this->service()->quote($this->departure(2), 'late_departure')['hours']);
        $this->at('2026-12-09 15:00');   // iş günü takvimin gerisinde kalmış: günler ücrete dönmez
        $this->assertSame(3, $this->service()->quote($this->departure(3), 'late_departure')['hours']);
    }

    public function test_day_use_uses_day_use_times(): void
    {
        ReservationOptions::save($this->property, ['day_use_check_in_time' => '10:00', 'day_use_check_out_time' => '18:00'], null);
        $r = $this->departure(1, ['is_day_use' => true, 'arrival_date' => '2026-12-01']);
        $this->at('2026-12-01 17:00');
        $this->assertSame(0, $this->service()->quote($r, 'late_departure')['hours']);
        $this->at('2026-12-01 20:00');
        $this->assertSame(2, $this->service()->quote($r, 'late_departure')['hours']);
    }

    public function test_ask_at_check_in_opens_window_and_posts_shown_amount_once(): void
    {
        $this->settings(['early_arrival_action' => 'ask']);
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->from('/reservations')->post("/reservations/{$r->id}/check-in")->assertSessionHas('early_late_fee', fn ($f) => (float) $f['quote']['amount'] === 20.0 && $f['quote']['hours'] === 2);
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->actingAs($this->admin)->get('/reservations')->assertOk()->assertSee('data-early-late-fee="early_arrival"', false)->assertSee('Based on hours')->assertSee('2 hrs.')
            ->assertSee('Do you want to post 20,00 TRY early arrival fee?')->assertSee('Check in without fee');

        // Pencere açıkken saat ilerledi (13:01 → 1 saat, 10): görülmeyen tutar yazılmaz, yeniden sorulur
        $this->at('2026-12-01 13:01');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in", ['fee_decision' => 'post', 'fee_shown' => '20'])->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null && (float) $f['quote']['amount'] === 10.0);
        $this->assertSame(['confirmed', []], [$r->fresh()->status, $this->fees($r)]);

        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in", ['fee_decision' => 'post', 'fee_shown' => '10'])->assertSessionHas('status')->assertSessionMissing('early_late_fee');
        $this->assertSame(['in_house', [['early_arrival', 1, 10.0]]], [$r->fresh()->status, $this->fees($r)]);
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in", ['fee_decision' => 'post', 'fee_shown' => '10'])->assertSessionHas('error');   // çift tıklama
        $this->assertCount(1, $this->fees($r));
        $p = Posting::query()->where('source', 'early_arrival_fee')->sole();
        $this->assertSame(['Early Arrival (1 hrs.)', 10.0], [$p->description, (float) $p->folio->balance]);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'early_arrival_fee')->where('auditable_id', $r->id)->count());
    }

    public function test_without_rights_the_fee_must_be_posted_as_calculated(): void
    {
        $this->settings(['early_arrival_action' => 'ask']);
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->clerk)->from('/reservations')->post("/reservations/{$r->id}/check-in")->assertSessionHas('early_late_fee', fn ($f) => ! $f['can_cancel'] && ! $f['can_overwrite']);
        $this->actingAs($this->clerk)->get('/reservations')->assertSee('data-fee-must-post', false)->assertDontSee('Check in without fee')->assertDontSee('data-fee-override', false);
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/check-in", ['fee_decision' => 'skip', 'fee_shown' => '20'])->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/check-in", ['fee_decision' => 'post', 'fee_shown' => '20', 'fee_amount' => '1', 'fee_hours' => '1', 'fee_reason' => 'x'])->assertSessionHas('status');
        $this->assertSame([['early_arrival', 2, 20.0]], $this->fees($r));
    }

    public function test_the_two_rights_are_separate_and_changes_need_a_reason(): void
    {
        $this->settings(['early_arrival_action' => 'ask']);
        $role = DB::table('pms_roles')->where('code', 'FOA')->value('id');
        $grant = fn (string $code) => DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->where('code', $code)->value('id')]);
        $this->at('2026-12-01 12:00');
        [$a, $b, $c] = [$this->arrival(1), $this->arrival(2), $this->arrival(3)];

        $grant('reservations.early_late_overwrite');
        $post = fn (Reservation $r, array $data) => $this->actingAs($this->clerk->fresh())->post("/reservations/{$r->id}/check-in", $data + ['fee_shown' => '20']);
        $post($a, ['fee_decision' => 'skip'])->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);
        $post($a, ['fee_decision' => 'post', 'fee_hours' => '4'])->assertSessionHas('early_late_fee', fn ($f) => $f['input']['fee_hours'] === '4' && $f['error'] !== null);
        $post($a, ['fee_decision' => 'post', 'fee_amount' => '0', 'fee_reason' => 'x'])->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);
        $post($a, ['fee_decision' => 'post', 'fee_amount' => 'abc', 'fee_reason' => 'x'])->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);
        $this->assertSame('confirmed', $a->fresh()->status);
        $post($a, ['fee_decision' => 'post', 'fee_hours' => '4', 'fee_reason' => 'Anlaşma'])->assertSessionHas('status');
        $this->assertSame([['early_arrival', 4, 40.0]], $this->fees($a));
        $post($b, ['fee_decision' => 'post', 'fee_hourly_count' => '3', 'fee_reason' => 'Anlaşma'])->assertSessionHas('status');
        $this->assertSame([['early_arrival', 3, 33.0]], $this->fees($b));   // 3 × varsayılan saatlik

        $grant('reservations.early_late_cancel');
        $post($c, ['fee_decision' => 'skip', 'fee_reason' => 'VIP'])->assertSessionHas('status');
        $this->assertSame(['in_house', []], [$c->fresh()->status, $this->fees($c)]);
        $this->assertSame('VIP', DB::table('pms_audit_logs')->where('action', 'early_arrival_fee_skipped')->where('auditable_id', $c->id)->value('note'));
    }

    public function test_automatic_check_in_posts_without_asking_with_the_hotel_text(): void
    {
        $this->settings(['early_arrival_action' => 'automatic', 'early_arrival_text' => 'Erken giriş']);
        $r = $this->arrival();
        $this->at('2026-12-01 13:30');
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status')->assertSessionMissing('early_late_fee');
        $this->assertSame([['early_arrival', 1, 10.0]], $this->fees($r));
        $this->assertSame('Erken giriş', Posting::query()->where('source', 'early_arrival_fee')->value('description'));
    }

    public function test_missing_department_code_refuses_check_in_completely(): void
    {
        GlobalSettings::save($this->property, 'early_late', ['early_arrival_action' => 'automatic'], null);   // ekran buna izin vermez; kod sonradan kapanmış olabilir
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in")->assertSessionHas('error', fn ($m) => str_contains($m, 'department code'));
        $this->assertSame(['confirmed', 0], [$r->fresh()->status, DB::table('pms_postings')->where('source', 'early_arrival_fee')->count()]);
    }

    public function test_check_out_ask_posts_before_balance_check_and_only_once(): void
    {
        $this->settings(['late_departure_action' => 'ask', 'late_departure_buffer' => 15]);
        $r = $this->departure();
        $this->at('2026-12-01 12:10');   // kılavuz: tampon içinde soru yok
        $this->assertNull($this->service()->pending($r, 'late_departure'));
        $this->at('2026-12-01 14:30');
        $url = "/folios/reservations/{$r->id}/check-out";
        $this->actingAs($this->admin)->from("/folios/reservations/{$r->id}")->post($url)->assertSessionHas('early_late_fee', fn ($f) => (float) $f['quote']['amount'] === 300.0 && $f['mode'] === 'check_out');
        $this->assertSame(['in_house', []], [$r->fresh()->status, $this->fees($r)]);
        $this->actingAs($this->admin)->get("/folios/reservations/{$r->id}")->assertOk()->assertSee('data-early-late-fee="late_departure"', false)->assertSee('Post fee and check out');
        $this->actingAs($this->admin)->post($url, ['fee_decision' => 'post', 'fee_shown' => '300'])->assertSessionHas('error', fn ($m) => str_contains($m, 'Late departure fee posted: 300,00'));
        $this->assertSame(['in_house', [['late_departure', 3, 300.0]]], [$r->fresh()->status, $this->fees($r)]);
        $this->pay($r);
        $this->at('2026-12-01 16:00');   // ödeme sürerken geçen süre ikinci ücret getirmez
        $this->actingAs($this->admin)->post($url)->assertSessionHas('status')->assertSessionMissing('early_late_fee');
        $this->assertSame('checked_out', $r->fresh()->status);
        $this->assertCount(1, $this->fees($r));
    }

    public function test_check_out_ask_cancel_right_skips_with_one_audit_row(): void
    {
        $this->settings(['late_departure_action' => 'ask']);
        $r = $this->departure();
        $this->at('2026-12-01 14:30');
        $this->actingAs($this->admin)->post("/folios/reservations/{$r->id}/check-out", ['fee_decision' => 'skip', 'fee_shown' => '300'])->assertSessionHas('status');
        $this->assertSame(['checked_out', [], 1], [$r->fresh()->status, $this->fees($r), DB::table('pms_audit_logs')->where('action', 'late_departure_fee_skipped')->count()]);
    }

    public function test_automatic_check_out_posts_and_undo_check_out_keeps_the_fee(): void
    {
        $this->settings(['late_departure_action' => 'automatic']);
        $r = $this->departure();
        $this->at('2026-12-01 13:00');
        $url = "/folios/reservations/{$r->id}/check-out";
        $this->actingAs($this->clerk)->post($url, ['alerts_seen' => 1])->assertSessionHas('error');   // bakiye: ücret folyoda kaldı
        $this->assertSame([['late_departure', 1, 100.0]], $this->fees($r));
        $this->pay($r);
        $this->actingAs($this->clerk)->post($url, ['alerts_seen' => 1])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/undo-check-out")->assertSessionHas('warning', fn ($w) => str_contains(implode(' ', $w), '100,00'));
        $this->at('2026-12-01 18:00');
        $this->actingAs($this->clerk)->post($url, ['alerts_seen' => 1])->assertSessionHas('status');
        $this->assertCount(1, $this->fees($r));
    }

    public function test_undo_check_in_reverses_the_early_fee_and_check_in_asks_again(): void
    {
        $this->settings(['early_arrival_action' => 'automatic']);
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status');
        $this->actingAs($this->admin)->get("/reservations/{$r->id}/undo-check-in")->assertOk()->assertSee('data-early-fee', false)->assertDontSee('data-blocks-submit', false);
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/undo-check-in", ['room_status' => 'inspected'])->assertSessionHas('status')->assertSessionMissing('error');
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->assertCount(0, $this->service()->live($r, 'early_arrival'));
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('reservation_id', $r->id)->sum('balance'));
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'early_arrival_fee_reversed')->count());
        $this->at('2026-12-01 13:30');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status');
        $this->assertSame([['early_arrival', 2, 20.0], ['early_arrival', 1, 10.0]], $this->fees($r));

        // Başka bir kayıt varsa geri alma önceki gibi reddedilir ve ücret kalır
        app(PostingService::class)->charge(app(FolioService::class)->window($r->fresh(), 1), EarlyLateFeeService::code($this->property, 'early_arrival'), 5);
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/undo-check-in", ['room_status' => 'inspected'])->assertSessionHas('error');
        $this->assertCount(1, $this->service()->live($r, 'early_arrival'));
    }

    public function test_undo_check_in_is_refused_when_the_fee_was_transferred(): void
    {
        $this->settings(['early_arrival_action' => 'automatic']);
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status');
        $r->refresh();
        app(PostingService::class)->transfer(Posting::query()->where('source', 'early_arrival_fee')->sole(), app(FolioService::class)->window($r, 2));
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/undo-check-in", ['room_status' => 'inspected'])->assertSessionHas('error');
        $this->assertSame('in_house', $r->fresh()->status);
        $this->assertCount(1, $this->service()->live($r, 'early_arrival'));   // aktarılan ücret geçerlidir: yeniden yazılmaz
    }

    public function test_manual_posting_works_with_do_nothing_and_shows_history(): void
    {
        $this->settings([]);
        $r = $this->arrival();
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/check-in")->assertSessionHas('status');
        $this->at('2026-12-01 22:00');   // geliş gününün tamamı; süre gerçek giriş saatinden
        $url = "/folios/reservations/{$r->id}/early-late-fee/early_arrival";
        $this->actingAs($this->clerk)->get("/folios/reservations/{$r->id}")->assertOk()->assertSee('data-co-options', false);
        $this->actingAs($this->clerk)->get("/folios/reservations/{$r->id}?fee=early_arrival")->assertOk()->assertSee('data-mode="manual"', false)->assertSee('2 hrs.')->assertSee('No fees posted.');
        $data = ['fee_decision' => 'post', 'fee_shown' => '20', 'fee_count' => '0'];
        $this->actingAs($this->clerk)->post($url, $data)->assertSessionHas('status', fn ($m) => str_contains($m, '20,00'));
        $this->actingAs($this->clerk)->post($url, $data)->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);   // çift tıklama
        $this->assertSame([['early_arrival', 2, 20.0]], $this->fees($r));
        $this->assertNotNull(Posting::query()->where('source', 'early_arrival_fee')->value('cashier_shift_id'));

        $this->actingAs($this->clerk)->post($url, ['fee_count' => '1'] + $data)->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);   // ikinci ücret yetki ister
        $this->actingAs($this->admin)->post($url, ['fee_count' => '1', 'fee_amount' => '7,50'] + $data)->assertSessionHas('early_late_fee', fn ($f) => $f['error'] !== null);   // ve neden
        $this->actingAs($this->admin)->post($url, ['fee_count' => '1', 'fee_amount' => '7,50', 'fee_reason' => 'Ek'] + $data)->assertSessionHas('status');
        $this->assertSame([2, 7.5], [count($this->fees($r)), $this->fees($r)[1][2]]);

        app(PostingService::class)->reverse(Posting::query()->where('source', 'early_arrival_fee')->orderBy('id')->firstOrFail());
        $history = $this->service()->history($r);
        $this->assertSame([['01.12.2026 22:00', 2, 20.0, 'EA', true], ['01.12.2026 22:00', 2, 7.5, 'EA', false]], array_map('array_values', $history));
    }

    public function test_manual_posting_limits(): void
    {
        $this->settings([]);
        $r = $this->departure();
        $this->at('2026-12-01 15:00');
        $base = "/folios/reservations/{$r->id}/early-late-fee/";
        $data = ['fee_decision' => 'post', 'fee_shown' => '300', 'fee_count' => '0'];
        $this->actingAs($this->admin)->post($base.'early_arrival', $data)->assertSessionHas('error');   // geliş günü geçti
        $this->actingAs($this->admin)->post($base.'late_departure', ['fee_flat' => (string) DB::table('pms_early_late_policy_rules')->where('fee_basis', 'flat')->value('id'), 'fee_reason' => 'Düz'] + $data)->assertSessionHas('status');
        $this->assertSame([['late_departure', 3, 325.0]], $this->fees($r));   // + Available flat fees
        $this->pay($r);
        $this->actingAs($this->admin)->post("/folios/reservations/{$r->id}/check-out", ['alerts_seen' => 1])->assertSessionHas('status');
        $this->actingAs($this->admin)->post($base.'late_departure', ['fee_count' => '1', 'fee_reason' => 'x'] + $data)->assertSessionHas('error');   // çıkmış, folyo kapalı
        $this->actingAs($this->admin)->get("/folios/reservations/{$r->id}?fee=late_departure")->assertOk()->assertSee('data-fee-history', false)->assertDontSee('value="post"', false);
        $this->actingAs($this->user('KAT', 'HKA'))->post($base.'late_departure', $data)->assertForbidden();
        $this->actingAs($this->admin)->post($base.'baska', $data)->assertNotFound();
        $this->actingAs($this->admin)->get("/folios/reservations/{$r->id}?fee=baska")->assertOk()->assertDontSee('early-late-fee-dialog', false);
    }

    public function test_shared_room_pays_one_fee(): void
    {
        $this->settings(['early_arrival_action' => 'automatic']);
        $a = $this->arrival(1);
        $b = $this->arrival(1);
        DB::table('pms_reservations')->whereIn('id', [$a->id, $b->id])->update(['share_group_id' => $a->id]);
        $this->at('2026-12-01 12:00');
        $this->actingAs($this->admin)->post("/reservations/{$a->id}/check-in")->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/reservations/{$b->id}/check-in")->assertSessionHas('status')->assertSessionHas('warning', fn ($w) => str_contains(implode(' ', $w), $a->confirmation_number));
        $this->assertSame(['in_house', 1, 0], [$b->fresh()->status, count($this->fees($a)), count($this->fees($b))]);
    }

    public function test_fidelio_sync_neither_asks_nor_posts(): void
    {
        $this->settings(['early_arrival_action' => 'ask', 'late_departure_action' => 'automatic']);
        $this->at('2026-12-01 09:00');
        $in = $this->arrival();
        SyncContext::run('fidelio_sync', fn () => app(ReservationService::class)->checkIn($in));
        $this->at('2026-12-01 19:00');
        $out = $this->departure(2);
        SyncContext::run('fidelio_sync', fn () => app(ReservationService::class)->checkOut($out));
        $this->assertSame(['in_house', 'checked_out', 0], [$in->fresh()->status, $out->fresh()->status, DB::table('pms_early_late_fees')->count()]);
    }

    public function test_service_callers_without_a_window_get_the_question_as_an_exception(): void
    {
        $this->settings(['late_departure_action' => 'ask']);
        $this->at('2026-12-01 14:30');
        $r = $this->departure();
        try {
            app(ReservationService::class)->checkOut($r);
            $this->fail('Ücret sorulmadan çıkış yapıldı');
        } catch (EarlyLateFeeException $e) {
            $this->assertInstanceOf(ReservationException::class, $e);
            $this->assertSame(300.0, $e->quote['amount']);
        }
        $this->assertSame('in_house', $r->fresh()->status);
    }

    public function test_missing_exchange_rate_is_warned_not_posted(): void
    {
        $this->settings(['late_departure_action' => 'automatic']);
        $r = $this->departure();
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['currency_code' => 'SEK']);
        $this->at('2026-12-01 13:00');
        $this->actingAs($this->admin)->post("/folios/reservations/{$r->id}/check-out", ['alerts_seen' => 1])->assertSessionHas('status')->assertSessionHas('warning', fn ($w) => count($w) === 1 && str_contains($w[0], 'SEK'));
        $this->assertSame([], $this->fees($r));
    }

    public function test_block_check_in_lists_fees_and_posts_shown_amounts_after_confirmation(): void
    {
        $this->settings(['early_arrival_action' => 'ask']);
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'code' => 'ELFB', 'name' => 'Grup', 'type' => 'group', 'status' => 'definite', 'start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'rate_code_id' => $this->rate, 'profile_id' => DB::table('pms_profiles')->value('id')]);
        DB::table('pms_early_late_policies')->where('id', $this->policy)->update(['is_group_default' => true]);
        [$a, $b, $c] = [$this->arrival(1, ['block_id' => $block]), $this->arrival(2, ['block_id' => $block]), $this->arrival(3, ['block_id' => $block])];
        $this->at('2026-12-01 12:00');
        $bulk = fn (User $u, array $data) => $this->actingAs($u)->from("/blocks/{$block}")->post("/blocks/{$block}/bulk", ['action' => 'check_in'] + $data);
        $bulk($this->admin, ['ids' => [$a->id, $b->id]])->assertSessionHas('alerts', fn ($m) => count($m) === 2 && str_contains($m[0], '20,00'))
            ->assertSessionHas('alerts_fields', fn ($f) => $f['fee_shown'] === [$a->id.':20', $b->id.':20']);
        $this->actingAs($this->admin)->get("/blocks/{$block}")->assertOk()->assertSee('data-bulk-fee', false)->assertSee('name="fee_shown[]"', false);
        $this->assertSame(0, DB::table('pms_early_late_fees')->count());
        // Listede olmayan ücret onayla yazılmaz: yeniden sorulur
        $bulk($this->admin, ['ids' => [$a->id, $b->id], 'alerts_seen' => 1, 'fee_post' => 1, 'fee_shown' => [$a->id.':20']])->assertSessionHas('alerts', fn ($m) => count($m) === 1);
        $this->assertSame([['in_house', 'confirmed'], 1], [[$a->fresh()->status, $b->fresh()->status], DB::table('pms_early_late_fees')->count()]);
        $bulk($this->admin, ['ids' => [$b->id], 'alerts_seen' => 1, 'fee_shown' => [$b->id.':20']])->assertSessionMissing('alerts');   // yetkili, kutu kaldırıldı: ücretsiz
        $this->assertSame(['in_house', []], [$b->fresh()->status, $this->fees($b)]);
        $bulk($this->clerk, ['ids' => [$c->id], 'alerts_seen' => 1, 'fee_shown' => [$c->id.':20']])->assertSessionMissing('alerts');   // yetkisiz: kutu yok sayılır, yazılır
        $this->assertSame([['early_arrival', 2, 20.0]], $this->fees($c));
    }

    /** Ask penceresi gecikmeyi zaten söyler: resmî çıkış saati uyarısı ayrıca sorulmaz; ücret sorulmayacaksa uyarı çıkar. */
    public function test_late_check_out_warning_is_not_asked_on_top_of_the_fee_question(): void
    {
        $r = $this->departure();
        $this->at('2026-12-01 15:00');
        $url = "/folios/reservations/{$r->id}/check-out";
        $this->actingAs($this->admin)->post($url)->assertSessionHas('alerts')->assertSessionMissing('early_late_fee');
        session()->flush();
        $this->settings(['late_departure_action' => 'ask']);
        $this->actingAs($this->admin)->post($url)->assertSessionHas('early_late_fee')->assertSessionMissing('alerts');
        $this->assertSame('in_house', $r->fresh()->status);
    }

    public function test_block_check_out_posts_automatic_fee(): void
    {
        $this->settings(['late_departure_action' => 'automatic']);
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'code' => 'ELFO', 'name' => 'Grup', 'type' => 'group', 'status' => 'definite', 'start_date' => '2026-11-30', 'end_date' => '2026-12-01', 'rate_code_id' => $this->rate, 'profile_id' => DB::table('pms_profiles')->value('id')]);
        $r = $this->departure(1, ['block_id' => $block, 'early_late_policy_id' => $this->policy]);
        $this->at('2026-12-01 15:00');
        $this->actingAs($this->admin)->post("/blocks/{$block}/bulk", ['action' => 'check_out', 'ids' => [$r->id], 'alerts_seen' => 1])->assertSessionHas('error');
        $this->assertSame(['in_house', [['late_departure', 3, 300.0]]], [$r->fresh()->status, $this->fees($r)]);
        $this->pay($r);
        $this->actingAs($this->admin)->post("/blocks/{$block}/bulk", ['action' => 'check_out', 'ids' => [$r->id], 'alerts_seen' => 1])->assertSessionHas('status', '1 guests checked out.');
        $this->assertCount(1, $this->fees($r));
    }

    public function test_settings_require_a_department_code_for_ask_and_automatic(): void
    {
        $tab = ['tab' => 'policies'];
        foreach (ReservationOptions::tabGlobals('policies') as $group => $fields) {
            $tab += array_intersect_key(GlobalSettings::get($this->property, $group), array_flip($fields));
        }
        $tab = array_map(fn ($v) => is_bool($v) ? (int) $v : $v, $tab);
        $put = fn (array $data) => $this->actingAs($this->admin)->put('/settings/reservation-options', $data + $tab);
        $put(['early_arrival_action' => 'ask'])->assertSessionHasErrors('early_arrival_code');
        $put(['late_departure_action' => 'automatic'])->assertSessionHasErrors('late_departure_code');
        $put(['late_departure_action' => 'baska'])->assertSessionHasErrors('late_departure_action');
        $put(['late_departure_buffer' => '1440'])->assertSessionHasErrors('late_departure_buffer');
        $cash = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->value('code');
        $put(['early_arrival_action' => 'ask', 'early_arrival_code' => $cash])->assertSessionHasErrors('early_arrival_code');
        $this->assertSame('none', EarlyLateFeeService::action($this->property, 'early_arrival'));
        $put(['early_arrival_action' => 'ask', 'early_arrival_code' => '100', 'early_arrival_buffer' => '15'])->assertSessionHasNoErrors();
        $this->assertSame(['ask', 15, '100'], [EarlyLateFeeService::action($this->property, 'early_arrival'), GlobalSettings::value($this->property, 'early_late', 'early_arrival_buffer'), EarlyLateFeeService::code($this->property, 'early_arrival')?->code]);
        // Bu alanları göndermeyen (önceden açık kalmış) sayfa ayarı silmez
        $this->actingAs($this->admin)->put('/settings/reservation-options', array_filter($tab, fn ($k) => ! str_starts_with($k, 'early_') && ! str_starts_with($k, 'late_'), ARRAY_FILTER_USE_KEY))->assertSessionHasNoErrors();
        $this->assertSame('ask', EarlyLateFeeService::action($this->property, 'early_arrival'));
        foreach (['en' => 'Do nothing', 'tr' => 'Geç ayrılış'] as $locale => $text) {
            $this->actingAs($this->admin)->withSession(['locale' => $locale])->get('/settings/reservation-options?tab=policies')->assertOk()->assertSee($text)->assertDontSee('pms.global.');
        }
    }

    public function test_policy_screen_defaults_rules_links_and_delete_guard(): void
    {
        $url = '/settings/policies/early_late';
        $this->actingAs($this->clerk)->post($url, ['code' => 'x', 'name' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->post($url, ['code' => 'yaz', 'name' => 'Yaz', 'description' => 'Açıklama', 'is_default' => 1, 'is_group_default' => 1])->assertSessionHas('status');
        $id = (int) DB::table('pms_early_late_policies')->where('code', 'YAZ')->value('id');
        $this->assertSame([$id], DB::table('pms_early_late_policies')->where('is_default', true)->pluck('id')->map(fn ($i) => (int) $i)->all());   // tek varsayılan
        $rule = ['rule_type' => 'late_departure', 'fee_basis' => 'hours', 'hours' => 2, 'amount_type' => 'amount', 'amount_value' => '1.250,50'];
        $this->actingAs($this->admin)->post("{$url}/{$id}/rules", $rule)->assertSessionHasNoErrors();
        $this->assertSame(1250.5, (float) DB::table('pms_early_late_policy_rules')->where('policy_id', $id)->value('amount_value'));
        $this->actingAs($this->admin)->post("{$url}/{$id}/rules", $rule)->assertSessionHasErrors('fee_basis');   // aynı saat ikinci kez
        $this->actingAs($this->admin)->post("{$url}/{$id}/rules", ['hours' => ''] + $rule)->assertSessionHasErrors('hours');
        $this->actingAs($this->admin)->post("{$url}/{$id}/rules", ['fee_basis' => 'flat', 'amount_type' => 'percent', 'amount_value' => '101'] + $rule)->assertSessionHasErrors('amount_value');
        foreach (['en' => ['Late Departure', 'Hourly Charge'], 'tr' => ['Geç Ayrılış', 'Saatlik ücret']] as $locale => $texts) {
            $this->actingAs($this->admin)->withSession(['locale' => $locale])->get('/settings/policies?type=early_late&id='.$id)->assertOk()->assertSee($texts)->assertDontSee('pms.elf.');
        }
        DB::table('pms_reservations')->where('id', $this->arrival()->id)->update(['early_late_policy_id' => $id]);
        $this->actingAs($this->admin)->delete("{$url}/{$id}")->assertSessionHas('error');
        DB::table('pms_reservations')->update(['early_late_policy_id' => null]);
        $this->actingAs($this->admin)->delete("{$url}/{$id}")->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_early_late_policy_rules')->where('policy_id', $id)->count());
    }

    public function test_rate_code_and_reservation_card_offer_the_policy(): void
    {
        $r = $this->arrival();
        $this->actingAs($this->admin)->get("/reservations/{$r->id}")->assertOk()->assertSee('name="early_late_policy_id"', false)->assertSee('STD');
        $this->actingAs($this->admin)->get("/settings/rate-codes/{$this->rate}/edit")->assertOk()->assertSee('name="early_late_policy_id"', false);
        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
        $card = ['last_name' => 'Kart', 'first_name' => 'Test', 'arrival_date' => '10.12.2026', 'departure_date' => '13.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $id('pms_room_types', 'YSU'), 'rate_code_id' => $id('pms_rate_codes', 'BAR'), 'manual_amount' => '1000', 'manual_reason_code_id' => $this->rateReason(),
            'reservation_type_id' => $id('pms_reservation_types', 'GTD'), 'market_segment_id' => $id('pms_market_segments', 'IND'), 'source_code_id' => $id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none'];
        $this->actingAs($this->admin)->post('/reservations', ['early_late_policy_id' => 999999] + $card)->assertSessionHasErrors('early_late_policy_id');
        $this->actingAs($this->admin)->post('/reservations', ['early_late_policy_id' => $this->policy] + $card)->assertSessionHasNoErrors();
        $this->assertSame($this->policy, (int) Reservation::query()->latest('id')->value('early_late_policy_id'));
    }

    public function test_migration_is_rerunnable(): void
    {
        $m = require database_path('migrations/2027_01_02_100000_early_late_policies.php');
        $m->up();
        $this->assertTrue(Schema::hasColumn('pms_reservations', 'early_late_policy_id') && Schema::hasColumn('pms_rate_codes', 'early_late_policy_id'));
        $this->assertSame(1, DB::table('pms_early_late_policies')->count());
    }
}
