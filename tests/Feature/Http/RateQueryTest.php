<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class RateQueryTest extends DomainTestCase
{
    public function test_grid_shows_rate_code_by_room_type_with_restrictions_and_books_from_a_cell(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $ymf = (int) DB::table('pms_room_types')->where('code', 'YMF')->value('id');
        $other = DB::table('pms_room_types')->where('property_id', $this->property)->where('is_pseudo', false)->where('id', '!=', $ymf)->orderBy('id')->first(['id', 'code']);
        $room100 = DB::table('pms_rate_codes')->where('code', 'BAR')->value('room_transaction_code_id');
        $cat = DB::table('pms_rate_categories')->insertGetId(['property_id' => $this->property, 'code' => 'RQ', 'name' => 'Sorgu']);
        $code = fn (string $c) => DB::table('pms_rate_codes')->insertGetId(['property_id' => $this->property, 'rate_category_id' => $cat, 'code' => $c, 'name' => $c.' fiyat',
            'currency_code' => 'EUR', 'room_transaction_code_id' => $room100, 'is_active' => true]);
        $rqa = $code('RQA');
        $code('RQB');                                      // fiyatı yok: listelenmez
        $arrival = $bd->addDays(2);
        foreach ([[$ymf, 100], [$other->id, 150]] as [$type, $price]) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rqa, 'room_type_id' => $type, 'date_from' => $bd->toDateString(), 'date_to' => $bd->addDays(30)->toDateString(), 'price_2' => $price]);
        }
        DB::table('pms_rate_restrictions')->insert(['property_id' => $this->property, 'rate_code_id' => $rqa, 'room_type_id' => $other->id, 'date' => $arrival->addDay()->toDateString(), 'is_closed' => true]);

        $html = $this->actingAs($user)->get('/rate-query?arrival='.$arrival->format('d.m.Y').'&nights=3&adults=2&category='.$cat)->assertOk()
            ->assertSee('data-rate-query-table', false)->getContent();
        $this->assertStringContainsString('data-cell="RQA/YMF"', $html);
        $this->assertStringNotContainsString('RQB', $html);
        $this->assertMatchesRegularExpression('/data-cell="RQA\/YMF" data-ok="1">\s*<a[^>]*>300,00</', $html);           // 3 × 100
        $this->assertMatchesRegularExpression('/data-cell="RQA\/'.$other->code.'" data-ok="0">\s*<a[^>]*>450,00</', $html); // kapalı gün
        $this->assertStringContainsString(e(__('pms.rr.err_closed', ['dates' => $arrival->addDay()->format('d.m.Y')])), $html);
        $link = route('reservations.create', ['arrival' => $arrival->format('d.m.Y'), 'departure' => $arrival->addDays(3)->format('d.m.Y'), 'room_type' => $ymf, 'rate' => $rqa, 'adults' => 2, 'children' => 0]);
        $this->assertStringContainsString(e($link), $html);
        $this->actingAs($user)->get($link)->assertOk();

        $this->actingAs($user)->get('/rate-query?arrival='.$arrival->format('d.m.Y').'&nights=3&category=999999')->assertOk()->assertSee('RQA');   // geçersiz kategori: hepsi
    }
}
