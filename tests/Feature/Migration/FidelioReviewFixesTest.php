<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Dev3 incelemesi (Fidelio aktarımı, 256b0d9): parti aktarımı personelin işini ezmez, alt sorgu hatası imleci ilerletmez, profil alt
 * kayıtları ve anonimleştirme korunur, uzun değer profili düşürmez, pencere sıklaşır, istatistik çift sayılmaz. Veriler uydurmadır.
 */
class FidelioReviewFixesTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private int $type;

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
        $this->rateCode();
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->bd = substr($this->bd, 0, 10);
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

    /** @return array<string, string> legacy_id → durum */
    private function statuses(string $legacy): array
    {
        return Reservation::query()->where('property_id', $this->property)->where(fn ($q) => $q->where('legacy_id', $legacy)->orWhere('legacy_id', 'like', $legacy.'-%'))
            ->orderBy('legacy_id')->pluck('status', 'legacy_id')->all();
    }

    private function import(string $entity, array $rows): array
    {
        $this->profileRow();

        return app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test:'.$entity, ['from' => $this->d(-60)]);
    }

    private function profileRow(): void
    {
        if (! DB::table('pms_profiles')->where('legacy_system', 'fidelio')->where('legacy_id', '1002')->exists()) {
            app(FidelioImporter::class)->importFrom('profiles', $this->property, iterator_to_array($this->source->page('profiles', ['strategy' => 'id', 'upper' => '99999', 'span' => 99999], 10), false), 'test:profiles');
        }
    }

    private function sold(string $date): int
    {
        return (int) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->where('date', $date)->value('sold_definite');
    }

    private function batchUntilDone(string $entity, int $size = 50): object
    {
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)
            ->update(['batch_size' => $size, 'start_batch' => $size, 'adaptive' => false]);
        for ($i = 0; $i < 30; $i++) {
            $c = $sync->runBatch($this->property, $entity);
            if ($c->status === 'done' || $c->status === 'paused') {
                return $c;
            }
        }

        return $c;
    }

    private function restart(string $entity): void
    {
        app(FidelioSyncService::class)->control($this->property, $entity, 'restart');
    }

    private function res(string $legacy): Reservation
    {
        return Reservation::query()->where('legacy_id', $legacy)->firstOrFail();
    }

    /** 1: parti aktarımı (içeridekiler ve kimlik penceresi) personelin tarih / durum değişikliğini ezmez. */
    public function test_batch_keeps_staff_dates_and_status(): void
    {
        $this->profileRow();
        $this->source->reservations = array_merge($this->rows('700', $this->d(2), $this->d(5), 0), $this->rows('701', $this->d(3), $this->d(5), 0),
            $this->rows('702', $this->d(4), $this->d(6), 0, null, ['RESERVATIONSTATUS' => 0]));
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $service = app(ReservationService::class);
        $service->changeDates($this->res('700'), $this->d(2), $this->d(4), null, [$this->d(2) => 4500.0, $this->d(3) => 4500.0]);   // personel bir gece kısalttı
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $service->cancel($this->res('701'), $reason);
        // Opsiyonu personel kesinleştirdi (ekranın yazdığı gibi: durum kaydı kaynağı "manual")
        DB::table('pms_reservations')->where('legacy_id', '702')->update(['status' => 'confirmed']);
        DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $this->res('702')->id, 'from_status' => 'tentative', 'to_status' => 'confirmed',
            'business_date' => $this->bd, 'source' => 'manual', 'created_at' => now()]);

        $this->restart('reservations');
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $this->assertSame([2, $this->d(4)], [(int) $this->res('700')->nights, $this->res('700')->departure_date->toDateString()]);
        $this->assertSame('cancelled', $this->res('701')->status);
        $this->assertSame('confirmed', $this->res('702')->status);   // Fidelio hâlâ opsiyon: elle kesinleşen korunur
        $this->assertSame(0, $this->sold($this->d(3)) - 1);   // yalnız 700 (701 iptal)
    }
}
