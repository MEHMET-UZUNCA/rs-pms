<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Son kontrol A2: Fidelio aktarımı önce satırı kilitler, sonra denetler, sonra yazar. İki gerçek bağlantı (pcntl_fork): personel
 * işlemi kaydını değiştirip henüz bitirmemişken aktarım gelir; aktarım kilidi bekler, personelin değişikliğini görür ve ezmez.
 * Yalnız MariaDB / MySQL (SQLite tek yazar). Veriler gerçekten kaydedildiği için test kendi şemasını kurar ve sonunda temizler.
 */
class FidelioLockRaceTest extends TestCase
{
    private int $property;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('MariaDB / MySQL ve pcntl gerekir.');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->property = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);
        $this->user = User::create(['username' => 'ONBURO', 'name' => 'Ön Büro', 'email' => 'fo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::reconnect();
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
        parent::tearDown();
    }

    /** Personel işlemi ayrı süreçte (ayrı bağlantı): değişikliği yapar, 2 sn açık tutar, bitirir. Bu sırada $import çalışır. */
    private function whileStaffHolds(\Closure $staff, \Closure $import): string
    {
        $file = sys_get_temp_dir().'/rs-lock-'.getmypid().'-'.uniqid();
        DB::disconnect();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $result = 'error';
            try {
                DB::reconnect();
                Auth::setUser($this->user);
                DB::transaction(function () use ($staff) {
                    $staff();
                    usleep(2_000_000);
                });
                $result = 'ok';
            } catch (\Throwable $e) {
                $result = 'error '.$e->getMessage();
            }
            file_put_contents($file, $result);
            posix_kill(getmypid(), SIGKILL);
        }
        DB::reconnect();
        usleep(700_000);   // personel işlemi kilidi almış olsun
        $import();
        pcntl_waitpid($pid, $status);
        $result = (string) @file_get_contents($file);
        @unlink($file);

        return $result;
    }

    private function profileRow(array $extra = []): array
    {
        return array_merge(['PROFILE_ID' => '1002', 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-01-15 10:00:00',
            'NATION' => 'TR', 'COUNTRY' => 'TR', 'CITY' => 'Lefkoşa', 'STREET1' => 'Eski Sokak 1', 'ACTIVE_STATUS' => '1'], $extra);
    }

    private function rows(string $id, string $arr, string $dep, array $extra = []): array
    {
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $out = [];
        for ($n = $arr; $n < $dep; $n = date('Y-m-d', strtotime($n.' +1 day'))) {
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + (int) substr($n, -2), 'DETAIL_DATE' => $n, 'ARRIVALDATE' => $arr,
                'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => '', 'ROOMTYPE' => $code('pms_room_types'), 'RATEROOMTYPE' => $code('pms_room_types'), 'NOOFROOMS' => 1,
                'NOOFADULTS' => 2, 'CHILDREN' => 0, 'RATECODE' => $code('pms_rate_codes'), 'MARKETCODE' => $code('pms_market_segments'),
                'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY', 'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => '',
                'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 0, 'GUESTNAME' => 'KAYA AYSE'], $extra);
        }

        return $out;
    }

    public function test_reservation_import_waits_for_the_staff_transaction_and_keeps_its_change(): void
    {
        $importer = fn () => app(FidelioImporter::class);
        $importer()->importFrom('profiles', $this->property, [$this->profileRow()], 'test:profiles');
        $importer()->importFrom('reservations', $this->property, $this->rows('901', '2026-12-05', '2026-12-07'), 'test:res', ['from' => '2026-11-01']);
        $id = (int) DB::table('pms_reservations')->where('legacy_id', '901')->value('id');
        $this->assertGreaterThan(0, $id);

        $staff = $this->whileStaffHolds(
            fn () => Reservation::query()->whereKey($id)->lockForUpdate()->firstOrFail()->update(['adults' => 3]),
            fn () => app(FidelioImporter::class)->importFrom('reservations', $this->property, $this->rows('901', '2026-12-05', '2026-12-08'), 'test:res', ['from' => '2026-11-01']),
        );
        $this->assertSame('ok', $staff);
        $r = Reservation::query()->findOrFail($id);
        $this->assertSame([3, '2026-12-08'], [(int) $r->adults, $r->departure_date->toDateString()], 'kişi sayısı personelin, tarih Fidelio\'nun');
    }

    public function test_profile_import_waits_for_the_staff_transaction_and_keeps_its_address(): void
    {
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [$this->profileRow()], 'test:profiles');
        $profile = Profile::query()->where('legacy_id', '1002')->firstOrFail();

        // Yalnız alt kayıt değişir (adres kartı, tarama, API): profil satırına dokunulmaz, kilidi aktarımın alt kayıt kilidi sağlar
        $staff = $this->whileStaffHolds(
            fn () => DB::table('pms_profile_addresses')->where('profile_id', $profile->id)->where('is_primary', true)->update(['line1' => 'Yeni Sokak 7', 'city' => 'Girne']),
            fn () => app(FidelioImporter::class)->importFrom('profiles', $this->property, [$this->profileRow(['STREET1' => 'Fidelio Sokak 9'])], 'test:profiles'),
        );
        $this->assertSame('ok', $staff);
        $this->assertSame('Yeni Sokak 7', DB::table('pms_profile_addresses')->where('profile_id', $profile->id)->where('is_primary', true)->value('line1'));
    }

    /** Son kontrol A6: aynı anda altı tıklama (altı süreç, altı bağlantı) tek açık istek açar. */
    public function test_six_concurrent_clicks_open_one_request(): void
    {
        $dir = sys_get_temp_dir().'/rs-queue-'.getmypid().'-'.uniqid();
        @mkdir($dir);
        DB::disconnect();
        $start = microtime(true) + 1.0;
        $pids = [];
        for ($i = 0; $i < 6; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $result = 'error';
                try {
                    DB::reconnect();
                    usleep(max(0, (int) (($start - microtime(true)) * 1e6)));
                    $result = app(FidelioRequests::class)->queue($this->property, 'trial', null, null)->duplicate ? 'dup' : 'new';
                } catch (\Throwable $e) {
                    $result = 'error '.$e->getMessage();
                }
                file_put_contents("$dir/$i", $result);
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
        $results = array_map(fn ($f) => (string) file_get_contents($f), glob("$dir/*"));
        array_map('unlink', glob("$dir/*"));
        @rmdir($dir);
        sort($results);
        $this->assertSame(['dup', 'dup', 'dup', 'dup', 'dup', 'new'], $results);
        $this->assertSame(1, DB::table('pms_fidelio_sync_requests')->where('kind', 'trial')->count());
    }

    /**
     * Ortak kilit sırası: paylaşımlı odada ekran işlemi grubu id sırasıyla kilitler (önce küçük id). Aktarım ve canlı eşitleme de aynı sırayla
     * kilitlemeli: büyük id'yi önce alırsa ekran ikinciyi alamaz (gerçekte 1213). Ekran ikinci satırı NOWAIT ile ister: alabilmeli.
     */
    public function test_shared_room_import_and_live_sync_lock_the_share_group_in_id_order(): void
    {
        if (version_compare(DB::selectOne('SELECT VERSION() AS v')->v, '10.3', '<')) {
            $this->markTestSkipped('NOWAIT gerekir');
        }
        $importer = fn () => app(FidelioImporter::class);
        $importer()->importFrom('profiles', $this->property, [$this->profileRow()], 'test:profiles');
        $importer()->importFrom('reservations', $this->property, array_merge($this->rows('911', '2026-12-05', '2026-12-07'), $this->rows('912', '2026-12-05', '2026-12-07')), 'test:res', ['from' => '2026-11-01']);
        [$a, $b] = DB::table('pms_reservations')->whereIn('legacy_id', ['911', '912'])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        DB::table('pms_reservations')->whereIn('id', [$a, $b])->update(['share_group_id' => $a]);
        $bLegacy = (string) DB::table('pms_reservations')->where('id', $b)->value('legacy_id');

        foreach ([
            'aktarım' => fn () => app(FidelioImporter::class)->importFrom('reservations', $this->property, $this->rows($bLegacy, '2026-12-05', '2026-12-08'), 'test:res', ['from' => '2026-11-01']),
            'canlı' => function () use ($b) {
                $live = app(LiveSyncService::class);
                $r = Reservation::query()->findOrFail($b);
                (fn () => $this->relock($r))->call($live);
            },
        ] as $label => $writer) {
            DB::table('pms_reservations')->whereIn('id', [$a, $b])->update(['share_group_id' => $a]);
            $file = sys_get_temp_dir().'/rs-share-'.getmypid().'-'.uniqid();
            DB::disconnect();
            $pid = pcntl_fork();
            if ($pid === 0) {
                $result = 'error';
                try {
                    DB::reconnect();
                    DB::transaction(function () use ($a, $b) {
                        DB::select('SELECT id FROM pms_reservations WHERE id = ? FOR UPDATE', [$a]);   // ekran: küçük id önce
                        usleep(1_200_000);
                        DB::select('SELECT id FROM pms_reservations WHERE id = ? FOR UPDATE NOWAIT', [$b]);
                    });
                    $result = 'ok';
                } catch (\Throwable $e) {
                    $result = 'blocked '.$e->getMessage();
                }
                file_put_contents($file, $result);
                posix_kill(getmypid(), SIGKILL);
            }
            DB::reconnect();
            usleep(400_000);
            DB::transaction(function () use ($writer) {   // yazanın kilitleri ekran ikinci satırı isteyene dek sürsün
                $writer();
                usleep(1_500_000);
            });
            pcntl_waitpid($pid, $status);
            $result = (string) @file_get_contents($file);
            @unlink($file);
            $this->assertSame('ok', $result, $label.': ekran ikinci satırı alabilmeli (aynı kilit sırası)');
        }
    }
}
