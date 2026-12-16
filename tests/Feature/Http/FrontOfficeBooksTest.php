<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Front Desk → Logbook, Luggage · Reservation → Turnaways (docs/08). */
class FrontOfficeBooksTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->makeUser('ADMIN', 'admin');
    }

    private function makeUser(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_logbook_entry_important_alert_read_and_delete(): void
    {
        $this->actingAs($this->user)->get('/logbook')->assertOk()->assertSee('Logbook')->assertSee('No entries.');
        $this->actingAs($this->user)->post('/logbook', ['department' => 'housekeeping', 'category' => 'VIP', 'entry' => '1205 VIP geliyor, çiçek konacak', 'is_important' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->user)->post('/logbook', ['department' => 'nope', 'entry' => 'x'])->assertSessionHasErrors('department');
        $entry = DB::table('pms_logbook_entries')->firstOrFail();
        $this->assertSame([true, 'housekeeping'], [(bool) $entry->is_important, $entry->department]);

        // Başka kullanıcı: ana sayfada uyarı, okuyunca kaybolur; silemez
        $other = $this->makeUser('FO1', 'FOA');
        $this->actingAs($other)->get('/')->assertSee('important entry(ies) you have not read', false);
        $this->actingAs($other)->get('/logbook?okunmamis=1')->assertSee('1205 VIP geliyor');
        $this->actingAs($other)->delete('/logbook/'.$entry->id)->assertSessionHas('error');
        $this->actingAs($other)->post('/logbook/'.$entry->id.'/read')->assertSessionHas('status');
        $this->actingAs($other)->get('/')->assertDontSee('data-logbook-alert', false);
        $this->actingAs($other)->get('/logbook?okunmamis=1')->assertDontSee('1205 VIP geliyor');
        $this->actingAs($this->user)->get('/logbook')->assertSee('FO1');   // okuyanlar
        $this->actingAs($this->user)->delete('/logbook/'.$entry->id)->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_logbook_entries')->count());
    }

    public function test_turnaway_register_summary_and_code_table(): void
    {
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->orderBy('id')->first();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'turnaway')->where('code', 'NOAV')->value('id');
        $this->assertNotNull($reason);
        $this->actingAs($this->user)->get('/turnaway?gelis=24.12.2026&tip='.$type->id)->assertOk()->assertSee('value="24.12.2026"', false);
        $this->actingAs($this->user)->post('/turnaway', ['arrival' => '24.12.2026', 'nights' => 3, 'persons' => 2, 'room_type_id' => $type->id,
            'reason_code_id' => $reason, 'guest_name' => 'Ayşe Demir'])->assertRedirect('/turnaway')->assertSessionHasNoErrors();
        $this->actingAs($this->user)->post('/turnaway', ['arrival' => 'x', 'nights' => 0, 'persons' => 2, 'reason_code_id' => 999])->assertSessionHasErrors(['arrival', 'nights', 'reason_code_id']);
        $row = DB::table('pms_turnaways')->firstOrFail();
        $this->assertSame(['2026-12-24', 3], [$row->arrival_date, (int) $row->nights]);
        $this->actingAs($this->user)->get('/turnaway')->assertSee('Ayşe Demir')->assertSee('No availability')->assertSee('By room type');
        $this->actingAs($this->user)->get('/turnaway?tarih=gelis&bas=01.01.2027&bit=31.01.2027')->assertDontSee('Ayşe Demir');
        $this->actingAs($this->user)->get('/availability')->assertSee('data-turnaway-link', false);
        $this->actingAs($this->user)->get('/settings/codes/turnaway_reasons')->assertOk()->assertSee('NOAV');
        // Kullanılan neden silinemez
        $this->actingAs($this->user)->delete('/turnaway/'.$row->id)->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_turnaways')->count());
    }

    public function test_luggage_store_by_room_or_name_and_release(): void
    {
        $res = DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->where('r.status', 'in_house')->first(['r.id', 'rm.number']);
        $this->actingAs($this->user)->get('/luggage')->assertOk()->assertSee('value="1"', false);   // ilk etiket
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '1', 'pieces' => 3, 'room' => $res->number, 'location' => 'Depo A'])->assertSessionHasNoErrors();
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '1', 'pieces' => 1, 'guest_name' => 'X'])->assertSessionHasErrors('tag_number');
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '2', 'pieces' => 1, 'room' => '9999'])->assertSessionHasErrors('room');
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '2', 'pieces' => 1])->assertSessionHasErrors('room');   // oda ya da ad
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '2', 'pieces' => 2, 'guest_name' => 'Günübirlik misafir'])->assertSessionHasNoErrors();
        $this->assertSame((int) $res->id, (int) DB::table('pms_luggage')->where('tag_number', '1')->value('reservation_id'));
        $this->actingAs($this->user)->get('/luggage')->assertSee('2 tag(s) in storage · 5 piece(s)')->assertSee('value="3"', false);
        $this->actingAs($this->user)->get('/luggage?ara='.$res->number)->assertSee('Depo A')->assertDontSee('Günübirlik misafir');

        $id = DB::table('pms_luggage')->where('tag_number', '1')->value('id');
        $this->actingAs($this->user)->post('/luggage/'.$id.'/release', ['release_note' => 'Misafirin kendisi'])->assertSessionHas('status');
        $this->actingAs($this->user)->post('/luggage/'.$id.'/release')->assertNotFound();   // iki kez teslim yok
        $this->actingAs($this->user)->get('/luggage')->assertDontSee('Depo A');
        $this->actingAs($this->user)->get('/luggage?hepsi=1')->assertSee('Misafirin kendisi');
        // Aynı etiket teslimden sonra yeniden kullanılabilir
        $this->actingAs($this->user)->post('/luggage', ['tag_number' => '1', 'pieces' => 1, 'guest_name' => 'Y'])->assertSessionHasNoErrors();
    }

    public function test_permissions_and_menu(): void
    {
        $hk = $this->makeUser('HK1', 'HKA');
        $this->actingAs($hk)->get('/luggage')->assertForbidden();
        $this->actingAs($this->user)->get('/')->assertSee(route('logbook.index'), false)->assertSee(route('luggage.index'), false)->assertSee(route('turnaways.index'), false);
    }
}
