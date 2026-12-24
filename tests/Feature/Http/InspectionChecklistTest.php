<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** B5: Inspected kontrol listesi şablonları, oda kontrolü ve "zorunlu" seçeneği. */
class InspectionChecklistTest extends DomainTestCase
{
    private User $admin;

    private User $hk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->admin = $this->user('ADM', 'admin');
        $this->hk = $this->user('HKS1', 'HKS');
    }

    private function user(string $name, string $role): User
    {
        $user = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    private function cleanRoom(): object
    {
        $room = DB::table('pms_rooms')->where('property_id', $this->property)->where('fo_status', 'vacant')->where('service_status', 'in_service')->orderBy('number')->first();
        DB::table('pms_rooms')->where('id', $room->id)->update(['hk_status' => 'clean', 'hk_status_changed_at' => now()->subMinute()]);

        return DB::table('pms_rooms')->where('id', $room->id)->first();
    }

    public function test_template_setup_and_inspection_sets_inspected_only_when_required_steps_are_checked(): void
    {
        $this->actingAs($this->admin)->get('/settings/inspection-checklists')->assertOk()->assertSee('Inspection Checklists')->assertSee('No checklist yet.');
        $this->actingAs($this->admin)->post('/settings/inspection-checklists', ['code' => 'gen', 'name' => 'Genel kontrol', 'is_active' => 1,
            'steps' => "*Yatak düzgün\nMinibar dolu\n*Banyo temiz\n\n"])->assertSessionHasNoErrors()->assertSessionHas('status');
        $template = DB::table('pms_checklist_templates')->where('code', 'GEN')->first();
        $this->assertSame('inspection', $template->key);
        $steps = DB::table('pms_checklist_steps')->where('checklist_template_id', $template->id)->orderBy('sequence')->get();
        $this->assertSame(['Yatak düzgün', 'Minibar dolu', 'Banyo temiz'], $steps->pluck('title')->all());
        $this->assertSame([true, false, true], $steps->pluck('is_blocking')->map(fn ($v) => (bool) $v)->all());
        $this->actingAs($this->admin)->post('/settings/inspection-checklists', ['code' => 'X', 'name' => 'Boş', 'steps' => "  \n*"])->assertSessionHasErrors('steps');

        $room = $this->cleanRoom();
        $this->actingAs($this->hk)->get('/housekeeping')->assertSee('href="'.route('housekeeping.inspect', ['room' => $room->number]).'"', false);
        $this->actingAs($this->hk)->get('/housekeeping/inspect/'.$room->number)->assertOk()->assertSee('Yatak düzgün')->assertSee('data-step-required="1"', false);

        // zorunlu "Banyo temiz" işaretlenmedi: kayıt yazılır, oda temiz kalır
        $this->actingAs($this->hk)->post('/housekeeping/inspect/'.$room->number, ['steps' => [$steps[0]->id, $steps[1]->id], 'note' => 'Lavabo lekeli'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Banyo temiz'));
        $this->assertSame('clean', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));
        $this->assertFalse((bool) DB::table('pms_room_inspections')->where('room_id', $room->id)->value('passed'));

        $this->actingAs($this->hk)->post('/housekeeping/inspect/'.$room->number, ['steps' => [$steps[0]->id, $steps[2]->id]])
            ->assertRedirect(route('housekeeping.index'))->assertSessionHas('status');
        $this->assertSame('inspected', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));
        $last = DB::table('pms_room_inspections')->where('room_id', $room->id)->orderByDesc('id')->first();
        $this->assertTrue((bool) $last->passed);
        $this->assertSame([true, false, true], array_column(json_decode($last->results, true), 'ok'));
        $this->actingAs($this->hk)->get('/housekeeping/inspect/'.$room->number)->assertSee('Lavabo lekeli')->assertSee('Not passed')->assertSee('Passed');

        // şablon değişse de geçmiş adımlarıyla okunur
        $this->actingAs($this->admin)->put('/settings/inspection-checklists/'.$template->id, ['code' => 'GEN', 'name' => 'Genel', 'is_active' => 1, 'steps' => 'Tek adım'])->assertSessionHasNoErrors();
        $this->actingAs($this->hk)->get('/housekeeping/inspect/'.$room->number)->assertSee('Tek adım')->assertSee('Minibar dolu');   // son kontrolde işaretlenmeyen
    }

    public function test_room_type_template_wins_and_no_template_sets_inspected_directly(): void
    {
        $room = $this->cleanRoom();
        $this->actingAs($this->hk)->get('/housekeeping/inspect/'.$room->number)->assertOk()->assertSee('data-no-checklist', false);
        $general = DB::table('pms_checklist_templates')->insertGetId(['property_id' => $this->property, 'key' => 'inspection', 'code' => 'GEN', 'name' => 'Genel', 'is_active' => true]);
        DB::table('pms_checklist_steps')->insert(['checklist_template_id' => $general, 'sequence' => 1, 'title' => 'Genel adım', 'is_blocking' => true]);
        $typed = DB::table('pms_checklist_templates')->insertGetId(['property_id' => $this->property, 'key' => 'inspection', 'code' => 'TYP', 'name' => 'Tipe özel', 'room_type_id' => $room->room_type_id, 'is_active' => true]);
        DB::table('pms_checklist_steps')->insert(['checklist_template_id' => $typed, 'sequence' => 1, 'title' => 'Tipe özel adım', 'is_blocking' => false]);
        $this->actingAs($this->hk)->get('/housekeeping/inspect/'.$room->number)->assertSee('Tipe özel adım')->assertDontSee('Genel adım');

        // tipe özel listede zorunlu adım yok: işaretsiz de geçer
        $this->actingAs($this->hk)->post('/housekeeping/inspect/'.$room->number, ['back' => 'mobile'])->assertRedirect(route('housekeeping.mobile'));
        $this->assertSame('inspected', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));
        $this->assertSame($typed, (int) DB::table('pms_room_inspections')->where('room_id', $room->id)->value('template_id'));
    }

    public function test_required_option_blocks_bulk_inspected_without_a_passed_inspection(): void
    {
        $general = DB::table('pms_checklist_templates')->insertGetId(['property_id' => $this->property, 'key' => 'inspection', 'code' => 'GEN', 'name' => 'Genel', 'is_active' => true]);
        $step = DB::table('pms_checklist_steps')->insertGetId(['checklist_template_id' => $general, 'sequence' => 1, 'title' => 'Yatak', 'is_blocking' => true]);
        $room = $this->cleanRoom();

        // Varsayılan (Suite8): isteğe bağlı — toplu INS çalışır
        $this->assertSame('optional', ReservationOptions::get($this->property)['inspection_checklist']);
        $this->actingAs($this->admin)->get('/settings/reservation-options?tab=room_status')->assertOk()->assertSee('name="inspection_checklist"', false)->assertSee('Optional — Default (Suite8)');
        $this->actingAs($this->hk)->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'INS'])->assertSessionHas('status');
        $this->assertSame('inspected', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));

        ReservationOptions::save($this->property, ['inspection_checklist' => 'required'], null);
        $room = $this->cleanRoom();
        $other = DB::table('pms_rooms')->where('property_id', $this->property)->where('id', '!=', $room->id)->where('hk_status', 'inspected')->first();
        $this->actingAs($this->hk)->post('/housekeeping/status', ['rooms' => [$room->id], 'code' => 'INS'])->assertSessionHas('error', fn ($m) => str_contains($m, $room->number));
        $this->assertSame('clean', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));
        // geçen kontrol: oda Inspected olur; sonra toplu INS de engellenmez (zaten Inspected)
        $this->actingAs($this->hk)->post('/housekeeping/inspect/'.$room->number, ['steps' => [$step]])->assertSessionHas('status');
        $this->assertSame('inspected', DB::table('pms_rooms')->where('id', $room->id)->value('hk_status'));
        $this->actingAs($this->hk)->post('/housekeeping/status', ['rooms' => array_filter([$room->id, $other?->id]), 'code' => 'INS'])->assertSessionHas('status');
        // seçenek ekrandan değişir
        $this->assertSame('required', ReservationOptions::get($this->property)['inspection_checklist']);
    }
}
