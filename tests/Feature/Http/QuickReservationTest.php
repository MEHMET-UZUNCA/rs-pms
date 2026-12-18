<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Services\AvailabilityService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class QuickReservationTest extends DomainTestCase
{
    public function test_shows_availability_and_stay_price_and_prefills_the_card(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $type = DB::table('pms_room_types')->where('code', 'YMF')->value('id');
        $rate = DB::table('pms_rate_codes')->where('code', 'BAR')->value('id');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => $bd->toDateString(), 'date_to' => $bd->addDays(30)->toDateString(), 'price_2' => 5000]);
        app(AvailabilityService::class)->rebuild($this->property, $bd, $bd->addDays(5));

        $html = $this->actingAs($user)->get('/quick-reservation?arrival='.$bd->addDay()->format('d.m.Y').'&nights=3&adults=2&rate='.$rate)->assertOk()
            ->assertSee('data-quick-table', false)->getContent();
        $this->assertStringContainsString('15.000,00', $html);   // 3 gece × 5.000
        $this->assertStringContainsString('5.000,00', $html);
        $this->assertStringContainsString('data-quick-book="YMF"', $html);

        // Düşük e (Suite8): tarih için fiyatı olmayan oda tipi "müsait değil", rezervasyon düğmesi yok
        $other = DB::table('pms_room_types')->where('property_id', $this->property)->where('id', '!=', $type)->orderBy('id')->first();
        DB::table('pms_rate_amounts')->where('rate_code_id', $rate)->where('room_type_id', $other->id)->delete();
        $html = $this->actingAs($user)->get('/quick-reservation?arrival='.$bd->addDay()->format('d.m.Y').'&nights=3&adults=2&rate='.$rate)->assertOk()->getContent();
        $this->assertStringContainsString('data-quick-unpriced="'.$other->code.'"', $html);
        $this->assertStringNotContainsString('data-quick-book="'.$other->code.'"', $html);
        $this->assertStringContainsString('data-quick-book="YMF"', $html);

        $card = $this->actingAs($user)->get('/reservations/new?arrival='.$bd->addDay()->format('d.m.Y').'&departure='.$bd->addDays(4)->format('d.m.Y').'&room_type='.$type.'&rate='.$rate.'&adults=3')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$rate.'"[^>]*selected/', $card);
        $this->assertMatchesRegularExpression('/name="adults"[^>]*value="3"/', $card);
    }
}
