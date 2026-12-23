<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NotedException;
use App\Domain\Migration\Sync\FidelioBalancesGate;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Açık bakiye kapısı (docs/28 §28.8): panel düğmesi, adres, istek kuyruğu ve pms:fidelio-sync --balances yalnız geçiş gecesi koşullarında
 * açık (kip, hazırlık, rezervasyon aktarımı bitti, kontrol listesinde son kapanış + son eşitleme taze işaretli). Kapı açıkken bu testte
 * içeride misafir yoktur: iş "içeride misafir yok" ile biter (kapıdan geçtiğinin kanıtı).
 */
class FidelioBalancesGateTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FidelioSource::class, new FakeFidelioSource([]));
        $this->app->bind(FidelioBalancesGate::class, fn () => new class extends FidelioBalancesGate
        {
            public static bool $ready = true;

            protected function preparing(): bool
            {
                return ! self::$ready;
            }
        });
        app(FidelioSyncService::class)->cursors($this->property);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function mode(string $mode): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => MigrationSettings::KEY], ['value' => json_encode(['mode' => $mode])]);
        MigrationSettings::forget($this->property);
    }

    private function reservations(string $status, ?int $floor = null): void
    {
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => $status, 'floor_id' => $floor]);
    }

    /** @param list<string> $steps */
    private function mark(array $steps, ?string $at = null): void
    {
        app(MigrationCenter::class)->checklist($this->property);
        DB::table('pms_migration_checklist')->where('property_id', $this->property)->update(['done_at' => null]);
        DB::table('pms_migration_checklist')->where('property_id', $this->property)->whereIn('step_key', $steps)->update(['done_at' => $at ?? now(), 'done_by' => $this->user->id]);
    }

    private function night(): void
    {
        $this->mode('parallel');
        $this->reservations('done');
        $this->mark(FidelioBalancesGate::STEPS);
    }

    private function gate(): FidelioBalancesGate
    {
        return app(FidelioBalancesGate::class);
    }

    public function test_each_condition_closes_the_gate_in_order(): void
    {
        $this->mode('off');
        $this->assertSame(FidelioBalancesGate::MODE, $this->gate()->blocker($this->property));
        $this->assertStringContainsString(__('pms.migration.modes.off'), (string) $this->gate()->message($this->property));
        $this->mode('done');
        $this->assertSame(FidelioBalancesGate::MODE, $this->gate()->blocker($this->property), 'geçiş tamamlandıysa bakiye zaten RS PMS\'te');

        $this->mode('sync');
        $this->gate()::$ready = false;
        try {
            $this->assertSame(FidelioBalancesGate::PREPARING, $this->gate()->blocker($this->property));
        } finally {
            $this->gate()::$ready = true;
        }
        $this->assertSame(FidelioBalancesGate::RESERVATIONS, $this->gate()->blocker($this->property), 'rezervasyon aktarımı sürüyor');
        $this->reservations('stopped');
        $this->assertSame(FidelioBalancesGate::RESERVATIONS, $this->gate()->blocker($this->property));
        $this->reservations('active', 500);   // bittikten sonra "Yenileri al": bitmiş sayılır
        $this->assertSame(FidelioBalancesGate::NIGHT, $this->gate()->blocker($this->property));

        $this->mark(['last_audit']);   // son eşitleme işaretsiz
        $this->assertSame(FidelioBalancesGate::NIGHT, $this->gate()->blocker($this->property));
        $this->mark(FidelioBalancesGate::STEPS, now()->subHours(FidelioBalancesGate::MARK_HOURS + 1)->toDateTimeString());   // eski provadan kalan işaret
        $this->assertSame(FidelioBalancesGate::NIGHT, $this->gate()->blocker($this->property), 'eski işaret kapıyı açık tutmaz');
        $this->assertStringContainsString(__('pms.migration.steps.final_sync'), (string) $this->gate()->message($this->property));
        $this->mark(FidelioBalancesGate::STEPS);
        $this->assertNull($this->gate()->blocker($this->property));
        $this->assertNull($this->gate()->message($this->property));

        // Varsayılan (alt sınıfsız) kapı: rezervasyon hazırlık listesindeyken kapalı
        $this->assertSame(in_array('reservations', FidelioSyncService::PREPARING, true) ? FidelioBalancesGate::PREPARING : null,
            (new FidelioBalancesGate)->blocker($this->property));
    }

    public function test_route_queue_and_command_refuse_with_the_reason_and_the_card_shows_it(): void
    {
        $this->mode('parallel');   // rezervasyon aktarımı bitmedi
        $why = __('pms.fidelio_sync.balances_gate.reservations');

        $this->actingAs($this->user)->post(route('setup.fidelio-sync.balances'))->assertRedirect()->assertSessionHasErrors(['sync' => $why]);
        $this->assertSame(0, DB::table('pms_fidelio_sync_requests')->where('kind', 'balances')->count(), 'sıraya girmez');
        try {
            app(FidelioRequests::class)->queue($this->property, 'balances', null, null);
            $this->fail('kuyruk kapıyı sormalı');
        } catch (NotedException $e) {
            $this->assertSame(FidelioBalancesGate::RESERVATIONS, $e->key);
        }
        $this->artisan('pms:fidelio-sync', ['--balances' => true])->expectsOutputToContain($why)->assertFailed();
        $this->assertSame(0, DB::table('pms_fidelio_sync_requests')->where('kind', 'balances')->count());

        // Kart en altta (folyo arşivinden sonra), düğme kapalı, neden yazılı
        $html = $this->actingAs($this->user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-balances-blocker', false)->assertSee($why)->getContent();
        $this->assertGreaterThan(strpos($html, 'data-folio='), strpos($html, 'data-sync-balances'), 'açık bakiyeler kartı en altta');
        $this->assertMatchesRegularExpression('/data-balances-blocker[^<]*<\/p>\s*<div><button class="btn" disabled/', $html);

        // Geçiş gecesi: düğme açık, istek kapıdan geçer (içeride misafir yok)
        $this->night();
        $html = $this->actingAs($this->user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-balances-blocker', false)->getContent();
        $this->assertDoesNotMatchRegularExpression('/data-sync-balances.*?<button class="btn" disabled/s', $html);
        $this->actingAs($this->user)->post(route('setup.fidelio-sync.balances'))->assertSessionHas('status', __('pms.fidelio_sync.queued'));
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $r = DB::table('pms_fidelio_sync_requests')->where('kind', 'balances')->first();
        $this->assertSame(['failed', __('pms.fidelio_sync.err_no_in_house')], [$r->status, MigrationNote::render((string) $r->error)]);
        $this->artisan('pms:fidelio-sync', ['--balances' => true])->expectsOutputToContain(__('pms.fidelio_sync.err_no_in_house'))->assertFailed();
    }

    /** Dev4: istek sıradayken koşul bozulursa iş çalışmaz, neden istekte görünür. */
    public function test_a_queued_request_is_not_run_when_the_gate_closes_meanwhile(): void
    {
        foreach ([
            FidelioBalancesGate::NIGHT => fn () => $this->mark(['last_audit']),   // "son eşitleme" işareti geri alındı
            FidelioBalancesGate::RESERVATIONS => fn () => app(FidelioSyncService::class)->control($this->property, 'reservations', 'restart'),
            FidelioBalancesGate::MODE => fn () => $this->mode('done'),
        ] as $key => $close) {
            $this->night();
            DB::table('pms_fidelio_sync_requests')->delete();
            $this->actingAs($this->user)->post(route('setup.fidelio-sync.balances'))->assertSessionHas('status', __('pms.fidelio_sync.queued'));
            $close();
            $this->assertSame($key, $this->gate()->blocker($this->property));
            $this->artisan('pms:fidelio-sync')->assertSuccessful();
            $r = DB::table('pms_fidelio_sync_requests')->where('kind', 'balances')->first();
            $this->assertSame('failed', $r->status, $key);
            $this->assertStringContainsString($key, (string) $r->error, 'neden anahtarıyla saklanır (ekranın dilinde gösterilir)');
            // HATA-152: adım / kip adları da anahtarla saklanır; ekran hangi dildeyse o dilde okunur
            $params = ['night' => ['@pms.migration.steps.last_audit', '@pms.migration.steps.final_sync'], 'mode' => ['@pms.migration.modes.done']][basename(str_replace('.', '/', $key))] ?? [];
            foreach ($params as $param) {
                $this->assertStringContainsString($param, (string) $r->error);
            }
            foreach (['tr', 'en'] as $locale) {
                app()->setLocale($locale);
                $shown = (string) MigrationNote::render((string) $r->error);
                foreach ($params as $param) {
                    $this->assertStringContainsString(__(substr($param, 1)), $shown, $locale);
                }
                $this->assertStringNotContainsString('@pms', $shown);
            }
            app()->setLocale('tr');
            $this->assertSame(0, DB::table('pms_postings')->where('source', 'import')->count());
            $this->assertNull(app(FidelioSyncService::class)->settings($this->property)['balances_result']);
        }
    }
}
