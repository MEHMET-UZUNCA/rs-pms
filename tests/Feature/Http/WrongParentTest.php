<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Düşük (b): adresteki alt kayıt üst kayda (rezervasyon / paket) ait değilse 404 — boş "kaydedildi" yönlendirmesi değil. */
class WrongParentTest extends DomainTestCase
{
    public function test_child_record_of_another_parent_is_not_found(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        [$a, $b] = Reservation::where('property_id', $this->property)->where('status', 'in_house')->orderBy('id')->take(2)->get()->all();

        // B'nin refakatçisi A'nın adresiyle silinemez
        $guest = DB::table('pms_reservation_guests')->insertGetId(['reservation_id' => $b->id, 'profile_id' => DB::table('pms_profiles')->where('property_id', $this->property)
            ->where('type', 'individual')->whereNotIn('id', [$a->profile_id, $b->profile_id])->value('id'), 'role' => 'accompanying', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user)->delete("/reservations/{$a->id}/guests/{$guest}")->assertNotFound();
        $this->assertTrue(DB::table('pms_reservation_guests')->where('id', $guest)->exists());
        $this->actingAs($user)->from("/reservations/{$b->id}")->delete("/reservations/{$b->id}/guests/{$guest}")->assertRedirect()->assertSessionHas('status');

        $missing = 999999;
        $this->actingAs($user)->delete("/reservations/{$a->id}/packages/{$missing}")->assertNotFound();
        $this->actingAs($user)->delete("/reservations/{$a->id}/fixed-charges/{$missing}")->assertNotFound();
        $this->actingAs($user)->delete("/reservations/{$a->id}/routing/{$missing}")->assertNotFound();
        $this->actingAs($user)->post("/reservations/{$a->id}/deposits/{$missing}", ['status' => 'paid'])->assertNotFound();

        $package = DB::table('pms_packages')->where('property_id', $this->property)->value('id');
        $this->actingAs($user)->delete("/settings/packages/{$package}/elements/{$missing}")->assertNotFound();
        $this->actingAs($user)->put("/settings/packages/{$package}/elements/{$missing}", [])->assertNotFound();
    }
}
