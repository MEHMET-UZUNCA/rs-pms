<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileHistory;
use App\Domain\Profiles\Services\ProfileMergeService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Fidelio birleştirmesinin (MERGEDTO_PROFILE_ID) sonraki okumalarda izlenmesi; RS PMS'te yapılan birleştirme korunur. 3004 → 3003 Fidelio'da birleşik. */
class FidelioMergeLinkTest extends DomainTestCase
{
    /** @return list<array<string, mixed>> */
    private function profileRow(string $id, array $extra = []): array
    {
        return [array_merge(['PROFILE_ID' => $id, 'NAME1' => 'SOYAD'.$id, 'NAME2' => 'AD'.$id, 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00',
            'MERGEDTO_PROFILE_ID' => $id === '3004' ? '3003' : null, 'YENIKOLON' => 'PROFILNOTU'.$id], $extra)];
    }

    private function import(string $entity, array $rows): array
    {
        return app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test');
    }

    private function profile(string $legacy): Profile
    {
        return Profile::query()->where('legacy_id', $legacy)->firstOrFail();
    }

    /** Fidelio birleştirmeyi geri alır ya da hedefini değiştirirse bağ güncellenir, özet ayrılır; RS PMS'te yapılan ya da kaynağı belirsiz bağ kalır. */
    public function test_a_changed_fidelio_merge_updates_the_link_but_never_a_merge_made_in_rs_pms(): void
    {
        foreach (['3005', '3003', '3004', '3001', '3002'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $into = fn (string $l) => ($id = $this->profile($l)->merged_into_id) === null ? null : (string) DB::table('pms_profiles')->where('id', $id)->value('legacy_id');
        $stays = fn (string $l) => (int) DB::table('pms_profile_stats')->where('profile_id', $this->profile($l)->id)->value('stays');
        foreach (['3003' => 2, '3004' => 5] as $id => $n) {
            $this->import('stats', [['PROFILE_ID' => (string) $id, 'STAYS' => $n, 'NIGHTS' => $n, 'ROOM_REVENUE' => 0, 'OTHER_REVENUE' => 0]]);
        }
        $this->assertSame(['3003', 7], [$into('3004'), $stays('3003')]);
        $this->import('profiles', $this->profileRow('3004'));
        $this->assertSame('3003', $into('3004'), 'değişmeyen birleştirme kalır');
        $this->assertSame(1, $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '3005']))['unmerged']);
        $this->assertSame(['3005', 2], [$into('3004'), $stays('3003')], 'hedef değişti');
        $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '']));
        $this->assertSame([null, 'active', 5, 0], [$into('3004'), $this->profile('3004')->status, $stays('3004'), $stays('3005')], 'geri alındı');

        // RS PMS'te elle: Fidelio aynı hedefi gösterip sonra boşaltsa da, başka hedef gösterse de dokunulmaz
        app(ProfileMergeService::class)->merge($this->profile('3003'), $this->profile('3001'), null);
        foreach (['3003', '', '3005', ''] as $target) {
            $this->import('profiles', $this->profileRow('3001', ['MERGEDTO_PROFILE_ID' => $target]));
            $this->assertSame('3003', $into('3001'), 'elle birleştirme, MERGEDTO "'.$target.'"');
        }
        // Kaynağı belirsiz (iz de ham kayıtta hedef de yok): dokunulmaz
        DB::table('pms_profiles')->where('legacy_id', '3002')->update(['merged_into_id' => $this->profile('3005')->id]);
        $this->import('profiles', $this->profileRow('3002'));
        $this->assertSame('3005', $into('3002'));
    }

    /**
     * Fidelio geçmiş konaklaması birleşikken kalan profile yazılır; Fidelio birleştirmeyi başka hedefe taşır ya da geri alırsa satır
     * profile döner ve yeni kalan profilin / profilin kendi kartında görünür (satır silinmez).
     */
    public function test_a_changed_fidelio_merge_moves_the_past_stays_back(): void
    {
        foreach (['3005', '3003', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $rows = [];
        foreach (['2024-03-01', '2024-03-02'] as $date) {
            $rows[] = ['RESERVATION_ID' => '7001', 'DETAIL_DATE' => $date, 'ARRIVALDATE' => '2024-03-01', 'DEPARTUREDATE' => '2024-03-03', 'PROFILE_ID' => '3004',
                'CALCULATEDSTATUS' => 6, 'ROOMTYPE' => 'EMF', 'RATECODE' => '27AGY/A', 'CURRENCY' => 'TRL', 'RATECODEAMOUNT' => '4500', 'NOOFADULTS' => 2];
        }
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $rows, 'test', ['from' => '2026-01-01']);
        $on = fn (string $l) => ProfileHistory::legacy($this->profile($l))?->pluck('s.legacy_id')->map(fn ($v) => (string) $v)->all() ?? [];
        $this->assertSame($this->profile('3003')->id, (int) DB::table('pms_legacy_stays')->where('legacy_id', '7001')->value('profile_id'), 'birleşikken kalan profile');
        $this->assertSame(['7001'], $on('3003'));

        $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '3005']));   // hedef değişti
        $this->assertSame([[], ['7001']], [$on('3003'), $on('3005')]);
        $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '']));      // geri alındı
        $this->assertSame([[], ['7001']], [$on('3005'), $on('3004')]);
        $this->assertSame(1, DB::table('pms_legacy_stays')->where('legacy_id', '7001')->count());
    }

    /** Birleştirmenin kaynağı merged_at ile ayırt edilir: değişiklik kaydı saklama süresi dolup silinse de elle birleştirme geri alınmaz. */
    public function test_the_merge_source_is_known_after_the_audit_log_is_pruned(): void
    {
        $time = '2025-03-01 09:30:00';
        foreach (['3003', '3005', '3001', '3002'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $merge = fn (string $l, ?string $to, ?string $at) => $this->import('profiles', $this->profileRow($l, ['MERGEDTO_PROFILE_ID' => $to, 'MERGETIME' => $at]));
        $into = fn (string $l) => $this->profile($l)->merged_into_id;
        app(ProfileMergeService::class)->merge($this->profile('3003'), $this->profile('3001'), null);
        $mergedAt = (string) $this->profile('3001')->merged_at;
        DB::table('pms_audit_logs')->delete();
        // Fidelio aynı hedefi kendi MERGETIME değeriyle gösterir (işaret ezilmez), sonra değiştirir, sonra boşaltır
        foreach ([['3003', $time], ['3003', null], ['3005', $time], [null, null]] as [$to, $at]) {
            $merge('3001', $to, $at);
            $this->assertSame([$this->profile('3003')->id, $mergedAt, 'merged'], [$into('3001'), (string) $this->profile('3001')->merged_at, $this->profile('3001')->status]);
        }

        // Fidelio birleştirmesi, MERGETIME dolu: hedef ve zaman değişir, sonra geri alınır
        $merge('3002', '3003', $time);
        $this->assertSame([$this->profile('3003')->id, $time], [$into('3002'), (string) $this->profile('3002')->merged_at]);
        $merge('3002', '3003', '2025-03-02 10:00:00');
        $merge('3002', '3005', '2025-03-03 10:00:00');
        $this->assertSame($this->profile('3005')->id, $into('3002'));
        $merge('3002', null, null);
        $this->assertSame([null, null, 'active'], [$into('3002'), $this->profile('3002')->merged_at, $this->profile('3002')->status]);

        // 1. yayınla aktarılmış, merged_at boş (MERGETIME yok), değişiklik kaydı yok: Fidelio birleştirmesi sayılır
        $merge('3002', '3003', null);
        $this->assertSame([$this->profile('3003')->id, null], [$into('3002'), $this->profile('3002')->merged_at]);
        $this->assertSame(1, $merge('3002', null, null)['unmerged']);
        $this->assertNull($into('3002'));
    }

    /** CSV yolunda birleştirme hedefi, bağ yazılmadan önce kilitlenir (ekranda süren birleştirme beklenir). */
    public function test_csv_import_locks_the_merge_target_before_linking(): void
    {
        foreach (['3003', '3005'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $target = $this->profile('3003')->id;
        $steps = [];
        DB::listen(function ($q) use (&$steps, $target) {
            if (preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \([?, ]+\) order by .?id.? asc/', $q->sql) && array_map('intval', $q->bindings) === [$target]) {
                $steps[] = 'lock';
            } elseif (preg_match('/^update .?pms_profiles.? set .?merged_into_id/', $q->sql)) {
                $steps[] = 'link';
            }
        });
        $row = $this->profileRow('3005', ['MERGEDTO_PROFILE_ID' => '3003'])[0];
        $dir = sys_get_temp_dir().'/rk-csv-t-'.getmypid();
        @mkdir($dir);
        try {
            file_put_contents($dir.'/PRO_ISV_PROFILEINFO.csv', implode(';', array_keys($row))."\n".implode(';', $row)."\n");
            app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
        } finally {
            @unlink($dir.'/PRO_ISV_PROFILEINFO.csv');
            @rmdir($dir);
        }
        $this->assertSame([['lock', 'link'], $target], [$steps, (int) $this->profile('3005')->merged_into_id]);
    }

    /** CSV yolunda (dilim kilidi yok) profil ve kalan profili tek sorguyla, id sırasıyla kilitlenir. */
    public function test_csv_import_locks_the_profile_and_its_survivor_together_in_id_order(): void
    {
        foreach (['3003', '3005', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        // Kalan profilin id'si küçük (3004 → 3003) ve büyük (3005 → 3004) iki durum
        DB::table('pms_profiles')->where('legacy_id', '3005')->update(['merged_into_id' => $this->profile('3004')->id]);
        $dir = sys_get_temp_dir().'/rk-csv-'.getmypid();
        @mkdir($dir);
        $locks = [];
        DB::listen(function ($q) use (&$locks) {
            if (preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \([?, ]+\) order by .?id.? asc/', $q->sql)) {
                $locks[] = array_map('intval', $q->bindings);
            }
        });
        try {
            foreach (['3004' => ['3003', '3004'], '3005' => ['3003', '3005', '3004']] as $legacy => $expected) {
                $row = $this->profileRow((string) $legacy)[0];
                $file = $dir.'/PRO_ISV_PROFILEINFO.csv';
                file_put_contents($file, implode(';', array_keys($row))."\n".implode(';', $row)."\n");
                $locks = [];
                app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
                $ids = array_map(fn ($l) => $this->profile($l)->id, $expected);
                sort($ids);
                $this->assertSame([$ids], array_slice($locks, 0, 1), (string) $legacy);
            }
        } finally {
            @unlink($dir.'/PRO_ISV_PROFILEINFO.csv');
            @rmdir($dir);
        }
    }
}
