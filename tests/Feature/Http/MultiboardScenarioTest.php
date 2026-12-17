<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\MealPlanService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Inventory\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Multiboard (gece gece pansiyon / Meal Plan) — QA senaryoları. Fidelio Suite8 davranışı esas:
 * pansiyon gecenin özelliğidir; kişi sayısı, tarih, oda değişikliği elle yapılmış gece pansiyonunu silmez; gece kapanışı o gecenin pansiyonunu yazar.
 */
class MultiboardScenarioTest extends DomainTestCase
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

    private function board(string $code): int
    {
        return (int) DB::table('pms_packages')->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function stay(string $board, string $arrival, string $departure, int $adults = 2, array $bands = [], ?float $manual = 4000): Reservation
    {
        DB::table('pms_rate_codes')->where('code', 'TA-HB')->update(['package_id' => $this->board($board)]);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Board, '.$board, 'last_name' => 'Board',
            'created_at' => now(), 'updated_at' => now()]);

        return app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->id('pms_room_types', 'YMF'), 'rate_code_id' => $this->id('pms_rate_codes', 'TA-HB'),
            'arrival_date' => $arrival, 'departure_date' => $departure, 'adults' => $adults, 'child_bands' => $bands, 'manual_amount' => $manual,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'TA'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'currency_code' => 'TRY',
        ]);
    }

    private function freeRoom(): Room
    {
        return Room::query()->where('property_id', $this->property)->where('room_type_id', $this->id('pms_room_types', 'YMF'))->where('fo_status', 'vacant')
            ->whereNotIn('hk_status', ['dirty', 'pickup'])   // HATA-94: kirli odaya giriş onay ister
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pms_reservations as r')->whereColumn('r.room_id', 'pms_rooms.id')->whereIn('r.status', ['confirmed', 'in_house']))
            ->orderBy('number')->firstOrFail();
    }

    private function meals(string $from, string $to): array
    {
        $f = app(MealPlanService::class)->forecast($this->property, CarbonImmutable::parse($from), CarbonImmutable::parse($to));

        return array_map(fn ($day) => array_map(fn ($m) => $m['adults'] + $m['children'], $day), $f);
    }

    private function boards(Reservation $r): array
    {
        return $r->nightRows()->where('status', '!=', 'cancelled')->orderBy('stay_date')->get()
            ->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => DB::table('pms_packages')->where('id', $n->package_id)->value('code')])->all();
    }

    private function change(Reservation $r, string $from, string $to, ?string $board, bool $adjust = false)
    {
        return $this->actingAs($this->user)->post("/reservations/{$r->id}/board", ['from' => $from, 'to' => $to, 'package_id' => $board ? $this->board($board) : '', 'adjust_rate' => $adjust ? 1 : 0]);
    }

    /** 1. Her pansiyon kodu: gece pansiyonu ve giriş / ara / çıkış günü öğünleri (varsayılan: giriş akşam; çıkış kahvaltı + öğle). */
    public function test_every_board_code_gives_rate_code_board_and_meal_rules(): void
    {
        $expect = [   // [giriş günü, ara gün, çıkış günü] — kahvaltı / öğle / akşam (2 yetişkin)
            'BB' => [[0, 0, 0], [2, 0, 0], [2, 0, 0]],
            'HBD' => [[0, 0, 2], [2, 0, 2], [2, 0, 0]],
            'HBL' => [[0, 0, 0], [2, 2, 0], [2, 2, 0]],
            'FB' => [[0, 0, 2], [2, 2, 2], [2, 2, 0]],
            'ALL' => [[0, 0, 2], [2, 2, 2], [2, 2, 0]],
        ];
        $day = 10;
        foreach ($expect as $board => [$first, $mid, $last]) {
            $arr = "2026-12-{$day}";
            $dep = '2026-12-'.($day + 2);
            DB::table('pms_reservations')->where('arrival_date', '>=', '2026-12-05')->update(['status' => 'cancelled']);   // yalnız bu rezervasyon sayılsın
            $r = $this->stay($board, $arr, $dep);
            $this->assertSame([$board], array_values(array_unique($this->boards($r))), $board);
            $m = $this->meals($arr, $dep);
            $this->assertSame([$first, $mid, $last], array_map(fn ($d) => array_values($d), array_values($m)), "{$board} öğünleri");
            $day += 3;
        }
    }

    /** 2. Kalış ortasında BB → HBD (2. ve 3. geceler): akşam o geceden, kahvaltı önceki geceden. */
    public function test_mid_stay_change_bb_to_hbd_meals_per_day(): void
    {
        $r = $this->stay('BB', '2026-12-10', '2026-12-14');
        $this->change($r, '2026-12-11', '2026-12-12', 'HBD')->assertSessionHas('status');
        $this->assertSame(['2026-12-10' => 'BB', '2026-12-11' => 'HBD', '2026-12-12' => 'HBD', '2026-12-13' => 'BB'], $this->boards($r));
        $m = $this->meals('2026-12-10', '2026-12-14');
        $this->assertSame(['breakfast' => 0, 'lunch' => 0, 'dinner' => 0], $m['2026-12-10']);   // giriş: BB akşam yok
        $this->assertSame(['breakfast' => 2, 'lunch' => 0, 'dinner' => 2], $m['2026-12-11']);   // kahvaltı BB gecesinden, akşam HBD
        $this->assertSame(['breakfast' => 2, 'lunch' => 0, 'dinner' => 2], $m['2026-12-12']);
        $this->assertSame(['breakfast' => 2, 'lunch' => 0, 'dinner' => 0], $m['2026-12-13']);   // kahvaltı HBD gecesinden, akşam BB
        $this->assertSame(['breakfast' => 2, 'lunch' => 0, 'dinner' => 0], $m['2026-12-14']);
    }

    /** 3. Fiyata yansıt: kaydı atılmış gece değişmez; fark yalnız beklenen gecelere; ileti toplamı yalnız bunlar. */
    public function test_adjust_rate_skips_posted_nights(): void
    {
        $code = $this->id('pms_transaction_codes', '130');
        DB::table('pms_package_elements')->whereIn('package_id', [$this->board('BB'), $this->board('HBD')])->delete();
        DB::table('pms_package_elements')->insert([
            ['package_id' => $this->board('BB'), 'transaction_code_id' => $code, 'calc' => 'per_person', 'amount_adult' => 200, 'amount_child' => 0],
            ['package_id' => $this->board('HBD'), 'transaction_code_id' => $code, 'calc' => 'per_person', 'amount_adult' => 500, 'amount_child' => 0],
        ]);
        $r = $this->stay('BB', '2026-12-01', '2026-12-04');
        $svc = app(ReservationService::class);
        $svc->checkIn($svc->assignRoom($r, $this->freeRoom(), $this->user->id), $this->user->id);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '2026-12-01')->update(['status' => 'posted']);   // ilk gece kaydı atıldı

        $this->change($r, '2026-12-01', '2026-12-03', 'HBD', true)->assertSessionHas('status', 'Board changed for 3 nights. Rate difference: 1.200,00 TRY.');
        $nights = $r->nightRows()->orderBy('stay_date')->get();
        $this->assertEquals([4000.0, 4600.0, 4600.0], $nights->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame('HBD', DB::table('pms_packages')->where('id', $nights[0]->package_id)->value('code'));   // posted gece: yalnız pansiyon
    }

    /** 4. Uzatma / kısaltma: elle değiştirilmiş gecelerin pansiyonu korunur; kısaltılan gecenin öğünleri düşer. */
    public function test_extension_keeps_changed_nights_and_shortening_drops_meals(): void
    {
        $r = $this->stay('BB', '2026-12-10', '2026-12-13');
        $this->change($r, '2026-12-10', '2026-12-12', 'FB')->assertSessionHas('status');
        app(ReservationService::class)->update($r->fresh(), ['departure_date' => '2026-12-14', 'manual_amount' => 4000], $this->user->id);
        $boards = $this->boards($r);
        $this->assertSame(['FB', 'FB', 'FB'], array_slice(array_values($boards), 0, 3), 'uzatmada elle değiştirilmiş geceler FB kalmalı');

        app(ReservationService::class)->update($r->fresh(), ['departure_date' => '2026-12-12'], $this->user->id);
        $m = $this->meals('2026-12-10', '2026-12-14');
        $this->assertSame(['breakfast' => 0, 'lunch' => 0, 'dinner' => 0], $m['2026-12-13'], 'kısaltılan güne öğün kalmamalı');
        $this->assertSame(['breakfast' => 0, 'lunch' => 0, 'dinner' => 0], $m['2026-12-14']);
    }

    /** 5. Kişi sayısı / fiyat kodu dışı değişiklik ve oda değişikliği gece pansiyonunu silmemeli. */
    public function test_pax_change_and_room_move_keep_per_night_board(): void
    {
        $r = $this->stay('BB', '2026-12-10', '2026-12-13');
        $this->change($r, '2026-12-11', '2026-12-11', 'HBD')->assertSessionHas('status');
        app(ReservationService::class)->update($r->fresh(), ['adults' => 3], $this->user->id);
        $this->assertSame('HBD', $this->boards($r)['2026-12-11'] ?? null, 'yetişkin sayısı değişince elle verilen pansiyon korunmalı');

        app(ReservationService::class)->assignRoom($r->fresh(), $this->freeRoom(), $this->user->id);
        $this->assertSame('HBD', $this->boards($r)['2026-12-11'] ?? null, 'oda atama / değişikliği pansiyonu korumalı');
    }

    /** 6. Çocuk / yaş bandı: öğün sayısı yetişkin ve çocuk ayrı. */
    public function test_children_and_bands_counted_separately(): void
    {
        $r = $this->stay('FB', '2026-12-10', '2026-12-12', 2, [1 => 1, 2 => 1]);
        $f = app(MealPlanService::class)->forecast($this->property, CarbonImmutable::parse('2026-12-11'), CarbonImmutable::parse('2026-12-11'));
        $this->assertSame(['adults' => 2, 'children' => 2], $f['2026-12-11']['lunch']);
        $this->assertSame(2, (int) $r->nightRows()->value('children'));
    }

    /** 7. İptal, no-show, erken çıkış sayımdan düşer. */
    public function test_cancel_no_show_and_early_checkout_drop_out_of_counts(): void
    {
        $svc = app(ReservationService::class);
        DB::table('pms_reservations')->where('arrival_date', '>=', '2026-12-01')->whereIn('status', ['confirmed', 'tentative'])->update(['status' => 'cancelled']);
        $c = $this->stay('FB', '2026-12-10', '2026-12-12');
        $svc->cancel($c, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id') ?: 1, $this->user->id);
        $this->assertSame(0, array_sum($this->meals('2026-12-11', '2026-12-11')['2026-12-11']));

        $n = $this->stay('FB', '2026-12-01', '2026-12-04');
        $svc->noShow($n, $this->user->id);
        $this->assertSame(0, array_sum($this->meals('2026-12-02', '2026-12-02')['2026-12-02']));

        $e = $this->stay('FB', '2026-12-01', '2026-12-05');
        $svc->checkIn($svc->assignRoom($e, $this->freeRoom(), $this->user->id), $this->user->id);
        DB::table('pms_folios')->where('reservation_id', $e->id)->update(['balance' => 0]);
        $svc->checkOut($e->fresh(), $this->user->id);   // 01.12 erken çıkış
        $m = $this->meals('2026-12-02', '2026-12-04');
        $this->assertSame([0, 0, 0], array_map('array_sum', array_values($m)), 'erken çıkıştan sonraki günlerde öğün sayılmamalı');
    }

    /** 8. Paylaşımlı oda: iki rezervasyonun kişileri ayrı ayrı sayılır (çift sayım yok). */
    public function test_share_reservations_count_each_guest_once(): void
    {
        DB::table('pms_reservations')->where('arrival_date', '>=', '2026-12-05')->update(['status' => 'cancelled']);
        $a = $this->stay('HBD', '2026-12-10', '2026-12-12', 1);
        $b = $this->stay('HBD', '2026-12-10', '2026-12-12', 1, [], 0);
        app(ReservationService::class)->share($a, $b, $this->user->id);
        $this->assertSame(['breakfast' => 2, 'lunch' => 0, 'dinner' => 2], $this->meals('2026-12-11', '2026-12-11')['2026-12-11']);
    }

    /** 9. Gece kapanışı: o gecenin pansiyon elemanları (rate kodununki değil) bir kez yazılır. */
    public function test_night_audit_posts_the_nights_board_package_once(): void
    {
        $bbCode = $this->id('pms_transaction_codes', '130');
        $fbCode = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->where('id', '!=', $bbCode)->where('code', 'like', '1%')->orderBy('code')->value('id');
        DB::table('pms_package_elements')->whereIn('package_id', [$this->board('BB'), $this->board('FB')])->delete();
        DB::table('pms_package_elements')->insert([
            ['package_id' => $this->board('BB'), 'transaction_code_id' => $bbCode, 'calc' => 'per_person', 'amount_adult' => 200, 'amount_child' => 0],
            ['package_id' => $this->board('FB'), 'transaction_code_id' => $fbCode, 'calc' => 'per_person', 'amount_adult' => 700, 'amount_child' => 0],
        ]);
        DB::table('pms_packages')->whereIn('id', [$this->board('BB'), $this->board('FB')])->update(['is_included_in_rate' => true]);
        $r = $this->stay('BB', '2026-12-01', '2026-12-03');
        $svc = app(ReservationService::class);
        $svc->checkIn($svc->assignRoom($r, $this->freeRoom(), $this->user->id), $this->user->id);
        $this->change($r, '2026-12-01', '2026-12-01', 'FB')->assertSessionHas('status');

        $ack = array_fill_keys(['arrivals_pending', 'departures_pending', 'due_out_accounts', 'expected_accounts', 'missing_country', 'no_show_balance', 'open_cashier_shifts'], 'QA');
        app(NightAuditService::class)->run($this->property, $this->user->id, $ack);
        $folio = (int) DB::table('pms_folios')->where('reservation_id', $r->id)->where('window', 1)->value('id');
        $pkg = DB::table('pms_postings')->where('folio_id', $folio)->whereNotNull('package_id')->get(['transaction_code_id', 'amount', 'package_id']);
        $this->assertSame([$fbCode], $pkg->pluck('transaction_code_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'gece FB: FB elemanı yazılmalı');
        $this->assertEquals(1400.0, (float) $pkg->sum('amount'));
        $this->assertSame($this->board('FB'), (int) $pkg->first()->package_id);
        $this->assertEquals(4000.0, (float) DB::table('pms_postings')->where('folio_id', $folio)->whereNotNull('reservation_night_id')->sum('amount'), 'gece toplamı = gece fiyatı');
    }

    /** 11. Yetkisiz kullanıcı pansiyon değiştiremez; ekran TR/EN. */
    public function test_board_change_needs_permission_and_screens_in_both_languages(): void
    {
        $r = $this->stay('BB', '2026-12-10', '2026-12-12');
        $hka = User::create(['username' => 'HKA1', 'name' => 'Kat', 'email' => 'hka@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $hka->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id')]);
        $this->actingAs($hka)->post("/reservations/{$r->id}/board", ['from' => '2026-12-10', 'to' => '2026-12-11', 'package_id' => $this->board('FB')])->assertForbidden();
        $this->assertSame(['BB', 'BB'], array_values($this->boards($r)));
        foreach (['tr', 'en'] as $locale) {
            $this->actingAs($this->user)->withSession(['locale' => $locale])->get('/meal-counts?from=10.12.2026&days=7')->assertOk();
            $this->actingAs($this->user)->withSession(['locale' => $locale])->get("/reservations/{$r->id}")->assertOk()->assertSee('data-meal-plan', false);
        }
    }

    /** HATA-5: fiyat kodu değişince pansiyon fiyat kodununkine döner; uzatmada yeni gece son gecenin pansiyonunu alır; öne çekilen giriş fiyat kodununkini. */
    public function test_rate_code_change_resets_board_and_extension_takes_last_nights_board(): void
    {
        $svc = app(ReservationService::class);
        $r = $this->stay('BB', '2026-12-10', '2026-12-12');
        $this->change($r, '2026-12-11', '2026-12-11', 'FB')->assertSessionHas('status');
        $svc->update($r->fresh(), ['arrival_date' => '2026-12-09', 'departure_date' => '2026-12-14', 'manual_amount' => 4000], $this->user->id);
        $this->assertSame(['2026-12-09' => 'BB', '2026-12-10' => 'BB', '2026-12-11' => 'FB', '2026-12-12' => 'FB', '2026-12-13' => 'FB'], $this->boards($r));

        $other = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('id', '!=', $r->rate_code_id)->orderBy('id')->value('id');
        DB::table('pms_rate_codes')->where('id', $other)->update(['package_id' => $this->board('ALL')]);
        $otherBoard = 'ALL';
        $svc->update($r->fresh(), ['rate_code_id' => $other, 'manual_amount' => 4000], $this->user->id);
        $this->assertSame([$otherBoard], array_values(array_unique($this->boards($r))));
    }

    /** HATA-7: aktarımdan pansiyonsuz kalmış geceler göç ile fiyat kodunun pansiyonunu alır (tekrar çalışınca değişmez). */
    public function test_backfill_fills_empty_night_boards_from_rate_code(): void
    {
        $r = $this->stay('HBD', '2026-12-10', '2026-12-12');
        $r->nightRows()->update(['package_id' => null]);
        $migration = require database_path('migrations/2026_12_15_100000_backfill_night_boards.php');
        $migration->up();
        $migration->up();
        $this->assertSame(['HBD', 'HBD'], array_values($this->boards($r)));
    }

    /** EKSIK-8: gün adları dile göre (TR: Per, EN: Thu). */
    public function test_day_names_follow_locale(): void
    {
        $r = $this->stay('BB', '2026-12-10', '2026-12-12');
        $this->actingAs($this->user)->withSession(['locale' => 'tr'])->get("/reservations/{$r->id}")->assertOk()->assertSee('10.12.2026 Per');
        $this->actingAs($this->user)->withSession(['locale' => 'en'])->get("/reservations/{$r->id}")->assertOk()->assertSee('10.12.2026 Thu');
        $this->actingAs($this->user)->withSession(['locale' => 'tr'])->get('/meal-counts?from=10.12.2026&days=2')->assertOk()->assertSee('10.12.2026 Per');
    }
}
