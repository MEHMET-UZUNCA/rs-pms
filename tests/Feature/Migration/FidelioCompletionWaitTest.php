<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Tamamlamanın rezervasyon aşaması rezervasyon aktarımını bekler (docs/28 §28.8): aktarım bitmeden "Bitti" demez, geçmiş aşamasına geçmez
 * (RS PMS'e henüz gelmemiş rezervasyonu geçmiş konaklama sayardı); gelen rezervasyonları işler, aktarım bitince kendiliğinden sürer.
 * Beklerken zamanlayıcı istek açmaz. Veriler uydurmadır.
 */
class FidelioCompletionWaitTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([]);
        $this->app->instance(FidelioSource::class, $this->source);
        app(FidelioSyncService::class)->cursors($this->property);
        $this->type = $this->roomType('DBL', 3);
        $this->rate = $this->rateCode();
        $this->imported('9001');
        // Fidelio'da var, RS PMS'e henüz gelmedi (aktarım sürüyor): geçmiş aşaması bunu geçmiş konaklama sayardı
        LegacyRawRecords::store($this->property, 'reservations', 'PRO_ISV_RESERVATIONINFO', '9002', [['RESERVATION_ID' => '9002', 'DETAIL_ID' => '800009']]);
        $this->source->virtualNumbers = [['RESERVATION_ID' => '9001', 'VIRTUALNUMBER' => '7101', 'ISINUSE' => '1'],
            ['RESERVATION_ID' => '9002', 'VIRTUALNUMBER' => '7102', 'ISINUSE' => '1']];
    }

    private function imported(string $legacy): int
    {
        $id = $this->reservation($this->type, $this->rate, '2026-12-20', 1);
        DB::table('pms_reservations')->where('id', $id)->update(['legacy_system' => 'fidelio', 'legacy_id' => $legacy]);

        return $id;
    }

    private function reservations(string $status): void
    {
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => $status]);
    }

    /** @return array<string, mixed> */
    private function batches(int $times = 6): array
    {
        $completion = app(FidelioCompletion::class);
        for ($i = 0; $i < $times && ($s = $completion->runBatch($this->property))['status'] === 'running'; $i++) {
            $this->assertSame(0, $s['failures'], (string) $s['last_error']);
        }

        return $s;
    }

    public function test_reservation_phase_waits_for_the_reservation_import_and_continues_by_itself(): void
    {
        $this->reservations('active');
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $s = $this->batches();
        $this->assertSame(['running', 'reservations', true, 1, 0], [$s['status'], $s['phase'], $s['waiting'], $s['reservations_processed'], $s['history_processed']],
            'aktarım sürerken Bitti yok, geçmiş aşamasına geçilmez');
        $this->assertNull(LegacyRawRecords::get($this->property, 'virtual_numbers', '9002'), '9002 geçmiş konaklama sayılmadı');
        $this->assertTrue($completion->idle($this->property));

        // Beklerken zamanlayıcı istek açmaz; panel bekleme notunu gösterir
        $this->artisan('pms:fidelio-complete')->expectsOutputToContain(__('pms.fidelio_completion.waiting_reservations'))->assertSuccessful();
        $this->assertSame(0, DB::table('pms_fidelio_sync_requests')->where('kind', 'complete')->count());
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-completion-waiting', false)
            ->assertSee(__('pms.fidelio_completion.waiting_reservations'));

        // Aktarım sürerken gelen rezervasyon işlenir, bekleme sürer
        $this->imported('9002');
        $this->assertFalse($completion->idle($this->property));
        $this->artisan('pms:fidelio-complete')->assertSuccessful();
        $s = $completion->state($this->property);
        $this->assertSame(['running', 'reservations', false, 2], [$s['status'], $s['phase'], $s['waiting'], $s['reservations_processed']]);
        $this->assertSame(2, DB::table('pms_virtual_numbers')->whereIn('number', ['7101', '7102'])->count());
        $this->artisan('pms:fidelio-complete')->assertSuccessful();   // sıradaki parti yine bekler
        $this->assertSame(['reservations', true], [$completion->state($this->property)['phase'], $completion->state($this->property)['waiting']]);
        $this->assertTrue($completion->idle($this->property));

        // Aktarım bitti: kendiliğinden geçmiş ve envanter aşamalarına geçer, sonra Bitti
        $this->reservations('done');
        $this->assertFalse($completion->idle($this->property));
        $s = $this->batches(10);
        $this->assertSame(['done', false, 2, 0], [$s['status'], $s['waiting'], $s['reservations_processed'], $s['history_processed']]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-completion-waiting', false);
    }

    public function test_catchup_round_counts_as_finished(): void
    {
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => 'active', 'floor_id' => 500]);
        app(FidelioCompletion::class)->control($this->property, 'start');
        $s = $this->batches(10);
        $this->assertSame(['done', 1], [$s['status'], $s['history_processed']], 'bittikten sonraki Yenileri al turu beklenmez; 9002 geçmiş sayılır');
    }
}
