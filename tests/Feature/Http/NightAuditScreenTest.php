<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class NightAuditScreenTest extends DomainTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026: Cohen ve Smith bugün çıkmalı, 4 gelen henüz gelmedi
        $this->manager = $this->user('MUDUR', 'admin');
    }

    private function user(string $name, string $role, array $permissions = []): User
    {
        $user = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $roleId = DB::table('pms_roles')->where('code', $role)->value('id') ?? DB::table('pms_roles')->insertGetId(['code' => $role, 'name' => $role]);
        foreach ($permissions as $p) {
            DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => DB::table('pms_permissions')->where('code', $p)->value('id')]);
        }
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => $roleId]);

        return $user;
    }

    /** Ekranın gönderdiği iş günü (HATA-67) */
    private function form(): array
    {
        return ['business_date' => substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10)];
    }

    public function test_checklist_shows_fidelio_checks_all_stop_by_default(): void
    {
        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('Closing business date 01.12.2026', $html);
        $this->assertStringContainsString('Due out reservations', $html);
        $this->assertStringContainsString('Cohen, David', $html);
        $this->assertStringContainsString('Smith, John', $html);
        $this->assertStringContainsString('Expected reservations (become No Show)', $html);
        $this->assertStringContainsString('Petrov, Sergei', $html);
        $this->assertStringContainsString('name="override[departures_pending]"', $html);
        $this->assertStringContainsString('name="override[arrivals_pending]"', $html);     // Fidelio cevabı Stop → engeller
        foreach (['Answers for Automatic Night Audit', 'Due out financial accounts', 'Expected financial accounts', 'Open cashiers', 'name="answer[arrivals_pending]"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('name="answer[departures_pending]"', $html);   // her zaman Stop
        $this->assertStringContainsString('Start Night Audit', $html);
    }

    public function test_blocked_without_override_then_completes_with_supervisor_reason(): void
    {
        // Düşük d: engelleyen kontroller ekrandaki adlarıyla, iç kodlar değil
        $this->actingAs($this->manager)->post('/night-audit', $this->form())
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Due out reservations') && ! str_contains($e, 'departures_pending') && ! str_contains($e, 'arrivals_pending'));
        $this->assertSame('2026-12-01', DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $this->actingAs($this->manager)->get('/night-audit')->assertSee('Continue Night Audit')->assertSee('data-status="failed"', false);

        // Düşük b: tamamlanma iletisi uzatılanları söyler (SORU-31: Cohen ve Smith bir gece uzatıldı)
        $extended = Reservation::query()->whereHas('profile', fn ($q) => $q->whereIn('last_name', ['Cohen', 'Smith']))->orderBy('id')->pluck('confirmation_number')->all();
        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'Misafirler sabah çıkacak', 'arrivals_pending' => 'Gelmeyenler no-show']])
            ->assertSessionHas('status', 'Business date 01.12.2026 closed. New business date: 02.12.2026. '.__('pms.audit.due_outs_extended', ['list' => implode(', ', $extended)]));

        $this->assertSame('2026-12-02', substr(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));
        // Düşük c: durdurulan denemenin kontrol hatası tamamlanan çalışmada kalmaz
        $this->assertNull(DB::table('pms_night_audit_steps')->where('code', 'checks')->value('error'));
        // Düşük b: uzatılanlar tamamlanan çalışmanın görünümünde (son kapanış ve ?date=) kalır
        foreach (['/night-audit', '/night-audit?date=01.12.2026'] as $url) {
            $html = $this->actingAs($this->manager)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-last-due-outs-extended', $html, $url);
            $this->assertStringContainsString(implode(', ', $extended), $html, $url);
            $this->assertStringNotContainsString('data-last-errors', $html, $url);
        }
        $this->assertSame(4, Reservation::where('status', 'no_show')->count());
        $this->assertStringContainsString('Misafirler sabah çıkacak — MUDUR', DB::table('pms_night_audit_checks')->where('code', 'departures_pending')->value('acknowledged_reason'));

        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('Last closed day 01.12.2026', $html);
        $this->assertStringContainsString('Revenue by department code', $html);
        $this->assertStringContainsString('Completed', $html);
        $this->assertStringContainsString('Closing business date 02.12.2026', $html);
    }

    /** Düşük c: eski çalışmalarda kalmış hata (status completed, adım done) gösterilmez. */
    public function test_completed_run_ignores_stale_step_error(): void
    {
        app(NightAuditService::class)->run($this->property, $this->manager->id, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        DB::table('pms_night_audit_steps')->where('code', 'checks')->update(['error' => 'departures_pending']);   // düzeltme öncesi kayıt
        $html = $this->actingAs($this->manager)->get('/night-audit?date=01.12.2026')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-last-errors', $html);
    }

    public function test_permissions(): void
    {
        $clerk = $this->user('GECE', 'night', ['night_audit.view', 'night_audit.run']);
        $html = $this->actingAs($clerk)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="override[', $html);   // amir onayı yetkisi yok
        $this->actingAs($clerk)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'x']])->assertForbidden();

        $viewer = $this->user('IZLE', 'audit_view', ['night_audit.view']);
        $this->actingAs($viewer)->get('/night-audit')->assertOk()->assertDontSee('Start Night Audit');
        $this->actingAs($viewer)->post('/night-audit', $this->form())->assertForbidden();
    }

    public function test_answers_are_saved_and_continue_lets_audit_pass(): void
    {
        $this->actingAs($this->manager)->put('/night-audit/answers', ['answer' => ['arrivals_pending' => 'continue', 'due_out_accounts' => 'continue']])
            ->assertRedirect('/night-audit')->assertSessionHas('status', 'Night audit answers saved.');
        $answers = NightAuditAnswers::get($this->property);
        $this->assertSame(['continue', 'continue', 'stop', 'stop', 'stop'], [$answers['arrivals_pending'], $answers['due_out_accounts'],
            $answers['no_show_balance'], $answers['expected_accounts'], $answers['departures_pending']]);

        $this->actingAs($this->manager)->put('/night-audit/answers', ['answer' => ['arrivals_pending' => 'maybe']])->assertSessionHasErrors();

        // Gelmeyenler artık yalnız uyarı; çıkışı yapılmamış misafir hâlâ engeller
        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'Sabah çıkacaklar']])->assertSessionHas('status');
        $this->assertSame(4, Reservation::where('status', 'no_show')->count());
    }

    public function test_financial_account_checks(): void
    {
        $fa = Folio::where('folio_number', 'FA-DEMO-1')->firstOrFail();
        $fa->update(['valid_until' => '2026-12-01']);                                  // bugün süresi doluyor
        Folio::where('folio_number', 'FA-DEMO-2')->update(['valid_from' => '2026-12-01']);   // bugün açılması bekleniyor

        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('name="override[due_out_accounts]"', $html);
        $this->assertStringContainsString('name="override[expected_accounts]"', $html);
        $this->assertStringContainsString('FA-DEMO-1', $html);
        $this->assertStringContainsString('FA-DEMO-2', $html);

        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue', 'due_out_accounts' => 'continue', 'expected_accounts' => 'continue'], null);
        $screen = $this->form() + ['override' => ['departures_pending' => 'x']];   // ekranın gösterdiği gün: 01.12
        $this->actingAs($this->manager)->post(route('night-audit.run'), $screen)->assertSessionHas('status');

        // HATA-67: aynı ekrandan ikinci istek (çift tıklama / eski sekme) ilki bittikten sonra gelir: 02.12 kapatılmaz, iş günü bir kez ilerler
        $this->actingAs($this->manager)->post(route('night-audit.run'), $screen)
            ->assertSessionHas('error', __('pms.audit.held').' '.__('pms.err.audit_date_changed', ['date' => '01.12.2026', 'current' => '02.12.2026']));
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));
        $this->assertSame(1, DB::table('pms_night_audit_runs')->where('property_id', $this->property)->count());
        $this->actingAs($this->manager)->post(route('night-audit.run'), ['override' => ['departures_pending' => 'x']])->assertSessionHas('error');   // tarihsiz istek

        $this->assertSame('2026-12-02', $fa->fresh()->valid_until->toDateString());             // bir gün uzatıldı
        $this->assertSame('2026-12-01', Folio::where('folio_number', 'FA-DEMO-2')->first()->actual_from->toDateString());   // açıldı
    }

    public function test_no_show_with_balance_is_a_separate_check(): void
    {
        $petrov = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Petrov'))->firstOrFail();
        $folio = app(FolioService::class)->window($petrov, 1);
        $folio->update(['balance' => -500]);                                           // ön ödeme alınmış

        $checks = app(NightAuditService::class)->preview($this->property);
        $this->assertTrue($checks['no_show_balance']['items']->contains('id', $petrov->id));
        $this->assertFalse($checks['arrivals_pending']['items']->contains('id', $petrov->id));

        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue'], null);
        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'x']])->assertSessionHas('error');
        $this->assertStringContainsString('no_show_balance', (string) DB::table('pms_night_audit_steps')->where('code', 'checks')->value('error'));
    }

    public function test_answers_need_override_permission(): void
    {
        $clerk = $this->user('GECE', 'night', ['night_audit.view', 'night_audit.run']);
        $this->actingAs($clerk)->get('/night-audit')->assertOk()->assertDontSee('name="answer[', false)->assertSee('Answers for Automatic Night Audit');
        $this->actingAs($clerk)->put('/night-audit/answers', ['answer' => ['arrivals_pending' => 'continue']])->assertForbidden();
    }

    public function test_screen_disables_audit_when_business_date_is_today(): void
    {
        $this->actingAs($this->manager)->get('/night-audit')->assertOk()->assertDontSee('data-audit-future', false);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 22:00:00', 'Asia/Nicosia'));   // iş günü 01.12 = bugün
        $this->actingAs($this->manager)->get('/night-audit')->assertOk()->assertSee('data-audit-future', false);
        $this->actingAs($this->manager)->post('/night-audit', $this->form())->assertSessionHas('error');
        $this->assertSame('2026-12-01', DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
    }

    /** HATA-79: atlanan hizmet ücretleri tamamlanma iletisinde ve ekranda; son tamamlanan kapanışın adımları iş günü ilerledikten sonra da görünür. */
    public function test_skipped_service_charges_are_reported_after_completion(): void
    {
        $payment = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->value('id');
        $bad = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'H79B', 'name' => 'Bozuk ikram', 'transaction_code_id' => $payment, 'price' => 100]);
        $guest = Reservation::query()->where('property_id', $this->property)->where('status', 'in_house')->whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        DB::table('pms_reservation_amenities')->insert(['reservation_id' => $guest->id, 'amenity_id' => $bad, 'deliver_date' => '2026-12-01', 'cycle' => 'once',
            'quantity' => 1, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'Sabah çıkacaklar', 'arrivals_pending' => 'No-show']])
            ->assertSessionHas('status', fn ($m) => str_contains($m, '1 service charge(s) could not be posted'))
            ->assertSessionHas('audit_skipped', fn ($l) => count($l) === 1 && str_contains($l[0], 'Bozuk ikram'));
        $this->assertSame('2026-12-02', DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));

        // Yönlendirilen ekranda liste; sonraki açılışta son kapanışın adımları ve uyarısı (iş günü 02.12 için çalışma yok)
        $this->actingAs($this->manager)->withSession(['audit_skipped' => ['1102 · Bozuk ikram: test']])->get('/night-audit')->assertSee('data-audit-skipped', false);
        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('Last night audit (01.12.2026): steps', $html);
        $this->assertStringContainsString('data-last-step="room_charges" data-status="done"', $html);
        $this->assertStringContainsString('data-last-skipped', $html);
        $this->assertStringContainsString('Bozuk ikram', $html);
    }

    /** A6: önceki kapanışın adımları, kontrol uyarıları (amir onayıyla geçilenler) ve özeti tarih seçilerek açılır. */
    public function test_earlier_run_steps_and_warnings_by_date(): void
    {
        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => ['departures_pending' => 'Misafirler sabah çıkacak', 'arrivals_pending' => 'Gelmeyenler no-show']])
            ->assertSessionHas('status');
        $codes = array_keys(NightAuditAnswers::get($this->property));
        NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'Asia/Nicosia'));   // 02.12 kapanabilsin
        $this->actingAs($this->manager)->post('/night-audit', $this->form() + ['override' => array_fill_keys($codes, 'Devam')])->assertSessionHas('status');
        $this->assertSame('2026-12-03', substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10));

        // varsayılan: son kapanış (02.12)
        $html = $this->actingAs($this->manager)->get('/night-audit')->assertOk()->getContent();
        $this->assertStringContainsString('Last night audit (02.12.2026): steps', $html);
        $this->assertStringContainsString('href="'.route('night-audit.index', ['date' => '01.12.2026']).'"', $html);
        $this->assertStringNotContainsString('data-picked-run', $html);

        // 01.12 seçilince o kapanışın adımları, uyarıları ve amir gerekçesi
        $html = $this->actingAs($this->manager)->get('/night-audit?date=01.12.2026')->assertOk()->getContent();
        $this->assertStringContainsString('data-picked-run="2026-12-01"', $html);
        $this->assertStringContainsString('Night audit 01.12.2026: steps and warnings', $html);
        $this->assertStringContainsString('data-last-step="advance_date" data-status="done"', $html);
        $this->assertStringContainsString('data-last-check="departures_pending"', $html);
        $this->assertStringContainsString('Misafirler sabah çıkacak — MUDUR', $html);
        $this->assertStringContainsString('Closed day 01.12.2026', $html);
        $this->assertStringContainsString('Closing business date 03.12.2026', $html);   // kapanış formu yine bugünün

        $this->actingAs($this->manager)->get('/night-audit?date=15.11.2026')->assertOk()->assertSee('data-pick-missing', false)->assertDontSee('data-picked-run', false);
    }
}
