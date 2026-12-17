<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class AvailabilityScreenTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ON', 'name' => 'Ön büro', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
    }

    public function test_availability_by_room_type_and_day(): void
    {
        $html = $this->actingAs($this->user)->get('/availability')->assertOk()->getContent();
        $this->assertStringContainsString('Availability', $html);
        $this->assertStringContainsString('<br>14.12', $html);
        $this->assertStringNotContainsString('<br>15.12', $html);

        $ymf = DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'YMF')->first();
        $physical = DB::table('pms_rooms')->where('room_type_id', $ymf->id)->where('is_active', true)->where('is_pseudo', false)->count();
        $sold = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('n.room_type_id', $ymf->id)
            ->where('n.stay_date', '2026-12-01')->whereIn('r.status', ['confirmed', 'in_house'])->count();
        $this->assertGreaterThan(0, $sold);
        $this->assertMatchesRegularExpression('/data-type="YMF" href="[^"]*room_type='.$ymf->id.'[^"]*">'.($physical - $sold).'</', $html);

        // Tıklayınca o tip ve tarihle yeni rezervasyon
        $card = $this->actingAs($this->user)->get('/reservations/new?room_type='.$ymf->id.'&arrival=05.12.2026&departure=06.12.2026')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$ymf->id.'"[^>]*selected/', $card);
        $this->assertStringContainsString('value="05.12.2026"', $card);

        $this->actingAs($this->user)->get('/availability?days=7&from=%2B7')->assertOk()->assertSee('<br>08.12', false)->assertDontSee('<br>15.12', false);
        $this->actingAs($this->user)->get('/')->assertSee(route('availability.index'), false);
    }

    /** EKSIK-47: GET hesaplanmış günleri yeniden hesaplamaz (yalnız okur); eksik gün hesaplanır; "Yeniden hesapla" düğmesi kaynağa uydurur. */
    public function test_get_reads_inventory_and_rebuild_button_recalculates(): void
    {
        $this->actingAs($this->user)->get('/availability')->assertOk()->assertSee(route('availability.rebuild', ['from' => '01.12.2026', 'days' => 14]));
        $ymf = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'YMF')->value('id');
        $cell = fn () => (int) DB::table('pms_inventory_daily')->where('room_type_id', $ymf)->where('date', '2026-12-05')->value('available');
        $real = $cell();
        DB::table('pms_inventory_daily')->where('room_type_id', $ymf)->where('date', '2026-12-05')->update(['available' => 99]);   // bayat tablo

        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });
        $this->actingAs($this->user)->get('/availability')->assertOk();
        $this->assertSame(99, $cell(), 'GET yeniden hesaplamamalı');
        $this->assertLessThan(200, $queries);

        $this->actingAs($this->user)->post(route('availability.rebuild', ['from' => '01.12.2026', 'days' => 14]))
            ->assertRedirect(route('availability.index', ['from' => '01.12.2026', 'days' => 14]))->assertSessionHas('status', __('pms.avail.rebuilt'));
        $this->assertSame($real, $cell());

        // Hiç hesaplanmamış ileri tarih: açılışta hesaplanır
        DB::table('pms_inventory_daily')->where('date', '>=', '2027-03-01')->delete();
        $this->actingAs($this->user)->get('/availability?from=01.03.2027&days=7')->assertOk();
        $types = DB::table('pms_room_types')->where('property_id', $this->property)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $this->assertSame($types * 7, DB::table('pms_inventory_daily')->whereBetween('date', ['2027-03-01', '2027-03-07'])->count());
    }
}
