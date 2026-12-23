<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class GuestRequestTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ON', 'name' => 'Ön büro', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
    }

    public function test_request_lifecycle_with_history_and_overdue_badge(): void
    {
        $this->actingAs($this->user)->get('/requests')->assertOk()->assertSee('Guest Requests')->assertSee('No requests.');

        $this->actingAs($this->user)->post('/requests', ['room' => '1102', 'kind' => 'request', 'department' => 'housekeeping', 'priority' => 'high',
            'due_date' => now()->format('d.m.Y'), 'due_time' => now()->addHour()->format('H:i'), 'message' => 'Ekstra yastık'])->assertRedirect('/requests')->assertSessionHas('status');
        $t = DB::table('pms_traces')->sole();
        $this->assertSame(['open', 'high', 'Yılmaz, Ahmet', 'App\Domain\Reservations\Models\Reservation'], [$t->status, $t->priority, $t->guest_name, $t->traceable_type]);
        $this->assertSame((int) DB::table('pms_rooms')->where('number', '1102')->value('id'), (int) $t->room_id);
        $this->actingAs($this->user)->get('/requests')->assertSee('Ekstra yastık')->assertSee('Housekeeping');

        $this->actingAs($this->user)->post("/requests/{$t->id}/status", ['status' => 'in_progress', 'note' => 'Kat görevlisine iletildi'])->assertSessionHas('status');
        $this->actingAs($this->user)->post("/requests/{$t->id}/notes", ['note' => 'Misafir aradı'])->assertSessionHas('status');
        $this->actingAs($this->user)->post("/requests/{$t->id}/status", ['status' => 'done'])->assertSessionHas('status');
        $t = DB::table('pms_traces')->where('id', $t->id)->first();
        $this->assertSame(['done', 1], [$t->status, (int) $t->is_resolved]);
        $this->assertSame(['open', 'in_progress', null, 'done'], DB::table('pms_trace_logs')->where('trace_id', $t->id)->orderBy('id')->pluck('status')->all());
        $this->actingAs($this->user)->get("/requests/{$t->id}")->assertOk()->assertSee('Kat görevlisine iletildi')->assertSee('Misafir aradı');
        $this->actingAs($this->user)->post("/requests/{$t->id}/status", ['status' => 'in_progress'])->assertSessionHas('error');   // kapalı

        // Geciken şikâyet: üst çubukta uyarı ve "Gecikmiş" sekmesi
        $this->actingAs($this->user)->post('/requests', ['kind' => 'complaint', 'department' => 'technical', 'priority' => 'normal', 'guest_name' => 'Lobi',
            'due_date' => now()->subDay()->format('d.m.Y'), 'due_time' => '10:00', 'message' => 'Klima çalışmıyor'])->assertSessionHas('status');
        $this->actingAs($this->user)->get('/')->assertSee('data-requests-badge', false)->assertSee('1 late requests');
        $this->actingAs($this->user)->get('/requests?tab=overdue')->assertSee('Klima çalışmıyor')->assertDontSee('Ekstra yastık');

        $this->actingAs($this->user)->post('/requests', ['room' => '9999', 'kind' => 'request', 'department' => 'fnb', 'priority' => 'normal', 'due_time' => '10:00', 'message' => 'x'])->assertSessionHas('error');
        $this->actingAs($this->user)->post('/requests', ['kind' => 'request', 'department' => 'fnb', 'priority' => 'normal', 'due_time' => '10:00'])->assertSessionHasErrors('message');
    }

    /** Suite8 Traces: gelmemiş rezervasyona tarihli istek; kartta düğme ve açık sayısı. */
    public function test_trace_on_a_future_reservation_from_its_card(): void
    {
        $r = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'confirmed')->orderByDesc('arrival_date')->first();
        $this->actingAs($this->user)->get(route('reservations.edit', $r->id))->assertOk()->assertSee('data-trace-link', false);
        $form = $this->get('/requests?reservation_no='.$r->confirmation_number)->assertOk()->getContent();
        $this->assertStringContainsString('name="reservation_no" value="'.$r->confirmation_number.'"', $form);
        $this->assertDoesNotMatchRegularExpression('/id="request-dialog" data-modal\s+hidden/', $form);   // form açık gelir

        $data = ['kind' => 'request', 'department' => 'fnb', 'priority' => 'normal', 'due_date' => '31.12.2026', 'due_time' => '18:00', 'message' => 'Odaya meyve'];
        $this->post('/requests', $data + ['reservation_no' => $r->confirmation_number])->assertSessionHasNoErrors()->assertSessionHas('status');
        $t = DB::table('pms_traces')->sole();
        $this->assertSame([Reservation::class, (int) $r->id, '2026-12-31'], [$t->traceable_type, (int) $t->traceable_id, substr((string) $t->trace_date, 0, 10)]);
        $this->get('/requests')->assertSee($r->confirmation_number);
        $this->get(route('reservations.edit', $r->id))->assertSee('(1)');
        $this->post('/requests', $data + ['reservation_no' => 'YOK-1'])->assertSessionHasErrors('reservation_no');
    }

    /** Onay no ile yeni trace: kapanmış rezervasyona (iptal / no-show / çıkış) ve iş gününden önceki tarihe reddedilir; var olan kayıt etkilenmez. */
    public function test_new_trace_rejected_for_closed_reservation_or_past_date(): void
    {
        $data = ['kind' => 'request', 'department' => 'fnb', 'priority' => 'normal', 'due_date' => '05.12.2026', 'due_time' => '18:00', 'message' => 'Odaya meyve'];
        $r = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->orderBy('id')->firstOrFail();
        $this->actingAs($this->user)->post('/requests', $data + ['reservation_no' => $r->confirmation_number])->assertSessionHas('status');
        $existing = DB::table('pms_traces')->sole();
        foreach (['cancelled', 'no_show', 'checked_out'] as $status) {
            DB::table('pms_reservations')->where('id', $r->id)->update(['status' => $status]);
            $this->post('/requests', $data + ['reservation_no' => $r->confirmation_number])
                ->assertSessionHas('error', __('pms.req.err_closed_res', ['no' => $r->confirmation_number, 'status' => __('pms.res.statuses.'.$status)]));
        }
        $this->assertSame(1, DB::table('pms_traces')->count(), 'yeni kayıt yok');
        $this->post("/requests/{$existing->id}/notes", ['note' => 'Var olana not eklenir'])->assertSessionHas('status');
        DB::table('pms_reservations')->where('id', $r->id)->update(['status' => 'confirmed']);
        // İş günü 01.12.2026: önceki tarih reddedilir, iş günü kabul
        $this->post('/requests', ['due_date' => '30.11.2026'] + $data + ['reservation_no' => $r->confirmation_number])
            ->assertSessionHas('error', __('pms.req.err_past', ['date' => '01.12.2026']));
        $this->post('/requests', ['due_date' => '01.12.2026'] + $data)->assertSessionHas('status');
        $this->assertSame(2, DB::table('pms_traces')->count());
    }

    public function test_permission(): void
    {
        $acc = User::create(['username' => 'MUH', 'name' => 'Muhasebe', 'email' => 'm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $acc->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($acc)->get('/requests')->assertForbidden();
    }
}
