<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Denetim bulguları 3–6 (Fidelio): çok odalı rezervasyonun kardeşleri, Fidelio'da kesinleşen opsiyon, bakiye aktarımının yeniden
 * çalıştırılması, tarih değişiminde eski gecelerin envanteri.
 */
class FidelioAuditFixesTest extends DomainTestCase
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

    /** Bulgu 3: NOOFROOMS=3 → X, X-2, X-3; iptal, no-show ve oda sayısının düşmesi kardeşlerin hepsine işler (canlı eşitleme). */
    public function test_live_sync_applies_status_and_room_count_to_all_multi_room_siblings(): void
    {
        $this->source->live = $this->rows('8701', $this->d(1), $this->d(3), 0, null, ['NOOFROOMS' => 3]);
        $this->sync();
        $this->assertSame(['8701' => 'confirmed', '8701-2' => 'confirmed', '8701-3' => 'confirmed'], $this->statuses('8701'));
        $this->source->live = $this->rows('8701', $this->d(1), $this->d(3), 12, null, ['NOOFROOMS' => 3, 'RESERVATIONSTATUS' => 3]);
        $this->sync();
        $this->assertSame(['8701' => 'cancelled', '8701-2' => 'cancelled', '8701-3' => 'cancelled'], $this->statuses('8701'));
        $this->assertSame(0, $this->sold($this->d(1)));   // hiçbir kardeş oda tutmaz

        // Oda sayısı 3 → 2: fazla kardeş iptal edilir
        $this->source->live = $this->rows('8702', $this->d(1), $this->d(3), 0, null, ['NOOFROOMS' => 3]);
        $this->sync();
        $this->source->live = $this->rows('8702', $this->d(1), $this->d(3), 0, null, ['NOOFROOMS' => 2]);
        $this->sync();
        $this->assertSame(['8702' => 'confirmed', '8702-2' => 'confirmed', '8702-3' => 'cancelled'], $this->statuses('8702'));
        $this->assertSame(2, $this->sold($this->d(1)));

        // No-show bütün kardeşlere
        $this->source->live = $this->rows('8703', $this->d(0), $this->d(2), 0, null, ['NOOFROOMS' => 2]);
        $this->sync();
        $this->source->live = $this->rows('8703', $this->d(0), $this->d(2), 13, null, ['NOOFROOMS' => 2, 'CALCULATEDSTATUSTEXT' => 'NO SHOW']);
        $this->sync();
        $this->assertSame(['8703' => 'no_show', '8703-2' => 'no_show'], $this->statuses('8703'));

        // Odasız kardeşin girişi yapılamaz: hata kardeşin kendi kimliğiyle bir kez yazılır, sonraki turlar tekrar sayar
        $this->source->live = $this->rows('8704', $this->d(0), $this->d(2), 0, null, ['NOOFROOMS' => 2]);
        $this->sync();
        $this->source->live = $this->rows('8704', $this->d(0), $this->d(2), 3, 'DBL3', ['NOOFROOMS' => 2]);
        $this->sync();
        $this->sync();
        $this->assertSame(['8704' => 'in_house', '8704-2' => 'confirmed'], $this->statuses('8704'));
        $failed = DB::table('pms_migration_changes')->where('legacy_id', '8704-2')->where('result', 'failed')->get();
        $this->assertSame([1, 2], [$failed->count(), (int) $failed->first()->repeat_count]);
    }

    /** Bulgu 3, parti aktarımı (pencereli): kardeşlerin durumu başla birlikte, oda sayısı düşünce fazlası iptal. */
    public function test_batch_import_keeps_siblings_in_step_and_cancels_dropped_rooms(): void
    {
        $this->import('reservations', $this->rows('8801', $this->d(1), $this->d(3), 0, null, ['NOOFROOMS' => 3]));
        $this->import('reservations', $this->rows('8801', $this->d(1), $this->d(3), 0, null, ['NOOFROOMS' => 2]));
        $this->assertSame(['8801' => 'confirmed', '8801-2' => 'confirmed', '8801-3' => 'cancelled'], $this->statuses('8801'));
        $this->assertSame(2, $this->sold($this->d(1)));
        $this->import('reservations', $this->rows('8801', $this->d(1), $this->d(3), 12, null, ['NOOFROOMS' => 2, 'RESERVATIONSTATUS' => 3]));
        $this->assertSame(['8801' => 'cancelled', '8801-2' => 'cancelled', '8801-3' => 'cancelled'], $this->statuses('8801'));
    }

    /** Bulgu 4: RS PMS'te opsiyon, Fidelio'da kesin (ve tarihi değişmiş): kesinleşir, tarihler tazelenir; mutabakat farkı gösterir. */
    public function test_tentative_confirmed_in_fidelio_is_applied_refreshed_and_reconciled(): void
    {
        $this->source->live = $this->rows('8711', $this->d(0), $this->d(2), 0, null, ['RESERVATIONSTATUS' => 0]);
        $this->sync();
        $this->assertSame(['8711' => 'tentative'], $this->statuses('8711'));

        $this->source->live = $this->rows('8711', $this->d(0), $this->d(3), 0);   // Fidelio: kesin, bir gece uzadı
        $recon = app(ReconciliationService::class)->run($this->property, $this->d(0));
        $diffs = array_values(array_filter($recon['lines'], fn ($l) => $l['section'] === 'movements' && $l['kind'] === 'diff'));
        $this->assertCount(1, $diffs, 'opsiyon ↔ kesin mutabakatta fark olmalı');
        $this->assertSame(__('pms.recon.status_differs', ['rs' => __('pms.res.statuses.tentative'), 'source' => __('pms.res.statuses.confirmed')]), $diffs[0]['detail']);

        $stats = $this->sync();
        $r = Reservation::query()->where('legacy_id', '8711')->first();
        $this->assertSame(['confirmed', $this->d(3)], [$r->status, $r->departure_date->toDateString()]);
        $this->assertGreaterThan(0, $stats['applied'] + $stats['imported']);
        $this->assertSame(1, $this->sold($this->d(2)));   // kesin satış, yeni gece dahil
        $recon = app(ReconciliationService::class)->run($this->property, $this->d(0));
        $this->assertSame([], array_values(array_filter($recon['lines'], fn ($l) => $l['section'] === 'movements' && $l['kind'] === 'diff')));

        // Parti aktarımı da onarır
        $this->import('reservations', $this->rows('8712', $this->d(5), $this->d(6), 0, null, ['RESERVATIONSTATUS' => 0]));
        $this->import('reservations', $this->rows('8712', $this->d(5), $this->d(7), 0));
        $r = Reservation::query()->where('legacy_id', '8712')->first();
        $this->assertSame(['confirmed', $this->d(7)], [$r->status, $r->departure_date->toDateString()]);
    }

    /** Bulgu 5: bakiye aktarımı yeniden çalışınca değişen bakiyeyi aktarılmış gibi göstermez; fark raporlanır, folyo yalnız bir kez. */
    public function test_rerun_of_balance_import_reports_a_changed_balance_instead_of_a_false_total(): void
    {
        $this->import('reservations', $this->rows('8721', $this->d(-1), $this->d(2), 3, 'DBL3'));
        $this->assertSame(['8721' => 'in_house'], $this->statuses('8721'));
        $post = fn ($amount) => [['POSTING_ID' => 1, 'POSTING_RES_ID' => 8721, 'POSTING_WINDOW_ID' => 77, 'CDT' => 1, 'POSTING_SUMUPAMOUNT' => $amount, 'POSTING_LEDGERSTATUS' => 0]];
        $balance = fn () => round((float) DB::table('pms_folios')->where('reservation_id', Reservation::query()->where('legacy_id', '8721')->value('id'))->sum('balance'), 2);

        $first = $this->import('balances', $post('100'));
        $this->assertEquals([1, 100.0, 100.0], [$first['posted'], $first['imported_balance'], $balance()]);
        $again = $this->import('balances', $post('100'));   // aynı: yeniden yazılmaz, toplam doğru
        $this->assertEquals([0, 1, 100.0, 0], [$again['posted'], $again['already'], $again['imported_balance'], $again['mismatch']]);
        $changed = $this->import('balances', $post('150'));
        $this->assertEquals([0, 1, 100.0, 150.0, 100.0], [$changed['posted'], $changed['mismatch'], $changed['imported_balance'], $changed['fidelio_balance'], $balance()]);
        $this->assertTrue(DB::table('pms_legacy_import_errors')->where('legacy_id', '8721/77')->where('error', 'like', '%balance_mismatch%150%')->exists());
    }

    /** Bulgu 6: tarih değişince eski geceler envanterde satılmış kalmaz. */
    public function test_moving_dates_rebuilds_both_old_and_new_inventory_ranges(): void
    {
        $this->import('reservations', $this->rows('8731', $this->d(2), $this->d(3), 0));
        $this->assertSame([1, 0], [$this->sold($this->d(2)), $this->sold($this->d(10))]);
        $this->import('reservations', $this->rows('8731', $this->d(10), $this->d(11), 0));
        $this->assertSame([0, 1], [$this->sold($this->d(2)), $this->sold($this->d(10))]);
    }

    /**
     * İnceleme Dev4: Fidelio'nun yazdığı geçmiş günün (legacy_system) oda / OOO / OOS sayısı müsaitlik yeniden hesabında bugünkü oda tablosuyla
     * ezilmez; satılan oda eskisi gibi sayılır. Üç yol: rezervasyon aktarımının sonu, eski gelişli içerideki misafirin tarih değişikliği,
     * müsaitlik ekranındaki "yeniden hesapla". Bugünkü ve gelecek günler bugünkü odalardan.
     */
    public function test_rebuild_keeps_fidelio_room_counts_of_past_days_on_every_path(): void
    {
        foreach ([-3, -2] as $d) {
            DB::table('pms_inventory_daily')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'date' => $this->d($d), 'physical_rooms' => 12,
                'out_of_order' => 2, 'out_of_service' => 1, 'available' => 10, 'legacy_system' => 'fidelio']);
        }
        $row = fn (int $d) => array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, (array) DB::table('pms_inventory_daily')->where('room_type_id', $this->type)
            ->where('date', $this->d($d))->first(['physical_rooms', 'out_of_order', 'out_of_service', 'sold_definite', 'available', 'legacy_system']));
        $past = ['physical_rooms' => 12, 'out_of_order' => 2, 'out_of_service' => 1, 'sold_definite' => 1, 'available' => 9, 'legacy_system' => 'fidelio'];
        $today = ['physical_rooms' => 8, 'out_of_order' => 0, 'out_of_service' => 0, 'sold_definite' => 1, 'available' => 7, 'legacy_system' => null];

        // 1) Rezervasyon aktarımının sonu: içerideki misafir 3 gün önce geldi
        $this->import('reservations', $this->rows('8741', $this->d(-3), $this->d(2), 3, 'DBL3'));
        $this->assertSame(['8741' => 'in_house'], $this->statuses('8741'));
        $this->assertSame([$past, $past, $today], [$row(-3), $row(-2), $row(0)]);

        // 2) Tarih değişikliği (ayrılış kısalır; yeniden hesap eski gelişten başlar)
        $this->flatRate('BAR', 4500, $this->d(-10), $this->d(30));
        $res = Reservation::query()->where('legacy_id', '8741')->firstOrFail();
        app(ReservationService::class)->changeDates($res, $this->d(-3), $this->d(1), null, null, true);
        $this->assertSame([$past, $past, $today, array_merge($today, ['sold_definite' => 0, 'available' => 8])], [$row(-3), $row(-2), $row(0), $row(1)]);

        // 3) Müsaitlik ekranı: gösterilen aralığı yeniden hesapla
        $user = User::create(['username' => 'ON', 'name' => 'Ön büro', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($user)->post(route('availability.rebuild', ['from' => date('d.m.Y', strtotime($this->d(-3))), 'days' => 7]))->assertRedirect();
        $this->assertSame([$past, $past, $today, array_merge($today, ['sold_definite' => 0, 'available' => 8])], [$row(-3), $row(-2), $row(0), $row(1)]);

        // 4) İşaret RS PMS'in ilk kendi gününde ya da sonrasında kalmışsa korunmaz: o gün bugünkü odalardan (geçmiş gün yine Fidelio'nunki)
        DB::table('pms_inventory_daily')->where('room_type_id', $this->type)->whereIn('date', [$this->d(0), $this->d(1)])
            ->update(['physical_rooms' => 12, 'out_of_order' => 2, 'out_of_service' => 1, 'legacy_system' => 'fidelio']);
        $this->actingAs($user)->post(route('availability.rebuild', ['from' => date('d.m.Y', strtotime($this->d(-3))), 'days' => 7]))->assertRedirect();
        $this->assertSame([$past, $past, array_merge($today, ['legacy_system' => 'fidelio']), array_merge($today, ['sold_definite' => 0, 'available' => 8, 'legacy_system' => 'fidelio'])],
            [$row(-3), $row(-2), $row(0), $row(1)]);
    }
}
