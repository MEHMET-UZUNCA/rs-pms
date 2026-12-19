<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19 / 3b: promosyonlar (Suite8 Promotions) — tür, aralıklar, fiyat kodu, kullanım sınırı, kart ve ayar ekranı. */
class PromotionTest extends DomainTestCase
{
    private int $type;

    private int $rate;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->type = $this->roomType('DBL', 3);
        $this->rate = $this->rateCode('PRM');
        $this->other = $this->rateCode('OTH');
        foreach ([$this->rate, $this->other] as $r) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $r, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2027-01-31', 'price_2' => 1000]);
        }
    }

    private function promo(array $extra = []): int
    {
        return DB::table('pms_promotions')->insertGetId(array_merge([
            'property_id' => $this->property, 'code' => 'P10', 'name' => 'Yüzde on', 'rule_type' => 'percent', 'value' => 10, 'is_active' => true,
        ], $extra));
    }

    private function create(?int $promo, string $from = '2026-12-05', string $to = '2026-12-09', ?int $rate = null): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Promo, Misafir', 'nationality_code' => 'TR']);

        return app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $rate ?? $this->rate,
            'arrival_date' => $from, 'departure_date' => $to, 'adults' => 2, 'promotion_id' => $promo,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ]);
    }

    private function amounts(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    public function test_percent_amount_and_free_nights_with_stay_window_and_night_rows(): void
    {
        $r = $this->create($this->promo(['stay_to' => '2026-12-07']));
        $this->assertSame([900.0, 900.0, 900.0, 1000.0], $this->amounts($r));   // 08.12 konaklama aralığı dışında
        $this->assertSame(300.0, (float) DB::table('pms_reservation_night_promotions as np')->join('pms_reservation_nights as n', 'n.id', '=', 'np.reservation_night_id')
            ->where('n.reservation_id', $r->id)->sum('np.amount'));
        $this->assertSame(3700.0, (float) $r->total_room_amount);

        $amount = $this->promo(['code' => 'A15', 'rule_type' => 'amount', 'value' => 1500]);   // gecenin fiyatından büyük: gece 0
        $this->assertSame([0.0, 0.0], $this->amounts($this->create($amount, '2026-12-10', '2026-12-12')));

        $free = $this->promo(['code' => 'F1', 'rule_type' => 'free_nights', 'value' => 1, 'min_nights' => 3]);
        $this->assertSame([1000.0, 1000.0, 0.0], $this->amounts($this->create($free, '2026-12-13', '2026-12-16')));   // son gece ücretsiz
        $this->expectException(ReservationException::class);   // en az 3 gece
        $this->create($free, '2026-12-17', '2026-12-19');
    }

    public function test_rate_code_booking_window_and_usage_limit_are_checked_and_counted(): void
    {
        $promo = $this->promo(['max_uses' => 1, 'booking_from' => '2026-11-01', 'booking_to' => '2026-12-31']);
        DB::table('pms_promotion_rate_codes')->insert(['promotion_id' => $promo, 'rate_code_id' => $this->rate]);
        $fail = function (callable $f, string $key) {
            try {
                $f();
                $this->fail('beklenen hata: '.$key);
            } catch (ReservationException $e) {
                $this->assertStringContainsString(explode(':code', __($key))[1] ?? '', $e->getMessage());
            }
        };
        $fail(fn () => $this->create($promo, rate: $this->other), 'pms.promo.err_rate');
        $r = $this->create($promo);
        $this->assertSame(1, (int) DB::table('pms_promotions')->where('id', $promo)->value('times_used'));
        $fail(fn () => $this->create($promo), 'pms.promo.err_used_up');

        // Promosyon kaldırılınca geceler yeniden fiyatlanır, kullanım geri düşer; denetim kaydı yazılır
        app(ReservationService::class)->update($r, ['promotion_id' => null]);
        $this->assertSame([1000.0, 1000.0, 1000.0, 1000.0], $this->amounts($r));
        $this->assertSame(0, (int) DB::table('pms_promotions')->where('id', $promo)->value('times_used'));
        $this->assertSame(2, DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'promotion_changed')->count());

        DB::table('pms_promotions')->where('id', $promo)->update(['booking_to' => '2026-11-30']);   // satış aralığı geçti
        $fail(fn () => app(ReservationService::class)->update($r->fresh(), ['promotion_id' => $promo]), 'pms.promo.err_booking');
    }

    public function test_manual_night_price_is_not_discounted(): void
    {
        $r = $this->create($this->promo());
        app(ReservationService::class)->update($r, ['manual_amount' => 800]);
        $this->assertSame([800.0, 800.0, 800.0, 800.0], $this->amounts($r));
    }

    public function test_setup_screen_and_card_select(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin)->get('/settings/promotions')->assertOk()->assertSee(__('pms.promo.title'));
        $this->actingAs($admin)->post('/settings/promotions', ['code' => 'w20', 'name' => 'Kış', 'rule_type' => 'percent', 'value' => '150', 'is_active' => 1])
            ->assertSessionHasErrors('value');   // yüzde en çok 100
        $this->actingAs($admin)->post('/settings/promotions', ['code' => 'w20', 'name' => 'Kış', 'rule_type' => 'percent', 'value' => '20,5',
            'rate_codes' => [$this->rate], 'stay_from' => '2026-12-01', 'is_active' => 1])->assertSessionHas('status', __('pms.promo.saved'));
        $id = (int) DB::table('pms_promotions')->where('code', 'W20')->value('id');
        $this->assertSame(20.5, (float) DB::table('pms_promotions')->where('id', $id)->value('value'));
        $this->assertSame([$this->rate], DB::table('pms_promotion_rate_codes')->where('promotion_id', $id)->pluck('rate_code_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'promotion')->where('auditable_id', $id)->count());

        $r = $this->create(null);
        $this->actingAs($admin)->get("/reservations/{$r->id}")->assertOk()->assertSee('name="promotion_id"', false)->assertSee('W20');
        $this->actingAs($admin)->delete("/settings/promotions/{$id}")->assertSessionHas('status', __('pms.promo.deleted'));
        $this->assertNotNull(DB::table('pms_promotions')->where('id', $id)->value('deleted_at'));
    }

    /** Düşük r: promosyon tarihleri gg.aa.yyyy ya da ISO kabul edilir, ISO kaydedilir; çözülemeyen değer 422 (ham değer MariaDB'de 500 veriyordu). */
    public function test_promotion_dates_accept_day_month_year_and_reject_garbage(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $base = ['name' => 'Tarih', 'rule_type' => 'percent', 'value' => '10', 'is_active' => 1];
        $this->actingAs($admin)->post('/settings/promotions', $base + ['code' => 'DMY', 'stay_from' => '01.12.2026', 'stay_to' => '31.12.2026',
            'booking_from' => '2026-11-01', 'booking_to' => '15.12.2026'])->assertSessionHasNoErrors();
        $row = DB::table('pms_promotions')->where('code', 'DMY')->first();
        $this->assertSame(['2026-12-01', '2026-12-31', '2026-11-01', '2026-12-15'],
            array_map(fn ($v) => substr((string) $v, 0, 10), [$row->stay_from, $row->stay_to, $row->booking_from, $row->booking_to]));
        $this->actingAs($admin)->post('/settings/promotions', $base + ['code' => 'BAD', 'stay_from' => 'next monday', 'booking_to' => '31/31/2026'])
            ->assertSessionHasErrors(['stay_from', 'booking_to']);
        $this->assertNull(DB::table('pms_promotions')->where('code', 'BAD')->first());
    }
}
