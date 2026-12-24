<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\MealPlanService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Otelin Fidelio Global Settings → Reservation 1 ekranında açık olan seçenekler. */
class ReservationTabOneTest extends DomainTestCase
{
    private User $user;

    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();   // iş günü 01.12.2026
        $this->withoutVite();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->type = $this->roomType('WLT', 1);
        $this->rate = $this->rateCode('TAB1');
        $this->price($this->rate, 1000);
        $this->actingAs($this->user);
    }

    private function price(int $rate, float $price): void
    {
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => $price, 'price_2' => $price]);
    }

    private function first(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function book(array $data = []): Reservation
    {
        return app(ReservationService::class)->create($data + [
            'property_id' => $this->property, 'profile_id' => DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Örnek, Misafir']),
            'room_type_id' => $this->type, 'rate_code_id' => $this->rate, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-14', 'adults' => 2,
            'reservation_type_id' => $this->first('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->first('pms_market_segments', 'IND'),
            'source_code_id' => $this->first('pms_source_codes', 'DIR'), 'status' => 'confirmed',
        ], $this->user->id);
    }

    private function charge(Reservation $r, string $frequency, float $amount, float $quantity = 1, string $from = '2026-12-10', string $to = '2026-12-13'): int
    {
        return app(FixedChargeService::class)->add($r, ['transaction_code_id' => $this->code('100'), 'quantity' => $quantity, 'amount' => $amount,
            'frequency' => $frequency, 'date_from' => $from, 'date_to' => $to]);
    }

    private function percentPolicy(int $rate, float $percent = 50): void
    {
        $policy = DB::table('pms_deposit_policies')->insertGetId(['property_id' => $this->property, 'code' => 'PCT', 'name' => 'Yüzde']);
        DB::table('pms_deposit_policy_rules')->insert([
            ['policy_id' => $policy, 'due_type' => 'on_booking', 'amount_type' => 'percent', 'amount_value' => $percent],
            ['policy_id' => $policy, 'due_type' => 'on_booking', 'amount_type' => 'nights', 'amount_value' => 1],
        ]);
        DB::table('pms_rate_codes')->where('id', $rate)->update(['deposit_policy_id' => $policy]);
    }

    /** @return list<float> */
    private function requests(Reservation $r): array
    {
        return DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'pending')->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    public function test_percent_deposit_includes_fixed_charges_by_frequency(): void
    {
        $this->percentPolicy($this->rate);
        $r = $this->book();   // 4 gece × 1000
        $this->assertSame([2000.0, 1000.0], $this->requests($r));

        $daily = $this->charge($r, 'daily', 100, 2);   // 4 gece × 200 = 800
        $this->assertSame([2400.0, 1000.0], $this->requests($r));   // gece sayısı kuralı değişmez
        $this->charge($r, 'once', 300);
        $this->charge($r, 'weekly', 50);   // 4 gecede bir kez
        $this->assertSame([2575.0, 1000.0], $this->requests($r));
        app(FixedChargeService::class)->delete($r, $daily);
        $this->assertSame([2175.0, 1000.0], $this->requests($r));

        // Seçenek kapalı: yalnız oda; ayar değişince var olan talep kendiliğinden değişmez, rezervasyon işlem görünce yenilenir
        ReservationOptions::save($this->property, ['deposit_include_fixed_charges' => false], null);
        $this->charge($r, 'once', 999);
        $this->assertSame([2175.0, 1000.0], $this->requests($r));
        app(DepositPolicyService::class)->sync($r->fresh());
        $this->assertSame([2000.0, 1000.0], $this->requests($r));
    }

    /** Suite8 Policies 6: depozito Do nothing (ya da yalnız yeni rezervasyon) iken sabit ücret eklemek / silmek talebi değiştirmez. */
    public function test_fixed_charge_does_not_touch_deposits_when_the_policy_action_is_do_nothing(): void
    {
        $this->percentPolicy($this->rate);
        $r = $this->book();
        foreach ([['deposit_action' => 'none'], ['deposit_action' => 'automatic', 'deposit_disable_existing' => true]] as $policies) {
            GlobalSettings::save($this->property, 'policies', $policies, null);
            $id = $this->charge($r, 'daily', 100);
            $this->assertSame([2000.0, 1000.0], $this->requests($r));
            app(FixedChargeService::class)->delete($r, $id);
            $this->assertSame([2000.0, 1000.0], $this->requests($r));
        }
        GlobalSettings::save($this->property, 'policies', ['deposit_disable_existing' => false], null);
        $this->charge($r, 'daily', 100);
        $this->assertSame([2200.0, 1000.0], $this->requests($r));
    }

    /** Dövizli konaklama fiyat kodu kuruyla otel parasına çevrilir; sabit ücret zaten otel parasındadır, vergi hariç kodda vergi eklenir. */
    public function test_percent_deposit_with_foreign_rate_and_tax_exclusive_charge(): void
    {
        DB::table('pms_exchange_rates')->where('property_id', $this->property)->where('currency_code', 'EUR')->delete();
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'ratecode_rate' => 40, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $eur = $this->rateCode('TABE', ['currency_code' => 'EUR']);
        $this->price($eur, 100);
        $this->percentPolicy($eur, 10);
        $r = $this->book(['rate_code_id' => $eur]);
        $this->assertSame([1600.0, 4000.0], $this->requests($r));   // 400 EUR × 40 × %10
        $this->charge($r, 'daily', 500);
        $this->assertSame([1800.0, 4000.0], $this->requests($r));

        DB::table('pms_transaction_codes')->where('id', $this->code('100'))->update(['is_tax_inclusive' => false]);
        $gross = array_sum(app(FixedChargeService::class)->planned($r->fresh()));
        $this->assertGreaterThan(2000, $gross);
        app(DepositPolicyService::class)->sync($r->fresh());
        $this->assertSame(round((16000 + $gross) / 10, 2), $this->requests($r)[0]);
    }

    private function cancel(Reservation $r)
    {
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');

        return $this->followingRedirects()->from('/reservations')->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason])->assertOk();
    }

    public function test_cancellation_lists_acceptable_waitlist_with_the_same_dates(): void
    {
        $full = $this->book();
        $late = $this->book(['status' => 'waitlist']);
        $first = $this->book(['status' => 'waitlist']);
        $first->update(['waitlist_priority' => 1]);
        $other = $this->book(['status' => 'waitlist', 'arrival_date' => '2026-12-12', 'departure_date' => '2026-12-13']);
        $this->book(['status' => 'waitlist', 'arrival_date' => '2026-12-20', 'departure_date' => '2026-12-22']);   // iptal edilen gecelere rastlamaz

        $page = $this->cancel($full)->assertSee('data-acceptable-waitlist', false)
            ->assertSeeInOrder(['data-acceptable="'.$first->id.'"', 'data-acceptable="'.$late->id.'"'], false)
            ->assertDontSee('data-acceptable="'.$other->id.'"', false)->assertSee('also has 1 reservation(s)', false);
        $page->assertSee(route('reservations.confirm-waitlist', $first->id), false);

        // Bekleme listesindeki kaydın iptali yer açmaz: ileti yok
        $this->cancel($late)->assertDontSee('data-acceptable-waitlist', false);
    }

    public function test_cancellation_shows_only_a_message_when_dates_differ_and_nothing_when_still_full_or_off(): void
    {
        $full = $this->book(['arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12']);
        $second = $this->book(['arrival_date' => '2026-12-12', 'departure_date' => '2026-12-14']);
        $this->book(['status' => 'waitlist']);   // 10–14: ikinci rezervasyon durdukça yer yok
        $this->cancel($full)->assertDontSee('data-acceptable-waitlist', false);
        $this->cancel($second)->assertSee('data-acceptable-waitlist', false)->assertDontSee('data-acceptable="', false)
            ->assertSee('The waitlist has 1 reservation(s) that can be accepted.');

        ReservationOptions::save($this->property, ['show_acceptable_waitlist' => false], null);
        $this->cancel($this->book())->assertDontSee('data-acceptable-waitlist', false);
    }

    private function board(array $meals): int
    {
        return DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'T1B', 'name' => 'Pansiyon', 'type' => 'board', 'is_included_in_rate' => true] + $meals);
    }

    private function block(array $extra = []): Block
    {
        $agent = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'display_name' => 'Örnek Tur']);
        $block = Block::create($extra + ['property_id' => $this->property, 'code' => 'T1BLK', 'name' => 'Örnek Grup', 'type' => 'group', 'status' => 'definite', 'block_status' => 'DEF',
            'profile_id' => $agent, 'start_date' => '2026-12-10', 'end_date' => '2026-12-13', 'rate_code_id' => $this->rate,
            'market_segment_id' => $this->first('pms_market_segments', 'IND'), 'source_code_id' => $this->first('pms_source_codes', 'DIR'), 'include_in_meal_plan' => true]);
        foreach (['2026-12-10', '2026-12-11', '2026-12-12'] as $date) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block->id, 'room_type_id' => $this->type, 'date' => $date, 'allotted' => 5]);
        }

        return $block;
    }

    /** @return array<string, list<int>> tarih => [kahvaltı, öğle, akşam] yetişkin */
    private function meals(): array
    {
        return array_map(fn ($d) => array_column($d, 'adults'), app(MealPlanService::class)->forecast($this->property, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-14')));
    }

    public function test_marked_block_rooms_not_picked_up_are_in_the_meal_forecast_once(): void
    {
        DB::table('pms_rooms')->insert(array_map(fn ($i) => ['property_id' => $this->property, 'room_type_id' => $this->type, 'number' => 'BLK'.$i], range(1, 9)));
        DB::table('pms_rate_codes')->where('id', $this->rate)->update(['package_id' => $this->board(['includes_breakfast' => true, 'includes_lunch' => false, 'includes_dinner' => true])]);
        $block = $this->block(['include_in_meal_plan' => false]);
        $none = array_fill_keys(['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'], [0, 0, 0]);
        $this->assertSame($none, $this->meals());

        // 5 oda × 2 kişi: giriş günü akşam, ara günler kahvaltı + akşam, çıkış günü kahvaltı
        $block->update(['include_in_meal_plan' => true]);
        $all = ['2026-12-10' => [0, 0, 10], '2026-12-11' => [10, 0, 10], '2026-12-12' => [10, 0, 10], '2026-12-13' => [10, 0, 0], '2026-12-14' => [0, 0, 0]];
        $this->assertSame($all, $this->meals());

        // Alınan oda rezervasyonuyla sayılır: toplam değişmez
        $r = $this->book(['block_id' => $block->id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-13']);
        $this->assertSame(1, (int) DB::table('pms_block_inventory')->where('block_id', $block->id)->max('picked_up'));
        $this->assertSame($all, $this->meals());
        $this->assertSame([12, 24], [($b = app(MealPlanService::class)->blocks($this->property, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-14'))[0])['room_nights'], $b['adults']]);
        $this->get('/meal-counts?from=10.12.2026&days=7')->assertOk()->assertSee('data-meal-blocks', false)->assertSee('T1BLK');

        // Bırakılan oda sayılmaz; son gece daha az oda kalırsa fark o gün çıkar (yalnız kahvaltı)
        DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '2026-12-12')->update(['released' => 3]);
        $this->assertSame(['2026-12-12' => [10, 0, 4], '2026-12-13' => [4, 0, 0]], array_intersect_key($this->meals(), ['2026-12-12' => 1, '2026-12-13' => 1]));

        // İptal blok ve kapalı seçenek
        $member = ['2026-12-10' => [0, 0, 2], '2026-12-11' => [2, 0, 2], '2026-12-12' => [2, 0, 2], '2026-12-13' => [2, 0, 0], '2026-12-14' => [0, 0, 0]];
        ReservationOptions::save($this->property, ['blocks_in_meal_plan' => false], null);
        $this->assertSame($member, $this->meals());
        ReservationOptions::save($this->property, ['blocks_in_meal_plan' => true], null);
        $r->update(['status' => 'cancelled']);
        $block->update(['status' => 'cancelled']);
        $this->assertSame($none, $this->meals());
    }

    public function test_block_nationality_and_meal_plan_mark_on_the_form(): void
    {
        DB::table('pms_block_statuses')->where('property_id', $this->property)->update(['can_start' => true]);
        $create = $this->get('/blocks/new?type=group')->assertOk()->assertSee('name="nationality_code"', false);
        $this->assertDoesNotMatchRegularExpression('/type="checkbox" name="include_in_meal_plan"[^>]*checked/', $create->getContent());   // Include by default: kapalı
        $agent = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'display_name' => 'Örnek Tur']);
        $payload = ['code' => 'UYRUK', 'name' => 'Örnek Grup', 'type' => 'group', 'block_status' => DB::table('pms_block_statuses')->where('property_id', $this->property)->where('reservation_status', 'definite')->value('code'),
            'profile_id' => $agent, 'start_date' => '10.12.2026', 'end_date' => '12.12.2026', 'rate_code_id' => $this->rate,
            'market_segment_id' => $this->first('pms_market_segments', 'IND'), 'source_code_id' => $this->first('pms_source_codes', 'DIR'), 'rooms' => [$this->type => 1]];
        $this->post('/blocks', ['nationality_code' => 'XX'] + $payload)->assertSessionHasErrors('nationality_code');
        $this->post('/blocks', ['nationality_code' => 'GB', 'include_in_meal_plan' => '1'] + $payload)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $block = Block::where('code', 'UYRUK')->firstOrFail();
        $this->assertSame(['GB', true], [$block->nationality_code, $block->include_in_meal_plan]);
        $this->get("/blocks/{$block->id}")->assertOk()->assertSee('data-block-nationality', false);

        // Üyenin profiline yazılmaz
        $r = $this->book(['block_id' => $block->id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12']);
        $this->assertNull(DB::table('pms_profiles')->where('id', $r->profile_id)->value('nationality_code'));

        // Seçenekler kapalı: alanlar gizli, kayıtlı değer kalır
        ReservationOptions::save($this->property, ['group_nationality' => false, 'blocks_in_meal_plan' => false], null);
        $this->get("/blocks/{$block->id}/edit")->assertOk()->assertDontSee('name="nationality_code"', false)->assertDontSee('name="include_in_meal_plan"', false);
        $this->put("/blocks/{$block->id}", $payload)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(['GB', true], [$block->fresh()->nationality_code, $block->fresh()->include_in_meal_plan]);

        ReservationOptions::save($this->property, ['blocks_in_meal_plan' => true, 'block_meal_plan_default' => true], null);
        $this->assertMatchesRegularExpression('/type="checkbox" name="include_in_meal_plan"[^>]*checked/', $this->get('/blocks/new?type=group')->getContent());
    }

    public function test_card_shows_original_rate_and_sum_of_extra_charges(): void
    {
        $r = $this->book();
        $this->get("/reservations/{$r->id}")->assertOk()->assertDontSee('data-original-rate', false)->assertSee('data-extra-charges>0,00 TRY', false);

        $manual = $this->book(['manual_amount' => 700, 'arrival_date' => '2026-12-20', 'departure_date' => '2026-12-22']);
        $this->charge($manual, 'daily', 100, 1, '2026-12-20', '2026-12-21');
        $addon = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'T1X', 'name' => 'Ek', 'type' => 'addon', 'is_included_in_rate' => false, 'posting_rhythm' => 'arrival']);
        DB::table('pms_package_elements')->insert(['package_id' => $addon, 'transaction_code_id' => $this->code('100'), 'calc' => 'per_adult', 'amount_adult' => 25]);
        DB::table('pms_reservation_packages')->insert(['reservation_id' => $manual->id, 'package_id' => $addon, 'quantity' => 1, 'date_from' => '2026-12-20', 'date_to' => '2026-12-21']);
        $page = $this->get("/reservations/{$manual->id}")->assertOk()->assertSee('data-original-rate>2.000,00 TRY', false)->assertSee('data-extra-charges>250,00 TRY', false);
        $page->assertSee('data-night-original="2026-12-20">1.000,00', false)->assertSee('data-night-extras="2026-12-20">150,00', false)->assertSee('data-night-extras="2026-12-21">100,00', false);
        $this->assertSame([700.0, 700.0], $manual->nightRows()->pluck('amount')->map(fn ($a) => (float) $a)->all());   // yalnız gösterim

        // Kodda o tarihe fiyat yoksa "—"
        DB::table('pms_rate_amounts')->where('rate_code_id', $this->rate)->delete();
        $this->get("/reservations/{$manual->id}")->assertOk()->assertSee('data-original-rate>—', false);

        ReservationOptions::save($this->property, ['show_original_rate' => false, 'show_extra_charges' => false], null);
        $this->get("/reservations/{$manual->id}")->assertOk()->assertDontSee('data-original-rate', false)->assertDontSee('data-extra-charges', false);
    }

    public function test_defaults_follow_the_hotel_screen(): void
    {
        $o = ReservationOptions::get($this->property);
        $this->assertSame([true, true, true, true, true, true, false], [$o['deposit_include_fixed_charges'], $o['show_acceptable_waitlist'], $o['show_original_rate'],
            $o['show_extra_charges'], $o['group_nationality'], $o['blocks_in_meal_plan'], $o['block_meal_plan_default']]);
        foreach (['general' => 'show_acceptable_waitlist', 'meal_plan' => 'blocks_in_meal_plan', 'rates' => 'show_original_rate', 'block' => 'group_nationality', 'policies' => 'deposit_include_fixed_charges'] as $tab => $flag) {
            $this->get('/settings/reservation-options?tab='.$tab)->assertOk()->assertSee('name="'.$flag.'"', false);
        }
    }
}
