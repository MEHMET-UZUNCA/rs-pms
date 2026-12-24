<?php

namespace Tests\Feature\Domain;

use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Support\Facades\DB;

/** Suite8 Reservation 2 → "Ask if new rate code has different currency" (Setup.txt 17334–17344). */
class CurrencyChangeQuestionTest extends ReservationFixtureTestCase
{
    private int $eur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->user());
        DB::table('pms_currencies')->insertOrIgnore(['code' => 'EUR', 'name' => 'EUR', 'is_active' => true]);
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => '2026-12-01', 'rate_type' => 'day', 'ratecode_rate' => 40, 'posting_rate' => 40]);
        $this->eur = $this->rateCode('QEUR', ['currency_code' => 'EUR']);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->eur, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 80, 'price_2' => 100]);
    }

    private function ask(bool $on = true): void
    {
        ReservationOptions::save($this->property, ['ask_currency_change' => $on], null);
    }

    public function test_off_by_default_and_nothing_is_asked(): void
    {
        $this->assertFalse(ReservationOptions::get($this->property)['ask_currency_change']);
        $r = $this->book('2026-12-10', '2026-12-12');
        $this->put("/reservations/{$r->id}", $this->cardPayload($r, ['rate_code_id' => $this->eur]))->assertSessionHasNoErrors()->assertSessionMissing('currency_question');
        $this->assertSame('EUR', $r->fresh()->currency_code);
    }

    public function test_question_yes_and_no(): void
    {
        $this->ask();
        $r = $this->book('2026-12-10', '2026-12-12');
        $url = "/reservations/{$r->id}";
        $form = $this->cardPayload($r, ['rate_code_id' => $this->eur, 'guest_comments' => 'yeni not']);
        $question = __('pms.card.currency_question', ['from' => 'TRY', 'to' => 'EUR']);
        $this->from($url)->put($url, $form)->assertSessionHas('currency_question', $question);
        $this->get($url)->assertOk()->assertSee('data-currency-question', false)->assertSee($question);
        $this->assertSame(['TRY', $this->rate, null], [$r->fresh()->currency_code, (int) $r->fresh()->rate_code_id, $r->fresh()->guest_comments]);   // hiçbir şey kaydedilmedi

        $this->from($url)->put($url, $form + ['currency_change' => '0'])->assertSessionMissing('currency_question')->assertSessionHas('warning', [__('pms.card.currency_kept')]);
        $this->assertSame([$this->rate, 'yeni not'], [(int) session()->getOldInput('rate_code_id'), session()->getOldInput('guest_comments')]);
        $this->assertSame('TRY', $r->fresh()->currency_code);

        $this->from($url)->put($url, $form + ['currency_change' => '1'])->assertSessionHasNoErrors()->assertSessionMissing('currency_question');
        $this->assertSame(['EUR', $this->eur, 200.0], [$r->fresh()->currency_code, (int) $r->fresh()->rate_code_id, (float) $r->fresh()->total_room_amount]);
    }

    public function test_same_currency_is_not_asked(): void
    {
        $this->ask();
        $other = $this->rateCode('BAR2');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $other, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 900, 'price_2' => 900]);
        $r = $this->book('2026-12-10', '2026-12-12');
        $this->put("/reservations/{$r->id}", $this->cardPayload($r, ['rate_code_id' => $other]))->assertSessionHasNoErrors()->assertSessionMissing('currency_question');
        $this->assertSame($other, (int) $r->fresh()->rate_code_id);
    }

    /** "Evet"ten sonra overbooking engeli çıkarsa cevap kaybolmaz; iki onay birlikte gönderilir (sonsuz soru döngüsü olmaz). */
    public function test_answer_survives_another_block(): void
    {
        $this->ask();
        $this->book('2026-12-12', '2026-12-13');
        $this->book('2026-12-12', '2026-12-13');
        $r = $this->book('2026-12-10', '2026-12-12');
        $url = "/reservations/{$r->id}";
        $form = $this->cardPayload($r, ['rate_code_id' => $this->eur, 'departure_date' => '13.12.2026', 'currency_change' => '1']);
        $this->from($url)->put($url, $form)->assertSessionHas('overbooking', true)->assertSessionHas('currency_question');
        $this->assertMatchesRegularExpression('/name="currency_change" value="1" required\s+checked/', $this->get($url)->assertOk()->getContent());
        $this->from($url)->put($url, $form + ['overbook' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('EUR', $r->fresh()->currency_code);
    }

    public function test_attaching_to_a_block_with_its_rate_asks_too(): void
    {
        $this->ask();
        $r = $this->book('2026-12-10', '2026-12-12');
        $block = DB::table('pms_blocks')->insertGetId(['property_id' => $this->property, 'profile_id' => $r->profile_id, 'code' => 'BLK', 'name' => 'Blok', 'status' => 'definite', 'start_date' => '2026-12-10',
            'end_date' => '2026-12-12', 'deducts_inventory' => true, 'rate_code_id' => $this->eur]);
        foreach (['2026-12-10', '2026-12-11'] as $d) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block, 'room_type_id' => $this->type, 'date' => $d, 'allotted' => 1, 'picked_up' => 0, 'released' => 0]);
        }
        $retry = $this->post("/reservations/{$r->id}/block", ['block_id' => $block, 'use_block_rate' => 1])->assertSessionHas('error', __('pms.card.currency_question', ['from' => 'TRY', 'to' => 'EUR']))
            ->getSession()->get('currency_retry');
        $this->assertSame([null, 'TRY'], [$r->fresh()->block_id, $r->fresh()->currency_code]);
        $this->post($retry)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame([$block, 'EUR'], [(int) $r->fresh()->block_id, $r->fresh()->currency_code]);
    }

    public function test_setting_is_on_the_exchange_tab(): void
    {
        $this->get('/settings/reservation-options?tab=exchange')->assertOk()->assertSee('name="ask_currency_change"', false)->assertSee(__('pms.options.ask_currency_change'));
        $this->put('/settings/reservation-options', ['tab' => 'exchange', 'refresh_at_check_in' => '1', 'refresh_method' => 'not_automatic', 'refresh_value' => '0', 'refresh_day' => '1', 'ask_currency_change' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(ReservationOptions::get($this->property)['ask_currency_change']);
    }
}
