<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** İşlem ile sayfa yenilenmesi arasına giren satır özeti isteği soruyu / iletiyi tüketmez; ileti bir kez gösterilir. */
class BackgroundRequestFlashTest extends DomainTestCase
{
    public function test_row_summary_between_action_and_page_keeps_the_message(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $r = Reservation::query()->where('property_id', $this->property)->firstOrFail();

        $this->session([]);
        session()->flash('status', 'ILETI-42');
        session()->save();
        $this->get(route('reservations.summary', $r), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->get(route('reservations.navigator'))->assertOk()->assertSee('ILETI-42');
        $this->get(route('reservations.summary', $r), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->get(route('reservations.navigator'))->assertOk()->assertDontSee('ILETI-42');
    }
}
