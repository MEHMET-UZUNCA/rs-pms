<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * pms:set-business-date (docs/28 §28.3): canlıya geçiş gecesi RS PMS iş günü Fidelio'nun açık iş gününe eşitlenir. Yalnız hiç gece
 * kapanışı yapılmamış ve RS PMS'te doğmuş mali kayıt yokken; aktarımla gelen kayıt (source import + legacy_id) engel değildir.
 * DomainTestCase: iş günü 2026-12-01, otel saati 2026-12-02 03:00.
 */
class SetBusinessDateTest extends DomainTestCase
{
    private function bd(): string
    {
        return substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
    }

    private static function row(string $name, int $count): string
    {
        return mb_str_pad($name, 41).' '.$count;
    }

    private function inMaintenance(callable $run): void
    {
        app()->maintenanceMode()->activate([]);
        try {
            $run();
        } finally {
            app()->maintenanceMode()->deactivate();
        }
    }

    private function folio(): int
    {
        return DB::table('pms_folios')->insertGetId(['property_id' => $this->property, 'folio_number' => 'F-'.uniqid(), 'status' => 'open',
            'opened_business_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function posting(string $source, ?string $legacyId): void
    {
        DB::table('pms_postings')->insert(['property_id' => $this->property, 'folio_id' => $this->folio(), 'transaction_code_id' => $this->code('100'),
            'business_date' => '2026-12-01', 'kind' => 'charge', 'description' => 'Bakiye', 'amount' => 100, 'net_amount' => 100, 'quantity' => 1, 'unit_price' => 100, 'source' => $source,
            'legacy_id' => $legacyId, 'created_at' => now()]);
    }

    public function test_dry_run_shows_old_new_and_affected_reservations_without_writing(): void
    {
        $type = $this->roomType();
        $rate = $this->rateCode();
        $this->reservation($type, $rate, '2026-12-02', 2);                    // yeni günde gelen
        $this->reservation($type, $rate, '2026-11-30', 5, 'in_house');        // içeride
        $this->reservation($type, $rate, '2026-11-25', 2, 'in_house');        // çıkışı geçmiş içeride
        $this->reservation($type, $rate, '2026-11-30', 3, 'tentative');       // gelişi geçmiş opsiyon

        $this->artisan('pms:set-business-date', ['date' => '2026-12-02', '--dry-run' => true])
            ->expectsOutputToContain('2026-12-01 → 2026-12-02')
            ->expectsOutputToContain(self::row('Yeni günde gelen (kesin / opsiyon)', 1))
            ->expectsOutputToContain(self::row('İçerideki misafir', 2))
            ->expectsOutputToContain(self::row('Çıkışı yeni günden önce olan içerideki', 1))
            ->expectsOutputToContain(self::row('Gelişi geçmiş kesin / opsiyon', 1))
            ->expectsOutputToContain('Deneme: hiçbir şey yazılmadı.')
            ->assertExitCode(0);
        $this->assertSame('2026-12-01', $this->bd());
        $this->assertSame(0, DB::table('pms_audit_logs')->where('action', 'business_date_set')->count());
    }

    public function test_sets_date_in_maintenance_with_confirmation_and_records_it(): void
    {
        $type = $this->roomType();
        $this->posting('import', 'BAL-1');   // aktarımla gelen bakiye engel değil
        DB::table('pms_invoices')->insert(['property_id' => $this->property, 'folio_id' => $this->folio(), 'invoice_number' => 'E-1', 'bill_to_name' => 'Aktarım', 'currency_code' => 'TRY', 'business_date' => '2026-11-30',
            'legacy_id' => 'INV-1', 'created_at' => now(), 'updated_at' => now()]);

        $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
            ->expectsConfirmation('İş günü 2026-12-02 olarak ayarlansın mı?', 'yes')
            ->expectsOutputToContain('İş günü 2026-12-02 olarak ayarlandı.')
            ->assertExitCode(0));

        $this->assertSame('2026-12-02', $this->bd());
        $this->assertSame('open', DB::table('pms_business_dates')->where('property_id', $this->property)->where('business_date', '2026-12-02')->value('status'));
        $log = DB::table('pms_audit_logs')->where('action', 'business_date_set')->first();
        $this->assertNotNull($log);
        $this->assertSame(['current_business_date' => '2026-12-01'], json_decode($log->old_values, true));
        $this->assertSame(['current_business_date' => '2026-12-02'], json_decode($log->new_values, true));
        $this->assertSame('console', $log->source);
        // Müsaitlik yeni günden yeniden kuruldu
        $this->assertTrue(DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $type)->where('date', '2026-12-02')->exists());
    }

    /** gelistirme/rezervasyon: no-show adımı geliş ≤ kapanan gün; ceza yalnız kapanan günün gelişine. */
    public function test_past_arrivals_become_no_show_without_penalty_on_the_first_audit(): void
    {
        $type = $this->roomType();
        $rate = $this->rateCode();
        $past = $this->reservation($type, $rate, '2026-11-28', 6);
        $today = $this->reservation($type, $rate, '2026-12-02', 2, 'tentative');
        $this->artisan('pms:set-business-date', ['date' => '2026-12-02', '--dry-run' => true])
            ->expectsOutputToContain('ilk gece kapanışında no-show olur (cezasız')->assertExitCode(0);
        $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
            ->expectsConfirmation('İş günü 2026-12-02 olarak ayarlansın mı?', 'yes')->assertExitCode(0));

        $policy = DB::table('pms_cancellation_policies')->insertGetId(['property_id' => $this->property, 'code' => 'NS', 'name' => 'No-show']);
        DB::table('pms_cancellation_policy_rules')->insert(['policy_id' => $policy, 'days_before_arrival' => 0, 'penalty_type' => 'amount', 'penalty_value' => 50, 'applies_to_no_show' => true]);
        DB::table('pms_reservations')->whereIn('id', [$past, $today])->update(['cancellation_policy_id' => $policy]);
        DB::table('pms_reservation_types')->update(['is_guaranteed' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'Europe/Nicosia'));
        GlobalSettings::save($this->property, 'billing', ['night_audit_no_show_penalty' => true], null);
        NightAuditAnswers::save($this->property, ['arrivals_pending' => 'continue'], null);
        app(NightAuditService::class)->run($this->property);

        $this->assertSame(['no_show', 'no_show'], DB::table('pms_reservations')->whereIn('id', [$past, $today])->orderBy('id')->pluck('status')->all());
        $this->assertSame('2026-12-03', $this->bd());
        // no-show cezası yalnız kapanan günün (02.12) gelişine; gelişi geçmiş olana yazılmaz
        $this->assertSame([$today], DB::table('pms_postings')->where('source', 'no_show_penalty')->pluck('reservation_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_declined_confirmation_changes_nothing(): void
    {
        $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
            ->expectsConfirmation('İş günü 2026-12-02 olarak ayarlansın mı?', 'no')
            ->assertExitCode(1));
        $this->assertSame('2026-12-01', $this->bd());
    }

    public function test_requires_maintenance_and_rejects_future_or_bad_dates(): void
    {
        $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])->expectsOutputToContain('Önce bakım modu')->assertExitCode(1);
        $this->artisan('pms:set-business-date', ['date' => '2026-12-03', '--dry-run' => true])->expectsOutputToContain('otelin bugününden (2026-12-02) ileri')->assertExitCode(1);
        $this->artisan('pms:set-business-date', ['date' => '2026-13-01', '--dry-run' => true])->expectsOutputToContain('YYYY-AA-GG')->assertExitCode(1);
        $this->artisan('pms:set-business-date', ['date' => '2026-12-01', '--dry-run' => true])->expectsOutputToContain('zaten 2026-12-01')->assertExitCode(0);
    }

