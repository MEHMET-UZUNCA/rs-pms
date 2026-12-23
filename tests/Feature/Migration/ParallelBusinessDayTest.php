<?php

namespace Tests\Feature\Migration;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Paralel dönemde iş günü (docs/28 §28.3): eski PMS asıl sistemken RS PMS'te gece kapanışı varsayılan kapalı (ekran ve servis aynı denetim,
 * ileti nedenini söyler); pms:health bunu hata değil bilgi sayar; geçiş gecesi kontrol listesinde "iş günü eşit" adımı.
 * DomainTestCase: iş günü 2026-12-01, otel saati 2026-12-02 03:00.
 */
class ParallelBusinessDayTest extends DomainTestCase
{
    private function mode(string $mode, array $modules = []): void
    {
        MigrationSettings::for($this->property)->update(['mode' => $mode] + ($modules ? ['modules' => $modules] : []), null);
        MigrationSettings::forget($this->property);
    }

    private function admin(): User
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $user;
    }

    private function fidelioClosed(?string $date): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => 'fidelio.sync'],
            ['value' => json_encode(['fidelio_closed_date' => $date]), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_night_audit_is_off_by_default_while_the_legacy_pms_is_live_and_says_why(): void
    {
        foreach (['sync', 'parallel'] as $mode) {
            $this->mode($mode);
            $this->assertFalse(MigrationSettings::for($this->property)->nightAuditAllowed(), $mode);
        }
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('paralel dönemde kapanış çalışmamalı');
        } catch (NightAuditException $e) {
            $this->assertSame(__('pms.migration.err_audit_off', ['mode' => __('pms.migration.modes.parallel')]), $e->getMessage());
        }
        $this->assertSame(0, DB::table('pms_night_audit_runs')->count());
        $this->assertStringContainsString('pms:set-business-date', __('pms.migration.err_audit_off'));

        // Ekran: kapat düğmesi yerine neden
        $this->withoutVite();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('night-audit.index'))->assertOk()
            ->assertSee('data-audit-blocked', false)->assertSee('Parallel period: the legacy PMS');

        // Veri aktarımı kipinde not kipin adını söyler, "Paralel dönem" demez
        $this->mode('sync');
        $this->actingAs($admin)->get(route('night-audit.index'))->assertOk()->assertSee('Data transfer: the legacy PMS')->assertDontSee('Parallel period');
        app()->setLocale('tr');
        $this->assertStringStartsWith('Veri aktarımı: eski PMS', (string) NightAuditService::blockedReason(Property::query()->findOrFail($this->property)));
        $this->assertStringNotContainsString('Paralel dönem', (string) NightAuditService::blockedReason(Property::query()->findOrFail($this->property)));

        // Anahtar açıkça açılırsa paralelde de çalışır; geçiş tamamlanınca anahtar yok sayılır
        $this->mode('parallel', ['night_audit' => ['enabled' => true]]);
        $this->assertTrue(MigrationSettings::for($this->property)->nightAuditAllowed());
        $this->assertNull(NightAuditService::blockedReason(Property::query()->findOrFail($this->property)));
        $this->mode('done', ['night_audit' => ['enabled' => false]]);
        $this->assertTrue(MigrationSettings::for($this->property)->nightAuditAllowed());
        $this->get(route('night-audit.index'))->assertOk()->assertDontSee('data-audit-blocked', false);
    }

    /** @return array<string, array{check: string, status: string, detail: string}> */
    private function health(): array
    {
        Artisan::call('pms:health', ['--json' => true, '--min-free-gb' => 0.1]);

        return collect(json_decode(Artisan::output(), true)['checks'])->keyBy('check')->all();
    }

    public function test_health_reports_the_lagging_business_date_as_information_in_the_parallel_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00:00', 'Europe/Nicosia'));
        $this->fidelioClosed('2026-12-05');
        $this->mode('parallel');
        $check = $this->health()['Gece kapanışı (RCK)'];
        $this->assertSame('ok', $check['status']);
        $this->assertStringContainsString('paralel dönem: RS 2026-12-01, Fidelio açık günü 2026-12-06', $check['detail']);

        $this->fidelioClosed(null);
        $this->assertStringContainsString('Fidelio açık günü bilinmiyor', $this->health()['Gece kapanışı (RCK)']['detail']);

        // Canlı kipte (geçiş tamamlandı) bugünkü hata kalır
        $this->mode('done');
        $check = $this->health()['Gece kapanışı (RCK)'];
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('2026-12-01 hâlâ açık', $check['detail']);
    }

    public function test_checklist_has_the_business_date_step_also_for_an_existing_list(): void
    {
        $this->assertContains('business_date', MigrationCenter::CHECKLIST);
        $keys = MigrationCenter::CHECKLIST;
        $this->assertSame(array_search('balances', $keys) + 1, array_search('business_date', $keys));

        // Bu sürümden önce kopyalanmış liste: eksik adım yerine eklenir
        foreach (array_values(array_diff($keys, ['business_date'])) as $i => $step) {
            DB::table('pms_migration_checklist')->insert(['property_id' => $this->property, 'sort' => ($i + 1) * 10, 'step_key' => $step, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->fidelioClosed('2026-12-01');
        $this->mode('parallel');
        $this->assertSame($keys, app(MigrationCenter::class)->checklist($this->property)->pluck('step_key')->all());

        $this->withoutVite();
        $this->actingAs($this->admin())->get(route('setup.migration'))->assertOk()
            ->assertSee(__('pms.migration.steps.business_date'))
            ->assertSee('data-business-date-step', false)
            ->assertSee(__('pms.migration.business_date_now', ['rs' => '01.12.2026', 'legacy' => '02.12.2026']));
    }
}
