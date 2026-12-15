<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Paralel dönem düzeltmeleri: HATA-30 (ileri olay, dolu oda), HATA-32 (--now), HATA-33 (geçmiş gün), SORU-8 (alan düzeyi koruma). */
class ParallelPeriodFixesTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

    private User $user;

    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([
            ['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-01-15 10:00:00',
                'NATION' => 'TR', 'COUNTRY' => 'TR', 'EMAIL' => 'kaya@example.test', 'ACTIVE_STATUS' => '1', 'MERGEDTO_PROFILE_ID' => null],
        ]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->type = $this->roomType('DBL', 8);
        $rate = $this->rateCode();
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->reservation($this->type, $rate, $this->bd, 1);
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    private function rows(string $id, string $arr, string $dep, int $calc, ?string $room = null, array $extra = []): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arr; $n < $dep; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arr,
                'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => $room ?? '', 'ROOMTYPE' => 'DBL', 'RATEROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                'RATECODE' => 'BAR', 'MARKETCODE' => $code('pms_market_segments'), 'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY',
                'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => $calc,
                'GUESTNAME' => 'KAYA AYSE'], $extra);
        }

        return $out;
    }

    private function sync(): array
    {
        $stats = app(LiveSyncService::class)->run($this->property);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));

        return $stats;
    }

    private function res(string $legacy): ?Reservation
    {
        return Reservation::query()->where('legacy_id', $legacy)->where('property_id', $this->property)->first();
    }

    private function room(string $number): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $number)->value('id');
    }

    private function results(string $legacy, string $field): array
    {
        return DB::table('pms_migration_changes')->where('legacy_id', $legacy)->where('field', $field)->orderBy('id')->pluck('result')->all();
    }

    public function test_later_fidelio_event_after_manual_is_applied_and_logged(): void
    {
        $this->source->live = $this->rows('8601', $this->d(0), $this->d(3), 0, 'DBL3');
        $this->sync();
        app(ReservationService::class)->checkIn($this->res('8601'), $this->user->id);   // deneme girişi
        $this->source->live = $this->rows('8601', $this->d(0), $this->d(3), 12, 'DBL3', ['RESERVATIONSTATUS' => 3]);   // Fidelio iptal etti
        $stats = $this->sync();
        $this->assertSame('cancelled', $this->res('8601')->status, json_encode(DB::table('pms_migration_changes')->get(['field', 'result', 'note'])));
        $this->assertSame(['applied_after_manual'], $this->results('8601', 'status'));
        $this->assertSame(1, $stats['applied_after_manual']);
        $this->assertNotSame('occupied', DB::table('pms_rooms')->where('id', $this->room('DBL3'))->value('fo_status'));
    }

    public function test_sync_never_puts_a_second_in_house_guest_into_an_occupied_room(): void
    {
        $this->source->live = $this->rows('8701', $this->d(0), $this->d(2), 0, 'DBL8');
        $this->sync();
        $trial = app(ReservationService::class)->checkIn($this->res('8701'), $this->user->id);   // RS PMS: deneme girişi, Fidelio hâlâ rezerve
        // Fidelio: aynı odaya walk-in
        $this->source->live = array_merge($this->rows('8701', $this->d(0), $this->d(2), 0, 'DBL8'), $this->rows('8702', $this->d(0), $this->d(1), 3, 'DBL8'));
        $this->sync();
        $this->assertNull($this->res('8702'));
        $this->assertSame(['in_house', $trial->id], ['in_house', (int) DB::table('pms_rooms')->where('id', $this->room('DBL8'))->value('current_reservation_id')]);
        $note = DB::table('pms_migration_changes')->where('legacy_id', '8702')->where('result', 'failed')->value('note');
        $this->assertSame(__('pms.migration.room_occupied', ['res' => $trial->confirmation_number]), $note);

        // Mutabakat (bugün): Eşitleme sorunları bölümünde bir kez
        $this->sync();
        $recon = app(ReconciliationService::class)->run($this->property, now()->toDateString());
        $sync = array_values(array_filter($recon['lines'], fn ($l) => $l['section'] === 'sync'));
        $this->assertCount(1, $sync, json_encode($sync));
        $this->assertStringContainsString($note, $sync[0]['detail']);
    }

    public function test_manual_pax_is_kept_while_dates_follow_fidelio(): void
    {
        $this->source->live = $this->rows('8801', $this->d(2), $this->d(4), 0);
        $this->sync();
        $r = $this->res('8801');
        $this->actingAs($this->user);
        $r->update(['adults' => 3]);   // personel kartta kişi sayısını değiştirdi
        $this->assertSame(['status' => false, 'room' => false, 'dates' => false, 'pax' => true, 'rate' => false], app(LiveSyncService::class)->manual($r->fresh()));

        $this->source->live = $this->rows('8801', $this->d(2), $this->d(5), 0, null, ['NOOFADULTS' => 1]);   // Fidelio: +1 gece, 1 kişi
        $this->sync();
        $r->refresh();
        $this->assertSame([$this->d(5), 3], [$r->departure_date->toDateString(), (int) $r->adults]);
        $this->assertSame([3], DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->distinct()->pluck('adults')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->count());
    }

    public function test_changes_made_by_the_sync_are_not_counted_as_manual(): void
    {
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(2), 3, 'DBL2');
        $this->sync();
        $this->source->live = $this->rows('8901', $this->d(0), $this->d(3), 3, 'DBL2');
        $this->sync();   // uzatma eşitlemeyle (changeDates)
        $this->assertSame($this->d(3), $this->res('8901')->departure_date->toDateString());
        $this->assertFalse(app(LiveSyncService::class)->manual($this->res('8901'))['dates']);
        $this->assertSame('fidelio_sync', DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $this->res('8901')->id)
            ->where('action', 'updated')->orderByDesc('id')->value('source'));
    }

    public function test_now_option_respects_mode_and_switch(): void
    {
        $this->source->live = $this->rows('9001', $this->d(1), $this->d(3), 0);
        MigrationSettings::for($this->property)->update(['mode' => 'off'], null);
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNull($this->res('9001'));
        MigrationSettings::for($this->property)->update(['mode' => 'parallel', 'modules' => ['live_sync' => ['enabled' => false]]], null);
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNull($this->res('9001'));
        MigrationSettings::for($this->property)->update(['modules' => ['live_sync' => ['enabled' => true]]], null);
        $this->artisan('pms:migration-live --now')->assertSuccessful();
        $this->assertNotNull($this->res('9001'));
    }

    public function test_reconciliation_of_an_older_day_is_not_compared(): void
    {
        $this->source->live = $this->rows('9101', $this->d(0), $this->d(2), 3, 'DBL4');
        $old = now()->subDays(2)->toDateString();
        $r = app(ReconciliationService::class)->run($this->property, $old);
        $this->assertSame(__('pms.recon.past_day'), $r['notice']);
        $this->assertNull($r['error']);
        $this->assertSame([], array_values(array_filter($r['lines'], fn ($l) => in_array($l['section'], ['in_house', 'movements', 'balances', 'manual'], true))));
        $this->assertNull(app(ReconciliationService::class)->run($this->property, now()->subDay()->toDateString())['notice']);
    }
}
