<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\ScheduledTaskService;
use App\Mail\ScheduledReportMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domain\DomainTestCase;

/** Zamanlanmış görevler (Fidelio Scheduled tasks): e-posta / dosya, ritim, şimdi çalıştır, kapanıştan sonra. */
class ScheduledTaskTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        Storage::fake('local');
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_fidelio_default_tasks_and_screen(): void
    {
        $this->assertSame(15, DB::table('pms_scheduled_tasks')->where('property_id', $this->property)->count());
        $this->actingAs($this->user)->get('/settings/scheduled-tasks')->assertOk()->assertSee('C4401-freerooms-0800')->assertSee('After night audit')->assertSee('data-scheduled-tasks', false);
        $this->actingAs($this->user)->get('/settings/scheduled-tasks/new')->assertOk()->assertSee('data-task-form', false);
    }

    public function test_daily_email_task_runs_on_time_and_moves_to_next_day(): void
    {
        Mail::fake();
        $this->travelTo(now('Asia/Nicosia')->setTime(7, 0));   // otel saati 07:00
        $this->actingAs($this->user)->post('/settings/scheduled-tasks', ['name' => 'Free rooms morning', 'report' => 'free_rooms', 'date_mode' => 'today',
            'range_days' => 7, 'format' => 'both', 'destination' => 'email', 'recipients' => 'v8report@rockshotel.com, gm@rockshotel.com', 'file_name' => 'freerooms-{date}',
            'rhythm' => 'daily', 'run_time' => '08:00', 'is_active' => 1])->assertSessionHasNoErrors();
        $task = DB::table('pms_scheduled_tasks')->where('name', 'Free rooms morning')->first();
        $this->assertSame(now('Asia/Nicosia')->setTime(8, 0)->setTimezone(config('app.timezone'))->toDateTimeString(), (string) $task->next_run_at);

        $this->artisan('pms:scheduled-tasks')->assertSuccessful();
        Mail::assertNothingSent();   // henüz zamanı gelmedi
        $this->travel(61)->minutes();
        $this->artisan('pms:scheduled-tasks')->assertSuccessful();
        Mail::assertSent(ScheduledReportMail::class, fn ($m) => $m->hasTo('gm@rockshotel.com') && count($m->files) === 2
            && str_starts_with(array_key_first($m->files), 'freerooms-') && str_starts_with($m->files[array_key_first($m->files)], "\xEF\xBB\xBF"));
        $task = DB::table('pms_scheduled_tasks')->where('id', $task->id)->first();
        Mail::assertSent(ScheduledReportMail::class, function ($m) {   // ek dışarıda açılır: logo gömülü, iç adres / betik yok
            $html = collect($m->files)->first(fn ($c, $name) => str_ends_with($name, '.html'));
            $this->assertStringContainsString('src="data:image/svg+xml;base64,', $html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertDoesNotMatchRegularExpression('/(src|href)="(?!data:)/', $html);

            return true;
        });
        $this->assertSame('ok', $task->last_status);
        $this->assertSame(now('Asia/Nicosia')->addDay()->setTime(8, 0)->setTimezone(config('app.timezone'))->toDateTimeString(), (string) $task->next_run_at);
        $this->assertSame(1, DB::table('pms_scheduled_task_runs')->where('scheduled_task_id', $task->id)->count());
    }

    public function test_run_now_after_audit_file_and_download(): void
    {
        $task = DB::table('pms_scheduled_tasks')->where('name', 'P4707 Nationality statistic')->first();
        $this->actingAs($this->user)->post("/settings/scheduled-tasks/{$task->id}/run")->assertSessionHas('status');
        $run = DB::table('pms_scheduled_task_runs')->where('scheduled_task_id', $task->id)->first();
        $files = json_decode($run->files, true);
        $this->assertCount(2, $files);
        Storage::disk('local')->assertExists($files[0]);
        $this->actingAs($this->user)->get("/settings/scheduled-tasks?selected={$task->id}")->assertOk()->assertSee(basename($files[0]));
        $this->actingAs($this->user)->get("/settings/scheduled-tasks/{$task->id}/runs/{$run->id}/0")->assertOk();
        $this->assertNull(DB::table('pms_scheduled_tasks')->where('id', $task->id)->value('next_run_at'));   // kapanıştan sonra: saat yok

        $count = app(ScheduledTaskService::class)->runAfterAudit($this->property, '2026-11-30');
        $this->assertSame(10, $count);
        $this->assertSame(11, DB::table('pms_scheduled_task_runs')->where('status', 'ok')->count());
    }

    public function test_weekly_and_monthly_next_run_and_errors(): void
    {
        $svc = app(ScheduledTaskService::class);
        $property = Property::find($this->property);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Nicosia'));   // Çarşamba
        $weekly = (object) ['rhythm' => 'weekly', 'run_time' => '09:30', 'weekdays' => '[1,5]', 'month_day' => null, 'is_active' => true, 'next_run_at' => null];
        $this->assertSame('2026-12-04 09:30:00', $svc->nextRun($weekly, $property, CarbonImmutable::now()));   // Cuma 09:30 Kıbrıs (HATA-142: kayıt otel saatinde)
        $monthly = (object) ['rhythm' => 'monthly', 'run_time' => '06:00', 'weekdays' => null, 'month_day' => 1, 'is_active' => true, 'next_run_at' => null];
        $this->assertSame('2027-01-01 06:00:00', $svc->nextRun($monthly, $property, CarbonImmutable::now()));

        $bad = ['name' => 'x', 'report' => 'manager', 'date_mode' => 'business_date', 'format' => 'excel',
            'destination' => 'email', 'recipients' => 'not-an-email', 'rhythm' => 'weekly', 'run_time' => '08:00'];
        $this->actingAs($this->user)->post('/settings/scheduled-tasks', $bad)->assertSessionHasErrors('weekdays');
        $this->actingAs($this->user)->post('/settings/scheduled-tasks', ['weekdays' => [1]] + $bad)->assertSessionHasErrors('recipients');
    }
}
