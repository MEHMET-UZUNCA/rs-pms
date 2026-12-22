<?php

namespace Tests\Feature\Migration;

use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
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

    /**
     * Anonimleştirme sürerken gelen her aktarım adımı kilidi bekler, sonra anonimliği görür: ne profile, ne alt kayda, ne ham kayda yazar.
     * Profil önce belgesiyle aktarılır (iz var: korumalı "izsiz profil" yoluna düşmez).
     */
    public function test_no_import_step_refills_a_profile_anonymized_meanwhile(): void
    {
        $importer = fn () => app(FidelioImporter::class);
        $full = ['PERSONAL_DOC_TYPE' => 'PAS', 'PERSONAL_DOC_NUMBER' => 'U1234567', 'TELEPHONE' => '05330000001', 'HOBBYNOTE' => 'KAYA AYSE tenis'];
        $steps = [
            // Ham kayıt özelliğinden önce aktarılmış profil: ham satır yok, denetim kilitten önce olsaydı yeni satır eklenip kalırdı
            'profiles (ham kaydı yok)' => fn ($id) => $importer()->importFrom('profiles', $this->property, [$this->profileRow($full + ['PROFILE_ID' => $id])], 'test'),
            'profiles' => fn ($id) => $importer()->importFrom('profiles', $this->property, [$this->profileRow($full + ['PROFILE_ID' => $id])], 'test'),
            'identities' => fn ($id) => $importer()->importFrom('identities', $this->property, [['PROFILE_ID' => $id, 'TCKIMLIKNO' => '10000000146', 'UYRUGU' => 'TC']], 'test'),
            'links' => fn ($id) => $importer()->importFrom('links', $this->property, [['PROFILE_ID' => $id, 'LINKED_PROFILE_ID' => '1900', 'LINK_TYPE' => 'SPOUSE']], 'test'),
            'links (karşı taraf)' => fn ($id) => $importer()->importFrom('links', $this->property, [['PROFILE_ID' => '1900', 'LINKED_PROFILE_ID' => $id, 'LINK_TYPE' => 'SPOUSE']], 'test'),
            'cards' => fn ($id) => $importer()->importFrom('cards', $this->property, [['PROFILE_ID' => $id, 'CARDVALUE' => 'VAT-1', 'CARDROLE' => 3, 'SHORTDESC' => 'VAT']], 'test'),
            'reservations' => fn ($id) => $importer()->importFrom('reservations', $this->property,
                $this->rows('971', '2026-12-05', '2026-12-06', ['PROFILE_ID' => $id, 'BOOKER' => 'KAYA AYSE', 'HOBBYNOTE' => 'KAYA AYSE']), 'test', ['from' => '2026-11-01']),
        ];
        $importer()->importFrom('profiles', $this->property, [$this->profileRow(['PROFILE_ID' => '1900'])], 'test');
        $n = 1500;
        foreach ($steps as $label => $step) {
            $legacy = (string) ++$n;
            $importer()->importFrom('profiles', $this->property, [$this->profileRow(['PROFILE_ID' => $legacy, 'NATION' => ''] + $full)], 'test');
            $profile = Profile::query()->where('legacy_id', $legacy)->firstOrFail();
            $this->assertTrue(DB::table('pms_legacy_raw_records')->where('legacy_id', $legacy)->exists());
            if ($label === 'profiles (ham kaydı yok)') {
                DB::table('pms_legacy_raw_records')->where('legacy_id', $legacy)->delete();
            }

            $staff = $this->whileStaffHolds(fn () => app(ProfileAnonymizer::class)->anonymize($profile, $this->user->id), fn () => $step($legacy));

            $this->assertSame('ok', $staff, $label);
            $row = DB::table('pms_profiles')->find($profile->id);
            $this->assertSame(['Anonim', null, null, null], [$row->last_name, $row->first_name, $row->nationality_code, $row->tax_number], $label);
            foreach (['pms_profile_identities', 'pms_profile_communications', 'pms_profile_addresses', 'pms_profile_memberships', 'pms_profile_relations'] as $table) {
                $this->assertSame(0, DB::table($table)->where('profile_id', $profile->id)->count(), $label.' '.$table);
            }
            $this->assertSame(0, DB::table('pms_profile_relations')->where('related_profile_id', $profile->id)->count(), $label);
            $this->assertFalse(DB::table('pms_legacy_raw_records')->where('legacy_id', $legacy)->exists(), $label.': ham kayıt');
            $this->assertStringNotContainsString('AYSE', (string) DB::table('pms_legacy_extras')->whereIn('legacy_id', [$legacy, '971'])->pluck('data')->implode(' '), $label);
        }
        $this->assertSame([null], DB::table('pms_reservations')->where('legacy_id', '971')->pluck('booker_name')->all());
    }

    /**
     * Aktarım dilimi sürerken ekran işlemi: aktarım $at ile eşleşen ilk sorgudan sonra 1,5 sn durur, ekran o anda (ayrı bağlantı) başlar.
     *
     * @return array{0: string, 1: string} ekranın ve aktarımın sonucu
     */
    private function duringImport(string $at, \Closure $import, \Closure $staff): array
    {
        $file = sys_get_temp_dir().'/rs-slice-'.getmypid().'-'.uniqid();
        DB::disconnect();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $result = 'error';
            try {
                for ($i = 0; $i < 400 && ! file_exists($file.'.go'); $i++) {
                    usleep(50_000);
                }
                DB::reconnect();
                Auth::setUser($this->user);
                $staff();
                $result = file_exists($file.'.go') ? 'ok' : 'başlamadı';
            } catch (\Throwable $e) {
                $result = 'error '.$e->getMessage();
            }
            file_put_contents($file, $result);
            posix_kill(getmypid(), SIGKILL);
        }
        DB::reconnect();
        $this->hook = [$at, $file.'.go'];
        try {
            $import();
            $mine = 'ok';
        } catch (\Throwable $e) {
            $mine = 'error '.$e->getMessage();
        }
        $this->hook = null;
        @touch($file.'.go');
        pcntl_waitpid($pid, $status);
        $result = [(string) @file_get_contents($file), $mine];
        @unlink($file);
        @unlink($file.'.go');

        return $result;
    }

    /** @var array{0: string, 1: string}|null sorgu deseni, işaret dosyası */
    private ?array $hook = null;

    private function listen(): void
    {
        DB::listen(function ($q) {
            if ($this->hook && ! file_exists($this->hook[1]) && preg_match($this->hook[0], $q->sql)) {
                touch($this->hook[1]);
                usleep(1_500_000);
            }
        });
    }

    /**
     * Kilitlenme (1213) olmaz: dilimin herhangi bir noktasında başlayan ekran işlemi yalnız bekler. Aynı odada 911 çıkıyor, 912 geliyor;
     * dilimde önce yeni rezervasyonlar, sonra 912, en son 911 var (eski kod odayı 912 için, rezervasyonu sonradan kilitliyordu).
     */
    public function test_screen_operations_never_deadlock_with_an_import_slice(): void
    {
        $this->listen();
        $room = (string) DB::table('pms_rooms')->where('property_id', $this->property)->orderBy('id')->value('number');
        $importer = fn (string $entity, array $rows) => app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test', ['from' => '2026-11-01']);
        $importer('profiles', [$this->profileRow(), $this->profileRow(['PROFILE_ID' => '1003', 'NAME1' => 'DEMIR'])]);
        $code = TransactionCode::query()->where('property_id', $this->property)->where('code', '879')->firstOrFail();
        $points = ['ilk rezervasyon kilidi' => '/pms_reservations.*for update/i', 'ilk oda kilidi' => '/pms_rooms.*for update/i', 'ilk tip kilidi' => '/pms_room_types.*for update/i',
            'ilk rezervasyon yazımı' => '/^insert into .pms_reservations./i', 'ilk oda yazımı' => '/^update .pms_rooms./i', 'müsaitlik' => '/^insert into .pms_inventory_daily./i'];
        $screens = [
            'çıkış' => fn (Reservation $r) => app(ReservationService::class)->checkOut($r, $this->user->id),
            'harcama' => fn (Reservation $r) => app(PostingService::class)->charge($r->folios()->where('window', 1)->firstOrFail(), $code, 100, 1, 'Ekran', ['posted_by' => $this->user->id]),
            'yeni rezervasyon' => fn (Reservation $r) => app(ReservationService::class)->create(['property_id' => $this->property, 'profile_id' => $r->profile_id,
                'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-11', 'adults' => 1, 'manual_amount' => 100,
                'reservation_type_id' => $r->reservation_type_id, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id], $this->user->id),
        ];
        $n = 2000;
        foreach ($screens as $screen => $staff) {
            foreach ($points as $label => $at) {
                [$out, $in] = [(string) ($n += 10), (string) ($n + 5)];
                DB::table('pms_rooms')->where('number', $room)->update(['fo_status' => 'vacant', 'current_reservation_id' => null]);
                $importer('reservations', array_merge($this->rows($out, '2026-11-28', '2026-12-01', ['CALCULATEDSTATUS' => 2, 'ROOMNUMBER' => $room]),
                    $this->rows($in, '2026-12-01', '2026-12-03', ['ROOMNUMBER' => $room])));
                $r = Reservation::query()->where('legacy_id', $out)->firstOrFail();
                $this->assertTrue($r->folios()->where('window', 1)->exists());
                $slice = [];
                for ($i = 0; $i < 8; $i++) {
                    array_push($slice, ...$this->rows((string) (100000 + $n * 10 + $i), '2026-12-05', '2026-12-07', ['CALCULATEDSTATUS' => $i % 2 ? 2 : 0]));
                }
                $slice = array_merge($slice, $this->rows($in, '2026-12-01', '2026-12-04', ['ROOMNUMBER' => $room]),
                    $this->rows($out, '2026-11-28', '2026-12-01', ['CALCULATEDSTATUS' => 2, 'ROOMNUMBER' => $room]));
                $this->assertSame(['ok', 'ok'], $this->duringImport($at, fn () => $importer('reservations', $slice), fn () => $staff(Reservation::query()->findOrFail($r->id))), $screen.' / '.$label);
                $this->assertSame(8, DB::table('pms_reservations')->whereBetween('legacy_id', [(string) (100000 + $n * 10), (string) (100007 + $n * 10)])->count(), $screen.' / '.$label);
            }
        }
        $this->assertSame(0, DB::table('pms_reservations')->where('status', 'in_house')->whereNotExists(fn ($q) => $q->from('pms_folios')->whereColumn('reservation_id', 'pms_reservations.id'))->count());
    }

    /** Profil dilimi iki profili id sırasıyla kilitler; birleştirme ekranı kalan (büyük id) profili önce yazsa da aynı sırayla kilitler. */
    public function test_profile_merge_never_deadlocks_with_a_profile_slice(): void
    {
        $this->listen();
        $importer = fn (array $rows) => app(FidelioImporter::class)->importFrom('profiles', $this->property, $rows, 'test');
        $n = 3000;
        foreach (['/pms_profiles.*for update/i', '/^update .pms_profiles./i'] as $at) {
            [$a, $b] = [(string) ++$n, (string) ++$n];
            $importer([$this->profileRow(['PROFILE_ID' => $a, 'OCCUPATION' => 'Mimar']), $this->profileRow(['PROFILE_ID' => $b])]);
            [$small, $big] = Profile::query()->whereIn('legacy_id', [$a, $b])->orderBy('id')->get()->all();
            $this->assertSame(['ok', 'ok'], $this->duringImport($at, fn () => $importer([$this->profileRow(['PROFILE_ID' => $b]), $this->profileRow(['PROFILE_ID' => $a, 'OCCUPATION' => 'Mimar'])]),
                fn () => app(ProfileMergeService::class)->merge($big, $small, $this->user->id)), $at);
            $this->assertSame($big->id, (int) DB::table('pms_profiles')->where('id', $small->id)->value('merged_into_id'));
        }
    }

    /**
     * Kimlik bildirimi dilimi plakayı rezervasyona yazar: rezervasyonu profilden önce kilitler (ortak sıra; inceleme Dev3-1). Ekran gibi önce
     * rezervasyonu, sonra profili kilitleyen işlem yalnız bekler (eskiden dilim profili tutarken rezervasyonu istiyordu: 1213).
     */
    public function test_identity_slice_locks_the_plate_reservation_before_the_profile(): void
    {
        $this->listen();
        $importer = fn (string $entity, array $rows) => app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test', ['from' => '2026-11-01']);
        $importer('profiles', [$this->profileRow()]);
        $importer('reservations', $this->rows('905', '2026-12-05', '2026-12-07'));
        $res = (int) DB::table('pms_reservations')->where('legacy_id', '905')->value('id');
        $profile = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        $night = (string) DB::table('pms_reservation_nights')->where('reservation_id', $res)->orderBy('stay_date')->value('legacy_id');
        $this->assertNotSame('', $night);
        $kbs = ['PROFILE_ID' => '1002', 'GELISTARIHI2' => '2026-12-05', 'GELISTARIHI' => '2026-12-05', 'YDET_ID' => $night, 'ARACPLAKANO' => 'LK 905', 'BABAADI' => 'ALI'];

        $this->assertSame(['ok', 'ok'], $this->duringImport('/pms_profiles.*for update/i', fn () => $importer('identities', [$kbs]), function () use ($res, $profile) {
            DB::transaction(function () use ($res, $profile) {
                DB::table('pms_reservations')->where('id', $res)->lockForUpdate()->value('id');
                usleep(300_000);
                DB::table('pms_profiles')->where('id', $profile)->lockForUpdate()->value('id');
                DB::table('pms_reservations')->where('id', $res)->update(['adults' => 3]);
            });
        }));
        $this->assertSame(['LK 905', 3], [DB::table('pms_reservations')->where('id', $res)->value('vehicle_plate'), (int) DB::table('pms_reservations')->where('id', $res)->value('adults')]);
    }
}