    public function test_moving_back_is_refused_when_imported_records_are_dated_later(): void
    {
        $this->artisan('pms:set-business-date', ['date' => '2026-11-30', '--dry-run' => true])->expectsOutputToContain('Deneme: hiçbir şey yazılmadı.')->assertExitCode(0);
        $this->posting('import', 'BAL-1');   // iş günü 2026-12-01'de aktarıldı
        $this->artisan('pms:set-business-date', ['date' => '2026-11-30', '--dry-run' => true])
            ->expectsOutputToContain('2026-12-01 → 2026-11-30 (geri)')->expectsOutputToContain('1 aktarım kaydı')->assertExitCode(1);
    }

    public function test_refuses_after_any_night_audit_without_override(): void
    {
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-11-30', 'status' => 'completed',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
            ->expectsOutputToContain('gece kapanışı yapılmış')->assertExitCode(1));
        $this->assertSame('2026-12-01', $this->bd());
    }

    /** @return array<string, array{0: \Closure(self): void, 1: string}> */
    public static function rsBornRecords(): array
    {
        return [
            'RS PMS folyo kaydı' => [fn (self $t) => $t->posting('manual', null), 'Folyo kaydı (RS PMS)'],
            'legacy_id\'siz import (belirsiz)' => [fn (self $t) => $t->posting('import', null), 'Folyo kaydı (RS PMS)'],
            'eski kimlikli ama import olmayan (belirsiz)' => [fn (self $t) => $t->posting('simphony', 'X-1'), 'Folyo kaydı (RS PMS)'],
            'RS PMS faturası' => [fn (self $t) => DB::table('pms_invoices')->insert(['property_id' => $t->property, 'folio_id' => $t->folio(), 'invoice_number' => 'E-2', 'bill_to_name' => 'RS', 'currency_code' => 'TRY',
                'business_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]), 'Fatura (RS PMS)'],
            'kasa vardiyası' => [fn (self $t) => DB::table('pms_cashier_shifts')->insert(['property_id' => $t->property, 'cashier_id' => DB::table('pms_cashiers')->value('id')
                ?? DB::table('pms_cashiers')->insertGetId(['property_id' => $t->property, 'number' => 9, 'name' => 'K']), 'business_date' => '2026-12-01', 'status' => 'closed',
                'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]), 'Kasa vardiyası'],
        ];
    }

    #[DataProvider('rsBornRecords')]
    public function test_refuses_when_records_born_in_rs_pms_exist(\Closure $make, string $label): void
    {
        $make($this);
        $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
            ->expectsOutputToContain($label)->expectsOutputToContain('RS PMS\'te doğmuş kayıt var')->assertExitCode(1));
        $this->assertSame('2026-12-01', $this->bd());
    }

    public function test_refuses_while_night_audit_lock_is_held(): void
    {
        $lock = Cache::lock('pms:night-audit:'.$this->property, 60);
        $this->assertTrue($lock->get());
        try {
            $this->inMaintenance(fn () => $this->artisan('pms:set-business-date', ['date' => '2026-12-02'])
                ->expectsOutputToContain('Gece kapanışı kilidi tutuluyor')->assertExitCode(1));
        } finally {
            $lock->release();
        }
        $this->assertSame('2026-12-01', $this->bd());
    }
}
