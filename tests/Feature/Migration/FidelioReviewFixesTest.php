<?php

namespace Tests\Feature\Migration;

use Illuminate\Database\QueryException;
use App\Domain\Migration\Center\Adapters\FidelioSuite8Adapter;
use App\Support\SafeError;
use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Domain\Migration\Sync\RowCapException;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Profiles\Services\ProfileStatistics;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\Database\ColumnLengths;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /** Ayrı süreç komutları burada aynı süreçte çalışır: kurdukları kesin süre sınırı (SIGALRM) kalırsa test koşusunu sonradan sonlandırır. */
    protected function tearDown(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
        parent::tearDown();
    }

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
        if ($entity === 'reservations') {   // sıra: profil aktarımı bitmiş
            app(FidelioSyncService::class)->cursors($this->property);
            DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['status' => 'done']);
        }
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

    /** @param list<string> $ids */
    private function profileSource(array $ids, array $extra = []): FakeFidelioSource
    {
        $this->source = new FakeFidelioSource(array_map(fn ($id) => array_merge(['PROFILE_ID' => $id, 'NAME1' => 'AD'.$id, 'NAME2' => 'TEST', 'PROFILE_INTERNALCATEGORY' => '4',
            'CREATIONDATE' => '2024-01-15 10:00:00', 'NATION' => 'TR', 'COUNTRY' => 'TR', 'ACTIVE_STATUS' => '1'], $extra[$id] ?? []), $ids));
        $this->app->instance(FidelioSource::class, $this->source);

        return $this->source;
    }

    private function cursor(string $entity): object
    {
        return app(FidelioSyncService::class)->cursor($this->property, $entity);
    }

    /** 2: alt okuma geçici hata verirse parti geri alınır, imleç ilerlemez, yeniden denenir; tekrarında yarıya, üçüncüde duraklar. */
    public function test_failed_sub_read_rolls_back_and_retries_then_halves_and_pauses(): void
    {
        $src = $this->profileSource(['11', '12', '13', '14']);
        $src->links = [['PROFILE_ID' => 14, 'LINKED_PROFILE_ID' => 13, 'LINK_TYPE' => 'SPOUSE']];
        $src->identities = [['PROFILE_ID' => 14, 'TCKIMLIKNO' => '12345678901']];
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 10, 'start_batch' => 10, 'min_batch' => 5, 'adaptive' => false]);

        $src->failSub = ['links' => 1];
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([1, null, 10, 0], [(int) $c->failures_in_row, $c->last_id, (int) $c->batch_size, DB::table('pms_profiles')->count()]);   // hiçbir şey yazılmadı
        $this->assertStringContainsString('ORA-03113', (string) $c->last_error);
        $c = $sync->runBatch($this->property, 'profiles');   // yeniden: bu kez başarılı
        $this->assertSame([0, 4], [(int) $c->failures_in_row, DB::table('pms_profiles')->count()]);
        $this->assertSame(1, DB::table('pms_profile_relations')->count());
        $this->assertSame(1, DB::table('pms_profile_identities')->count());

        // Tekrarlayan hata: ikincide yarıya, üçüncüde duraklar
        $this->restart('profiles');
        $src->failSub = ['stats' => 3];
        $sync->runBatch($this->property, 'profiles');
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([2, 5], [(int) $c->failures_in_row, (int) $c->batch_size]);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(['paused', 0], [$c->status, (int) $c->processed]);

        // Yalnız view yokluğu geçilir ve ekranda kalır
        $sync->control($this->property, 'profiles', 'resume');
        $src->failCards = true;
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([0, 4], [(int) $c->failures_in_row, (int) $c->processed]);
        $this->assertArrayHasKey('cards', $sync->settings($this->property)['missing_views']);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-missing-views', false)->assertSee('PRO_ISV_MEMBERCARDINFO');
    }

    /** 2: tavan aşımında kimlik listesi bölünür; tek profil tavanı aşarsa bağları sayfa sayfa okunur (ODBC kaynağı). */
    public function test_row_cap_splits_ids_and_pages_a_single_profile(): void
    {
        $links = [];
        foreach (range(1, 450) as $n) {
            $links[] = ['PROFILE_ID' => '5', 'LINKED_PROFILE_ID' => (string) (1000 + $n), 'LINK_TYPE' => 'CONTACT'];
        }
        foreach (['6', '7', '8'] as $p) {
            foreach (range(1, 30) as $n) {
                $links[] = ['PROFILE_ID' => $p, 'LINKED_PROFILE_ID' => (string) (5000 + $n), 'LINK_TYPE' => 'FAMILY'];
            }
        }
        $odbc = new class(['schema' => 'V8LIVE'], $links) extends OdbcFidelioSource
        {
            /** @var list<string> */
            public array $sql = [];

            public function __construct(array $config, private readonly array $data)
            {
                parent::__construct($config);
            }

            protected function rows(string $sql): array
            {
                OdbcFidelioSource::assertBounded($sql);
                $this->sql[] = $sql;
                preg_match('/PROFILE_ID IN \(([\d, ]+)\)/', $sql, $m);
                $ids = array_map('trim', explode(',', $m[1]));
                $rows = array_values(array_filter($this->data, fn ($r) => in_array($r['PROFILE_ID'], $ids, true)));
                if (preg_match('/PAGE_RN > (\d+)/', $sql, $lo) && preg_match('/ROWNUM <= (\d+)/', $sql, $hi)) {   // tek profil sayfası
                    usort($rows, fn ($x, $y) => strcmp((string) $x['LINKED_PROFILE_ID'], (string) $y['LINKED_PROFILE_ID']));

                    return array_slice($rows, (int) $lo[1], (int) $hi[1] - (int) $lo[1]);
                }
                preg_match('/ROWNUM <= (\d+)$/', $sql, $c);

                return array_slice($rows, 0, (int) $c[1]);
            }
        };
        $got = iterator_to_array($odbc->rowsByIds('links', ['5', '6', '7', '8']), false);
        $this->assertCount(450 + 90, $got);
        $this->assertSame(450, count(array_filter($got, fn ($r) => $r['PROFILE_ID'] === '5')));
        $this->assertCount(450 + 90, array_unique(array_map(fn ($r) => $r['PROFILE_ID'].'-'.$r['LINKED_PROFILE_ID'], $got)));
        $this->assertSame(3, count(array_filter($odbc->sql, fn ($q) => str_contains($q, 'PAGE_RN'))));   // 200 + 200 + 50
    }

    /** 3: personelin telefon, e-posta, adres, belge, üyelik ve bağ değişiklikleri (silme dahil) yeniden aktarımda korunur. */
    public function test_staff_changes_to_profile_child_rows_survive_reimport(): void
    {
        $row = fn (string $phone, string $street) => ['TELEPHONE' => $phone, 'EMAIL' => 'eski@example.test', 'FAX' => '0392 000 00 00', 'STREET1' => $street, 'CITY' => 'Girne',
            'TCIDNO' => '10000000146'];
        $src = $this->profileSource(['21', '22'], ['21' => $row('0392 111 11 11', 'Eski Sok. 1')]);
        $src->links = [['PROFILE_ID' => 21, 'LINKED_PROFILE_ID' => 22, 'LINK_TYPE' => 'SPOUSE']];
        $src->cards = [['PROFILE_ID' => 21, 'CARDROLE' => 4, 'CARDVALUE' => 'LOY-1', 'SHORTDESC' => 'LOY']];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $p = (int) DB::table('pms_profiles')->where('legacy_id', '21')->value('id');
        $comm = fn (string $type) => DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', $type)->value('value');
        $this->assertSame(['0392 111 11 11', 1, 1, 1], [$comm('phone'), DB::table('pms_profile_relations')->where('profile_id', $p)->count(),
            DB::table('pms_profile_memberships')->where('profile_id', $p)->count(), DB::table('pms_profile_identities')->where('profile_id', $p)->count()]);

        // Personel (ya da tarama, birleştirme, API): telefonu ve adresi değiştirdi, e-postayı sildi, bağı ve kartı kaldırdı, belgeyi değiştirdi
        DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', 'phone')->update(['value' => '0533 999 99 99']);
        DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', 'email')->delete();
        DB::table('pms_profile_addresses')->where('profile_id', $p)->update(['line1' => 'Yeni Cad. 5']);
        DB::table('pms_profile_relations')->where('profile_id', $p)->delete();
        DB::table('pms_profile_memberships')->where('profile_id', $p)->delete();
        DB::table('pms_profile_identities')->where('profile_id', $p)->delete();
        ProfileService::storeDocument($p, 'passport', 'U1234567', []);

        // Fidelio'da da değişti; yeniden aktarım
        [$links, $cards] = [$src->links, $src->cards];
        $src = $this->profileSource(['21', '22'], ['21' => ['FAX' => '0392 333 33 33'] + $row('0392 222 22 22', 'Fidelio Sok. 9')]);
        [$src->links, $src->cards] = [$links, $cards];
        $this->restart('profiles');
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $this->assertSame('0533 999 99 99', $comm('phone'));
        $this->assertNull($comm('email'));
        $this->assertSame('0392 333 33 33', $comm('fax'));   // personelin dokunmadığı tür Fidelio'dan güncellenir
        $this->assertSame('Yeni Cad. 5', DB::table('pms_profile_addresses')->where('profile_id', $p)->value('line1'));
        $this->assertSame([0, 0], [DB::table('pms_profile_relations')->where('profile_id', $p)->count(), DB::table('pms_profile_memberships')->where('profile_id', $p)->count()]);
        $this->assertSame(['passport'], DB::table('pms_profile_identities')->where('profile_id', $p)->pluck('document_type')->all());
    }

    /** 4: anonimleştirilmiş profil hiçbir yoldan yeniden dolmaz (parti, kimlik / bağ / kart okumaları, rezervasyon, tarama). */
    public function test_anonymized_profile_is_never_refilled(): void
    {
        $data = ['TELEPHONE' => '0392 111 11 11', 'EMAIL' => 'kisi@example.test', 'STREET1' => 'Sok. 1', 'TCIDNO' => '10000000146', 'TAXNUMBER' => '123', 'BIRTHDATE' => '1980-01-01'];
        $src = $this->profileSource(['31', '32'], ['31' => $data]);
        $src->links = [['PROFILE_ID' => 31, 'LINKED_PROFILE_ID' => 32, 'LINK_TYPE' => 'SPOUSE'], ['PROFILE_ID' => 32, 'LINKED_PROFILE_ID' => 31, 'LINK_TYPE' => 'SPOUSE']];
        $src->identities = [['PROFILE_ID' => 31, 'TCKIMLIKNO' => '10000000146', 'UYRUGU' => 'TC']];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $profile = Profile::query()->where('legacy_id', '31')->firstOrFail();
        $p = $profile->id;
        // Önceki sürümde anonimleştirilmiş profil (anonimleştirme kaldırıldı): kişisel alanları ve alt kayıtları boş, anonymized_at dolu
        DB::table('pms_profiles')->where('id', $p)->update(['last_name' => 'Anonim', 'first_name' => null, 'birth_date' => null, 'tax_number' => null, 'anonymized_at' => now()]);
        foreach (['pms_profile_communications', 'pms_profile_addresses', 'pms_profile_identities', 'pms_profile_memberships'] as $t) {
            DB::table($t)->where('profile_id', $p)->delete();
        }
        DB::table('pms_profile_relations')->where(fn ($q) => $q->where('profile_id', $p)->orWhere('related_profile_id', $p))->delete();   // personel bağları da kaldırdı

        $src->cards = [['PROFILE_ID' => 31, 'CARDROLE' => 3, 'CARDVALUE' => 'VAT-9', 'SHORTDESC' => 'VAT']];
        $this->restart('profiles');
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $row = DB::table('pms_profiles')->where('id', $p)->first();
        $this->assertSame(['Anonim', null, null, null], [$row->last_name, $row->first_name, $row->birth_date, $row->tax_number]);
        $this->assertNotNull($row->anonymized_at);
        foreach (['pms_profile_communications', 'pms_profile_addresses', 'pms_profile_identities', 'pms_profile_memberships'] as $t) {   // kart da eklenmez
            $this->assertSame(0, DB::table($t)->where('profile_id', $p)->count(), $t);
        }
        $this->assertSame(0, DB::table('pms_profile_relations')->where(fn ($q) => $q->where('profile_id', $p)->orWhere('related_profile_id', $p))->count());

        // Rezervasyon: rezervasyonu yapan adı yazılmaz
        $this->source = $src;
        $src->reservations = $this->rows('710', $this->d(-20), $this->d(-18), 0, null, ['PROFILE_ID' => 31, 'BOOKER' => 'Ali Veli']);
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $src->reservations, 'test', ['from' => $this->d(-60)]);
        $this->assertNull(DB::table('pms_reservations')->where('legacy_id', '710')->value('booker_name'));

        // Tarama: aday olmaz, belge eklenmez
        $this->assertFalse(ProfileService::storeDocument($p, 'passport', 'U7654321', []));
        $cands = app(ScanInboxService::class)->candidates($this->property, ['document_number' => '', 'last_name' => 'Anonim', 'birth_date' => '1980-01-01']);
        $this->assertSame([], $cands);
    }

    /** 5: çok uzun değer profili / rezervasyonu düşürmez; kolon uzunluğuna kesilir, veri farkına ham hâliyle "kesildi" yazılır (MariaDB'de gerçek uzunluk). */
    public function test_too_long_values_are_cut_centrally_and_reported(): void
    {
        if (DB::getDriverName() === 'sqlite') {   // SQLite uzunluk saklamaz: MariaDB uzunlukları
            ColumnLengths::fake(['pms_profiles' => ['first_name' => 100, 'occupation' => 100], 'pms_profile_addresses' => ['city' => 100],
                'pms_reservations' => ['external_reference' => 100, 'pos_discount_code' => 30]]);
        }
        try {
            $long = str_repeat('Çok uzun ad ', 20);   // 240 karakter
            $this->profileSource(['41'], ['41' => ['NAME2' => $long, 'OCCUPATION' => str_repeat('Ş', 150), 'CITY' => str_repeat('Girne', 30)]]);
            $this->assertSame('done', $this->batchUntilDone('profiles')->status);
            $p = DB::table('pms_profiles')->where('legacy_id', '41')->first();
            $this->assertNotNull($p, 'profil düşmemeli');
            $this->assertSame([100, 100], [mb_strlen($p->first_name), mb_strlen($p->occupation)]);
            $this->assertSame(100, mb_strlen((string) DB::table('pms_profile_addresses')->where('profile_id', $p->id)->value('city')));
            $gaps = DB::table('pms_legacy_field_gaps')->where('entity', 'profiles')->where('kind', 'truncated')->pluck('column_name')->all();
            $this->assertEqualsCanonicalizing(['NAME2', 'OCCUPATION', 'CITY'], array_values(array_intersect($gaps, ['NAME2', 'OCCUPATION', 'CITY'])));
            $raw = json_decode((string) DB::table('pms_legacy_extras')->where('entity', 'profiles')->where('legacy_id', '41')->value('data'), true);
            $this->assertSame(trim($long), $raw['NAME2']);   // ham değer saklı

            // Rezervasyon alanları
            $rows = $this->rows('720', $this->d(5), $this->d(7), 0, null, ['PROFILE_ID' => 41, 'CRSRESNR' => str_repeat('R', 140), 'POSDISCOUNT' => str_repeat('İ', 40)]);
            $stats = app(FidelioImporter::class)->importFrom('reservations', $this->property, $rows, 'test', ['from' => $this->d(-60)]);
            $this->assertSame(0, $stats['failed'] ?? 0, json_encode($stats));
            $r = DB::table('pms_reservations')->where('legacy_id', '720')->first();
            $this->assertSame([100, 30], [mb_strlen($r->external_reference), mb_strlen($r->pos_discount_code)]);
            $this->assertSame(2, DB::table('pms_legacy_field_gaps')->where('entity', 'reservations')->where('kind', 'truncated')
                ->whereIn('column_name', ['CRSRESNR', 'POSDISCOUNT'])->count());
        } finally {
            ColumnLengths::fake(null);
        }
    }

    /** @return list<array<string, mixed>> $n profil, saatte bir, kimlik 5001.. */
    private function dense(int $n, int $everyHours = 1): array
    {
        $base = strtotime('2020-01-01 08:00:00');

        return array_map(fn ($i) => ['PROFILE_ID' => (string) (5000 + $i), 'NAME1' => 'AD'.$i, 'NAME2' => 'TEST', 'PROFILE_INTERNALCATEGORY' => '4',
            'CREATIONDATE' => date('Y-m-d H:i:s', $base + $i * 3600 * $everyHours), 'ACTIVE_STATUS' => '1'], range(1, $n));
    }

    /** 6: dolu gelen pencere görülen sıklığa küçülür (kimlik genişliği ve gün sayısı); seyrekte büyür. */
    public function test_full_window_shrinks_to_the_density_seen(): void
    {
        $this->source = new FakeFidelioSource($this->dense(300));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        $set = fn (array $v) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update($v);
        $set(['batch_size' => 50, 'start_batch' => 50, 'adaptive' => false, 'span' => 100000, 'strategy' => 'id']);
        $c = $sync->runBatch($this->property, 'profiles');   // 5001..5300 yoğun: 50 kayıt 50 kimliğe sığar
        $this->assertSame(50, (int) $c->last_rows);
        $this->assertLessThanOrEqual(200, (int) $c->span, 'genişlik sıklığa inmeli (kapladığı aralığın iki katı)');
        $this->assertGreaterThanOrEqual(50, (int) $c->span);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([50, 5201], [(int) $c->last_rows, (int) $c->last_id]);   // atlama yok
        $this->assertLessThanOrEqual(200, max(array_map(fn ($w) => (int) ($w['span'] ?? 0), array_slice($this->source->windows, 1))));   // Oracle'a dar pencere

        // Tarih penceresi: saatte bir profil, 366 günlük pencere dolu gelir → gün sayısı gördüğü 2-3 güne iner
        $sync->configure($this->property, 'profiles', ['strategy' => 'date']);
        $sync->control($this->property, 'profiles', 'restart');   // en yeniden başlatma başlangıç tarihini de siler: tarih sonra verilir
        $sync->configure($this->property, 'profiles', ['start_date' => '2020-01-14']);
        $set(['window_days' => 366]);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(50, (int) $c->last_rows);
        $this->assertLessThanOrEqual(6, (int) $c->window_days);   // 50 kayıt ≈ 2-3 gün; iki katı
        for ($i = 0; $i < 60 && $c->status !== 'done' && $c->phase === 'dated'; $i++) {
            $c = $sync->runBatch($this->property, 'profiles');
        }
        $this->assertSame(300, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());   // pencere küçülse de hiçbir gün atlanmadı
    }

    /** 13: "dolu" satır sayısıyla anlaşılır (aynı kimliğin birden çok satırı pencereyi doldurduğunda geri kalan kimlikler atlanmaz). */
    public function test_full_is_judged_by_rows_not_distinct_ids(): void
    {
        $rows = [];
        foreach ($this->dense(12) as $r) {
            $rows[] = $r;
            $rows[] = $r;   // view aynı profili iki satır döndürüyor (ör. birleşik kolon)
        }
        $this->source = new FakeFidelioSource($rows);
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 6, 'start_batch' => 6, 'adaptive' => false, 'span' => 100, 'strategy' => 'id']);
        for ($i = 0; $i < 20 && ($c = $sync->runBatch($this->property, 'profiles'))->status !== 'done'; $i++) {
        }
        $this->assertSame(12, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());
    }

    /** 7: istatistik kesim günü aktarım başına bir kez donar (imleçte); RS PMS'te olan konaklama Fidelio özetinden düşülür (çift sayım yok). */
    public function test_stats_cutoff_is_frozen_and_stays_in_rs_pms_are_excluded(): void
    {
        $src = $this->profileSource(['1002', '51']);
        $src->closed = $this->d(-7);   // 731 aktarılırken henüz ayrılmamıştı
        $src->statStays = [
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '730', 'ARR' => $this->d(-30), 'DEP' => $this->d(-28), 'ROOM' => 9000, 'OTHER' => 100],
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '731', 'ARR' => $this->d(-5), 'DEP' => $this->d(-3), 'ROOM' => 9000, 'OTHER' => 50],
        ];
        // 731 RS PMS'e (o zaman içerideydi) aktarılmış
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [array_merge($src->rowsOf('1002'), [])], 'test');
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $this->rows('731', $this->d(-5), $this->d(-3), 0), 'test', ['from' => $this->d(-60)]);
        $this->assertSame(1, DB::table('pms_reservations')->where('legacy_id', '731')->count());
        DB::table('pms_reservations')->where('legacy_id', '731')->update(['status' => 'checked_out']);   // konaklama RS PMS'te tamamlandı
        $src->closed = $this->d(-1);

        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['batch_size' => 1, 'start_batch' => 1, 'adaptive' => false]);
        $sync->runBatch($this->property, 'profiles');   // 51
        $src->closed = $this->d(0);                     // Fidelio gün sonu yaptı: kesim kaymamalı
        $sync->runBatch($this->property, 'profiles');   // 1002
        $this->assertSame([$this->d(0)], array_values(array_unique($src->statsReads)));
        $this->assertSame($this->d(0), substr((string) $sync->cursor($this->property, 'profiles')->stats_cutoff, 0, 10));

        $p = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        $legacy = DB::table('pms_profile_stats')->where('profile_id', $p)->first();
        $this->assertSame([1, 2, 9000.0], [(int) $legacy->stays, (int) $legacy->nights, (float) $legacy->room_revenue]);   // yalnız 730
        $this->assertSame(2, ProfileStatistics::for($p)['stays']);   // 730 (Fidelio) + 731 (RS PMS)

        // Yeniden başlatma yeni aktarımdır: kesim yeniden okunur, yine çift sayım yok
        $this->restart('profiles');
        $this->assertNull($sync->cursor($this->property, 'profiles')->stats_cutoff);
        $this->batchUntilDone('profiles', 1);
        $this->assertSame(1, (int) DB::table('pms_profile_stats')->where('profile_id', $p)->value('stays'));
    }

    /** 7: ODBC kaynağı RS PMS'teki konaklamaları aynı özet sorgusuyla okuyup düşer (sınırlı sorgu). */
    public function test_odbc_stats_subtracts_stays_in_rs_pms(): void
    {
        $odbc = new class(['schema' => 'V8LIVE']) extends OdbcFidelioSource
        {
            /** @var list<string> */
            public array $sql = [];

            protected function rows(string $sql): array
            {
                OdbcFidelioSource::assertBounded($sql);
                $this->sql[] = $sql;

                return str_contains($sql, 'RESERVATION_ID IN (731)')
                    ? [['PROFILE_ID' => '1002', 'STAYS' => '1', 'NIGHTS' => '2', 'ROOM_REVENUE' => '9000', 'OTHER_REVENUE' => '50']]
                    : [['PROFILE_ID' => '1002', 'STAYS' => '2', 'NIGHTS' => '4', 'FIRST_STAY' => '2026-01-01', 'LAST_STAY' => '2026-02-01', 'ROOM_REVENUE' => '18000', 'OTHER_REVENUE' => '150'],
                        ['PROFILE_ID' => '1003', 'STAYS' => '1', 'NIGHTS' => '1', 'ROOM_REVENUE' => '100', 'OTHER_REVENUE' => '0']];
            }
        };
        $rows = $odbc->profileStats(['1002', '1003'], '2026-03-01', ['731']);
        $this->assertSame([[1.0, 2.0, 9000.0, 100.0], [1.0, 1.0, 100.0, 0.0]], array_map(fn ($r) => [(float) $r['STAYS'], (float) $r['NIGHTS'], (float) $r['ROOM_REVENUE'], (float) $r['OTHER_REVENUE']], $rows));
        $this->assertCount(2, $odbc->sql);
        $this->assertStringContainsString("PROFILE_ID IN (1002, 1003) AND RESERVATION_ID IN (731) AND DEPDATE < TO_DATE('2026-03-01', 'YYYY-MM-DD')", $odbc->sql[1]);
    }

    /** 8: RS PMS'te birleştirilen profilin alt okumaları ve istatistiği kalan profile gider; yeniden aktarım toplamları değiştirmez. */
    public function test_sub_reads_and_stats_follow_merged_into_and_rerun_keeps_totals(): void
    {
        $src = $this->profileSource(['1002', '62', '63']);
        $src->stats = ['1002' => ['STAYS' => 2, 'NIGHTS' => 5, 'FIRST_STAY' => '2020-01-01', 'LAST_STAY' => '2021-01-05', 'ROOM_REVENUE' => 1000, 'OTHER_REVENUE' => 0],
            '62' => ['STAYS' => 1, 'NIGHTS' => 3, 'FIRST_STAY' => '2019-05-01', 'LAST_STAY' => '2019-05-04', 'ROOM_REVENUE' => 600, 'OTHER_REVENUE' => 60]];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $id = fn (string $l) => (int) DB::table('pms_profiles')->where('legacy_id', $l)->value('id');
        $keep = Profile::query()->findOrFail($id('1002'));
        app(ProfileMergeService::class)->merge($keep, Profile::query()->findOrFail($id('62')), null);
        $total = fn () => ProfileStatistics::for($keep->id);
        $this->assertSame([3, 8, 1600.0], [$total()['stays'], $total()['nights'], $total()['room_revenue']]);

        // Fidelio'da 62'nin kimlik bildirimi, kartı, bağı ve rezervasyonu var: hepsi kalan profile
        $src->identities = [['PROFILE_ID' => 62, 'TCKIMLIKNO' => '10000000146']];
        $src->cards = [['PROFILE_ID' => 62, 'CARDROLE' => 4, 'CARDVALUE' => 'LOY-62', 'SHORTDESC' => 'LOY']];
        $src->links = [['PROFILE_ID' => 62, 'LINKED_PROFILE_ID' => 63, 'LINK_TYPE' => 'SPOUSE']];
        $this->restart('profiles');
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $this->assertSame([3, 8, 1600.0], [$total()['stays'], $total()['nights'], $total()['room_revenue']]);   // yeniden aktarım toplamı değiştirmedi
        $this->assertSame(0, DB::table('pms_profile_stats')->where('profile_id', $id('62'))->count());
        foreach (['pms_profile_identities', 'pms_profile_memberships', 'pms_profile_relations'] as $t) {
            $this->assertSame([1, 0], [DB::table($t)->where('profile_id', $keep->id)->count(), DB::table($t)->where('profile_id', $id('62'))->count()], $t);
        }
        // İkinci kez: yine aynı
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame([3, 8], [$total()['stays'], $total()['nights']]);

        // Rezervasyon da kalan profile yazılır
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $this->rows('740', $this->d(3), $this->d(5), 0, null, ['PROFILE_ID' => 62]), 'test', ['from' => $this->d(-60)]);
        $this->assertSame($keep->id, (int) DB::table('pms_reservations')->where('legacy_id', '740')->value('profile_id'));
    }

    /** 9: profilde (tesis, sistem, eski kimlik) tekil; çakışmada var olan satır kullanılır; parti ve canlı eşitleme aynı kilitte. */
    public function test_profile_legacy_key_is_unique_conflict_uses_existing_row_and_one_lock(): void
    {
        $src = $this->profileSource(['71']);
        // Canlı eşitleme profil eşlemesi okunduktan sonra aynı profili açmış (yarış): aktarım var olan satırı günceller
        $rows = (function () use ($src) {
            DB::table('pms_profiles')->insert(['property_id' => $this->property, 'type' => 'individual', 'status' => 'active', 'last_name' => 'ESKI',
                'display_name' => 'ESKI', 'legacy_system' => 'fidelio', 'legacy_id' => '71', 'created_at' => now(), 'updated_at' => now()]);
            yield $src->rowsOf('71');
        })();
        $stats = app(FidelioImporter::class)->importFrom('profiles', $this->property, $rows, 'test');
        $this->assertSame([0, 1, 0], [$stats['created'], $stats['updated'], $stats['failed']], json_encode($stats));
        $this->assertSame(['AD71'], DB::table('pms_profiles')->where('legacy_id', '71')->pluck('last_name')->all());

        // Parti sürerken canlı eşitleme aynı kilidi bekler: bu tur atlanır, sonraki tura kalır
        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $this->assertTrue($lock->get());
        $this->assertSame(1, app(LiveSyncService::class)->run($this->property)['busy'] ?? 0);
        $lock->release();

        // Veritabanı da ikinci satırı reddeder
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('pms_profiles')->insert(['property_id' => $this->property, 'type' => 'individual', 'status' => 'active', 'last_name' => 'IKINCI',
            'display_name' => 'IKINCI', 'legacy_system' => 'fidelio', 'legacy_id' => '71', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 9: göç var olan tekrarları silmez / birleştirmez: en eskisi kalır, diğerleri ayrılır ("fidelio_dup") ve raporlanır. */
    public function test_unique_migration_reports_existing_duplicates(): void
    {
        $migration = require base_path('database/migrations/2026_12_28_140000_profile_legacy_unique.php');
        $migration->down();
        $ins = fn (string $name, string $legacy = '81') => DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'status' => 'active',
            'last_name' => $name, 'display_name' => $name, 'legacy_system' => 'fidelio', 'legacy_id' => $legacy, 'created_at' => now(), 'updated_at' => now()]);
        $first = $ins('BIR');
        $second = $ins('IKI');
        $third = $ins('UC');   // 3+ kopya: ayrılanlar da birbirinden farklı olmalı (1062 yok)
        // Önceki koşudan kalan rapor ezilmez
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => 'legacy_duplicate_profiles', 'created_at' => now(), 'updated_at' => now(),
            'value' => json_encode(['duplicates' => [['property_id' => $this->property, 'legacy_id' => '70', 'kept' => 1, 'detached' => [2]]], 'at' => '2026-12-01 10:00:00'])]);
        $migration->up();
        $rows = DB::table('pms_profiles')->whereIn('id', [$first, $second, $third])->orderBy('id')->get()->map(fn ($r) => [$r->legacy_system, $r->legacy_id])->all();
        $this->assertSame([['fidelio', '81'], ['fidelio_dup', '81#'.$second], ['fidelio_dup', '81#'.$third]], $rows);
        $report = json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'legacy_duplicate_profiles')->value('value'), true);
        $this->assertSame([['property_id' => $this->property, 'legacy_id' => '70', 'kept' => 1, 'detached' => [2]],
            ['property_id' => $this->property, 'legacy_system' => 'fidelio', 'legacy_id' => '81', 'kept' => $first, 'detached' => [$second, $third]]], $report['duplicates']);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-legacy-duplicates', false)->assertSee('#'.$first.' ← #'.$second.', #'.$third, false);

        // Geri alma ayrılanları eski hâline döndürür; yeniden çalıştırma aynı sonucu verir, raporda çift kayıt olmaz
        $migration->down();
        $this->assertSame(3, DB::table('pms_profiles')->whereIn('id', [$first, $second, $third])->where('legacy_system', 'fidelio')->where('legacy_id', '81')->count());
        $migration->up();
        $report = json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'legacy_duplicate_profiles')->value('value'), true);
        $this->assertCount(2, $report['duplicates']);
        $this->assertSame(2, DB::table('pms_profiles')->whereIn('id', [$second, $third])->where('legacy_system', 'fidelio_dup')->count());
    }

    /** 10: parti sürerken yapılan en yeniden başlatma, başlangıç kimliği ya da strateji değişikliği kazanır (imleç sürümü). */
    public function test_restart_or_position_change_during_a_batch_wins(): void
    {
        $this->source = new FakeFidelioSource($this->dense(40));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 10, 'start_batch' => 10, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id']);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(['5031', 10], [$c->last_id, (int) $c->processed]);

        $this->source->onPage = fn () => $sync->control($this->property, 'profiles', 'restart');
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([null, 0, 0, 'stopped'], [$c->last_id, (int) $c->processed, (int) $c->batches, $c->status]);   // parti imleci ezmedi (elle parti: durdurulmuş kalır)
        $this->assertStringContainsString(__('pms.fidelio_sync.discarded'), (string) \App\Domain\Migration\Center\MigrationNote::render($c->last_note));

        $this->source->onPage = fn () => $sync->configure($this->property, 'profiles', ['start_id' => '5020']);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([null, '5020'], [$c->last_id, $c->start_id]);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame('5011', $c->last_id);   // yeni başlangıçtan: 5020..5011

        $this->source->onPage = fn () => $sync->configure($this->property, 'profiles', ['strategy' => 'date']);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(['date', 'dated', null], [$c->strategy, $c->phase, $c->last_id]);
    }

    /** 11: parti ayrı süreçte, kesin süre sınırıyla; kilit süreç yaşadıkça üst süreçte tutulur, çocuk sahip anahtarıyla devralır. */
    public function test_batch_runs_in_its_own_process_with_a_hard_limit_under_the_lock(): void
    {
        $this->source = new FakeFidelioSource($this->dense(30));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 20, 'start_batch' => 20, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id']);
        $key = FidelioSyncService::lockKey($this->property);
        $seen = [];
        FidelioSyncService::$isolate = true;
        try {
            // Çocuk süreç: kilit alınamaz (üst süreçte), komut sahip anahtarıyla devralıp partiyi yazar
            FidelioSyncService::$runner = function (array $cmd, int $seconds) use (&$seen, $key) {
                $seen[] = [array_slice($cmd, 2, 3), $seconds, Cache::lock($key, 10)->get()];
                $owner = substr((string) collect($cmd)->first(fn ($a) => str_starts_with($a, '--owner=')), 8);

                return Artisan::call('pms:fidelio-batch', ['property' => $cmd[3], 'entity' => $cmd[4], '--owner' => $owner]);
            };
            $c = $sync->runIsolated($this->property, 'profiles');
            $this->assertSame([[['pms:fidelio-batch', (string) $this->property, 'profiles'], FidelioSyncService::HARD_SECONDS, false]], $seen);
            $this->assertSame([20, '5011'], [(int) $c->processed, $c->last_id]);
            $this->assertTrue(Cache::lock($key, 10)->get(), 'kilit süreç bitince bırakılır');
            Cache::lock($key)->forceRelease();

            // Sahipsiz çocuk çalışmaz
            $this->assertSame(1, Artisan::call('pms:fidelio-batch', ['property' => $this->property, 'entity' => 'profiles', '--owner' => 'baskasi']));

            // Kesin sınır aşıldı: süreç durduruldu → hata sayılır, parti yarıya, kilit bırakılır, imleç ilerlemez
            FidelioSyncService::$runner = fn () => null;
            $c = $sync->runIsolated($this->property, 'profiles');
            $this->assertSame([1, 10, '5011'], [(int) $c->failures_in_row, (int) $c->batch_size, $c->last_id]);
            $this->assertStringContainsString((string) FidelioSyncService::HARD_SECONDS, (string) $c->last_error);
            $this->assertTrue(Cache::lock($key, 10)->get());
        } finally {
            FidelioSyncService::$runner = null;
            FidelioSyncService::$isolate = null;
        }
    }

    /** 12: "görülen" yeniden aktarılan (veri farkı raporundan önce gelmiş) kayıtları da bir kez sayar; "Yenileri al" yalnız bitmiş varlıkta. */
    public function test_seen_counts_reimported_records_once_and_catchup_requires_done(): void
    {
        $this->source = new FakeFidelioSource($this->dense(12));
        $this->app->instance(FidelioSource::class, $this->source);
        $seen = fn () => (int) DB::table('pms_legacy_field_gaps')->where('entity', 'profiles')->where('kind', 'seen')->sum('non_empty');
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $this->assertSame(12, $seen());
        // Rapor gelmeden önce aktarılmış gibi: sayaç ve kayıt izleri yok
        DB::table('pms_legacy_field_gaps')->where('entity', 'profiles')->delete();
        DB::table('pms_legacy_extras')->where('entity', 'profiles')->delete();
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame(12, $seen());   // güncellenenler de bir kez
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame(12, $seen());   // yeniden aktarım çift saymaz

        $sync = app(FidelioSyncService::class);
        $this->restart('profiles');
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['batch_size' => 5]);
        $sync->runBatch($this->property, 'profiles');
        $this->assertNotSame('done', $sync->cursor($this->property, 'profiles')->status);
        try {
            $sync->control($this->property, 'profiles', 'catchup');
            $this->fail('bitmemiş varlıkta yenileri al reddedilmeli');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('pms.fidelio_sync.err_catchup'), $e->getMessage());
        }
    }

    /** 15: bağlantı denemesi Türkçe karakterlerin gidip geldiğini gösterir (UNISTR, DUAL); bozuksa NLS_LANG uyarısı. */
    public function test_connection_test_checks_turkish_characters_round_trip(): void
    {
        $odbc = new OdbcFidelioSource(['schema' => 'V8LIVE']);
        foreach ($odbc->pingSql() as $sql) {
            OdbcFidelioSource::assertBounded($sql);
        }
        $this->assertStringContainsString("UNISTR('\\015F\\011F\\0130\\00E7\\00F6\\00FC\\0131')", implode(' ', $odbc->pingSql()));

        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->source->charset = ['TR' => 'şğİçöüı', 'CS' => 'WE8ISO8859P9'];
        $last = fn () => DB::table('pms_fidelio_sync_requests')->where('kind', 'test')->latest('id')->first();
        $this->actingAs($user)->post(route('setup.fidelio-sync.test'))->assertSessionHas('status', __('pms.fidelio_sync.queued'));
        $this->artisan('pms:fidelio-sync')->assertSuccessful();   // zamanlayıcı çalıştırır
        $this->assertTrue(str_contains((string) json_decode((string) $last()->result, true)['message'], 'şğİçöüı') && str_contains((string) $last()->result, 'WE8ISO8859P9'));
        $this->source->charset = ['TR' => 's?I???i', 'CS' => 'WE8ISO8859P9'];   // NLS_LANG yok: karakterler bozuk
        $this->actingAs($user)->post(route('setup.fidelio-sync.test'));
        $this->artisan('pms:fidelio-sync');
        $this->assertSame(['failed', __('pms.fidelio_sync.charset_bad', ['got' => 's?I???i', 'expected' => 'şğİçöüı', 'cs' => 'WE8ISO8859P9'])], [$last()->status, \App\Domain\Migration\Center\MigrationNote::render($last()->error)]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertSee((string) \App\Domain\Migration\Center\MigrationNote::render($last()->error));
    }

    /** Deneme partisi: ilk 100 profili okur; yeni / güncellenen / korunan / kesilen / hatalı sayılarını gösterir, hiçbir şey yazmaz. */
    public function test_trial_batch_reports_outcomes_without_writing(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            ColumnLengths::fake(['pms_profiles' => ['first_name' => 100]]);
        }
        try {
            $long = str_repeat('Uzun ad ', 20);
            $this->profileSource(['41', '42', '43'], ['43' => ['NAME2' => $long], '42' => ['EMAIL' => 'eski@ornek.test']]);
            $this->assertSame('done', $this->batchUntilDone('profiles')->status);
            $p42 = (int) DB::table('pms_profiles')->where('legacy_id', '42')->value('id');
            DB::table('pms_profile_communications')->where('profile_id', $p42)->where('type', 'email')->update(['value' => 'personel@ornek.test']);   // personel düzeltti
            $source = $this->profileSource(['41', '42', '43', '44', '45'], ['43' => ['NAME2' => $long], '42' => ['EMAIL' => 'eski@ornek.test']]);
            $sync = app(FidelioSyncService::class);
            $this->restart('profiles');

            $tables = ['pms_profiles', 'pms_profile_communications', 'pms_legacy_extras', 'pms_legacy_raw_records', 'pms_legacy_field_gaps', 'pms_legacy_import_batches', 'pms_legacy_child_marks', 'pms_fidelio_sync_cursors'];
            $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy(DB::raw('1'))->get()->map(fn ($r) => (array) $r)->all()])->all();
            $before = $snapshot();
            $t = $sync->trial($this->property);
            $this->assertSame(['read' => 5, 'created' => 2, 'updated' => 3, 'protected' => 1, 'truncated' => 1, 'failed' => 0], array_intersect_key($t, array_flip(['read', 'created', 'updated', 'protected', 'truncated', 'failed'])));
            $this->assertSame($before, $snapshot(), 'deneme partisi hiçbir şey yazmamalı');
            $this->assertSame('personel@ornek.test', DB::table('pms_profile_communications')->where('profile_id', $p42)->where('type', 'email')->value('value'));

            // Ekrandan
            $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
            $this->actingAs($user)->post(route('setup.fidelio-sync.trial'))->assertRedirect()->assertSessionHas('status', __('pms.fidelio_sync.queued'));
            $this->artisan('pms:fidelio-sync')->assertSuccessful();
            $v = json_decode((string) DB::table('pms_fidelio_sync_requests')->where('kind', 'trial')->value('result'), true);
            $this->assertSame([2, 1], [$v['created'], $v['protected']]);
            $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-trial-result', false);
            $this->assertSame(3, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());   // ekrandaki deneme de yazmadı

            // Aktarım sürerken (kilit) deneme yapılmaz
            $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
            $lock->get();
            try {
                $this->assertSame(['busy' => true], $sync->trial($this->property));
            } finally {
                $lock->release();
            }
        } finally {
            ColumnLengths::fake(null);
        }
    }

    /** Y7: kilit beklemesi / kilitlenme (1205 / 1213) kayıt hatası sayılmaz: parti geri alınır, imleç ilerlemez, yeniden denenir. */
    public function test_lock_conflict_is_not_a_record_error_and_retries(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tetikleyiciyle kilitlenme benzetimi yalnız SQLite (MariaDB\'de tetikleyici DDL işlemi kapatır)');
        }
        $this->profileSource(['41', '42', '43']);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 50, 'start_batch' => 50, 'adaptive' => false, 'strategy' => 'id']);
        DB::statement("CREATE TRIGGER deadlock_43 BEFORE INSERT ON pms_profiles WHEN NEW.legacy_id = '43' BEGIN SELECT RAISE(ABORT, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'); END");
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([1, 0, null], [(int) $c->failures_in_row, (int) $c->failed, $c->last_id]);
        $this->assertStringContainsString('Deadlock', (string) $c->last_error);
        $this->assertFalse(DB::table('pms_legacy_import_errors')->where('legacy_id', '43')->exists(), 'kayıt hatası yazılmamalı');
        $this->assertFalse(DB::table('pms_profiles')->where('legacy_id', '43')->exists());
        DB::statement('DROP TRIGGER deadlock_43');
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([0, 0], [(int) $c->failures_in_row, (int) $c->failed]);
        $this->assertSame(3, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->whereIn('legacy_id', ['41', '42', '43'])->count());
    }

    /** Y6: anonimleştirilmiş (önceki sürüm) profilin rezervasyonundaki ad içeren ham alanlar veri farkına yazılmaz. */
    public function test_anonymized_profile_raw_values_leave_the_gap_report(): void
    {
        $this->profileSource(['31'], ['31' => ['HOBBYNOTE' => 'Ayşe Yılmaz notu']]);
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $rows = fn () => $this->rows('711', $this->d(-20), $this->d(-18), 0, null, ['PROFILE_ID' => 31, 'BOOKER' => 'Ayşe Yılmaz', 'GUESTNAMEX' => 'Ayşe Yılmaz (ikinci)']);
        $raw = fn () => DB::table('pms_legacy_extras')->where('property_id', $this->property)->pluck('data')->implode(' ')
            .' '.DB::table('pms_legacy_field_gaps')->where('property_id', $this->property)->pluck('examples')->implode(' ');
        $profile = Profile::query()->where('legacy_id', '31')->firstOrFail();
        DB::table('pms_profiles')->where('id', $profile->id)->update(['anonymized_at' => now()]);   // önceki sürümde anonimleştirilmiş

        app(FidelioImporter::class)->importFrom('reservations', $this->property, $rows(), 'test', ['from' => $this->d(-60)]);
        $this->assertStringNotContainsString('Yılmaz (ikinci)', self::plain($raw()), 'anonim profilin rezervasyonunda ham ad yazılmaz');
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertStringNotContainsString('Yılmaz (ikinci)', self::plain($raw()));
    }

    private static function plain(string $s): string
    {
        return (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn ($m) => mb_chr(hexdec($m[1])), $s);
    }

    /** Y1: Oracle okumaları yazma işlemi dışında; yazma kısa dilimlerle; dilim hatasında imleç ilerlemez, yeniden çalıştırma idempotent. */
    public function test_oracle_reads_happen_outside_write_transactions_and_writes_are_chunked(): void
    {
        // Sahte kaynak, yazma işlemi içinde okunursa hata verir
        $probe = new FakeFidelioSource([]);
        try {
            DB::transaction(fn () => $probe->maxId('profiles'));
            $this->fail('işlem içinde okuma hata vermeli');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('yazma işlemi içinde', $e->getMessage());
        }

        $ids = array_map('strval', range(101, 160));   // 60 profil: 25 + 25 + 10
        $src = $this->profileSource($ids, ['160' => ['MERGEDTO_PROFILE_ID' => '101']]);
        $src->links = [['PROFILE_ID' => 150, 'LINKED_PROFILE_ID' => 102, 'LINK_TYPE' => 'SPOUSE']];
        $src->cards = [['PROFILE_ID' => 151, 'CARDROLE' => 3, 'CARDVALUE' => 'VAT-1', 'SHORTDESC' => 'VAT']];
        $src->identities = [['PROFILE_ID' => 152, 'TCKIMLIKNO' => '10000000146', 'UYRUGU' => 'TC']];
        $src->stats = ['153' => ['STAYS' => 2, 'NIGHTS' => 4, 'FIRST_STAY' => '2020-01-01', 'LAST_STAY' => '2021-01-01', 'ROOM_REVENUE' => 100, 'OTHER_REVENUE' => 10]];
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 100, 'start_batch' => 100, 'adaptive' => false, 'strategy' => 'id', 'span' => 1000]);
        $batches = fn () => DB::table('pms_legacy_import_batches')->where('entity', 'profiles')->count();
        $before = $batches();
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {   // ikinci dilimde kilitlenme: ilk dilim kalır, imleç ilerlemez
            DB::statement("CREATE TRIGGER deadlock_120 BEFORE INSERT ON pms_profiles WHEN NEW.legacy_id = '120' BEGIN SELECT RAISE(ABORT, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'); END");
            $c = $sync->runBatch($this->property, 'profiles');
            $this->assertSame([1, null, 0], [(int) $c->failures_in_row, $c->last_id, (int) $c->processed]);
            $this->assertSame(25, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->whereIn('legacy_id', $ids)->count());   // birinci dilim
            DB::statement('DROP TRIGGER deadlock_120');
        }
        $before = $batches();
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame([0, 60], [(int) $c->failures_in_row, (int) $c->processed]);
        $this->assertSame(60, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->whereIn('legacy_id', $ids)->count());   // çift kayıt yok
        $this->assertGreaterThanOrEqual(3, $batches() - $before);   // 25'lik dilimler (60 profil)
        $p = fn (string $legacy) => (int) DB::table('pms_profiles')->where('legacy_id', $legacy)->value('id');
        $this->assertSame($p('101'), (int) DB::table('pms_profiles')->where('id', $p('160'))->value('merged_into_id'));   // hedef ayrı dilimde de bağlanır
        $this->assertTrue(DB::table('pms_profile_relations')->where('profile_id', $p('150'))->where('related_profile_id', $p('102'))->exists());
        $this->assertSame('VAT-1', DB::table('pms_profiles')->where('id', $p('151'))->value('tax_number'));
        $this->assertSame(2, (int) DB::table('pms_profile_stats')->where('profile_id', $p('153'))->value('stays'));
        $this->assertSame([], $src->readsInTransaction);

        // Rezervasyon partisi (eksik profil, ek misafir, kimlik) ve içeridekiler de işlem dışında okur
        $src->reservations = array_merge($this->rows('901', $this->d(-1), $this->d(2), 2, null, ['PROFILE_ID' => 41]), $this->rows('902', $this->d(3), $this->d(5), 0, null, ['PROFILE_ID' => 101]));
        $src->lateProfiles = [['PROFILE_ID' => '41', 'NAME1' => 'GEC', 'NAME2' => 'GELEN', 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1']];
        $src->guests = [['RESERVATION_ID' => '902', 'MULTIGUEST_PROFILE_ID' => '103']];
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $this->assertSame(2, DB::table('pms_reservations')->whereIn('legacy_id', ['901', '902'])->count());
        $this->assertSame([], $src->readsInTransaction);
    }

    /** Y8: profil ve rezervasyon geçişleri aynı kesimi kullanır; arada Fidelio'da çıkış yapan misafir ne kaybolur ne çift sayılır. */
    public function test_profile_and_reservation_phases_share_the_stats_cutoff(): void
    {
        $src = $this->profileSource(['1002']);
        $src->closed = $this->d(-8);   // kesim d(-7)
        $src->statStays = [
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '740', 'ARR' => $this->d(-12), 'DEP' => $this->d(-10), 'ROOM' => 1000, 'OTHER' => 100],
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '741', 'ARR' => $this->d(-6), 'DEP' => $this->d(-4), 'ROOM' => 500, 'OTHER' => 20],
        ];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $sync = app(FidelioSyncService::class);
        $this->assertSame($this->d(-7), substr((string) $sync->cursor($this->property, 'profiles')->stats_cutoff, 0, 10));
        $p = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        $this->assertSame(1, ProfileStatistics::for($p)['stays']);   // 740; 741 o gün içerideydi

        // Rezervasyon geçişi başlarken Fidelio birkaç gün kapanmış, 741 çıkış yapmış; 742 içeride
        $src->closed = $this->d(-1);
        $src->reservations = array_merge(
            $this->rows('741', $this->d(-6), $this->d(-4), 6, null, ['PROFILE_ID' => 1002]),
            $this->rows('742', $this->d(-2), $this->d(2), 2, null, ['PROFILE_ID' => 1002]));
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $stats = ProfileStatistics::for($p);
        $this->assertSame(3, $stats['stays'], 'kaybolmaz: 740 özet + 741 kesimden sonra çıkış + 742 RS PMS');
        $this->assertSame(1500.0, (float) DB::table('pms_profile_stats')->where('profile_id', $p)->value('room_revenue'));

        // Yeniden çalıştırma çift saymaz
        $this->restart('reservations');
        $this->batchUntilDone('reservations');
        $this->restart('profiles');
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['stats_cutoff' => $this->d(-7)]);
        $this->batchUntilDone('profiles');
        $this->assertSame(3, ProfileStatistics::for($p)['stays']);

        // En yeniden başlatma yeni kesim: 741 artık özetin içinde, ek satırı sayılmaz
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame($this->d(0), substr((string) $sync->cursor($this->property, 'profiles')->stats_cutoff, 0, 10));
        $this->assertSame(3, ProfileStatistics::for($p)['stays']);
    }

    /** "En yeniden başla": elle verilmiş başlangıç kimliği sıfırlanır, gerçekten en yeni kayıttan başlar. */
    public function test_restart_from_newest_resets_the_start_id(): void
    {
        $this->source = new FakeFidelioSource($this->dense(40));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 10, 'start_batch' => 10, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id']);
        $sync->configure($this->property, 'profiles', ['start_id' => '5020']);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(['5020', '5011'], [$c->start_id, $c->last_id]);
        $sync->control($this->property, 'profiles', 'restart');
        $this->assertNull($sync->cursor($this->property, 'profiles')->start_id);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(['5040', '5031'], [$c->start_id, $c->last_id]);   // en yeni kayıttan
    }

    /** Alt sayfa NULL'a dayanıklı: Oracle boş metni NULL sayar; NULL değerli (ve eş anahtarlı) satırlar sayfa sınırında kaybolmaz. */
    public function test_sub_page_survives_null_keys(): void
    {
        $cards = [];
        foreach (range(1, 230) as $n) {   // 200'lük sayfa sınırı NULL değerli, eş anahtarlı satırların ortasına düşer
            $cards[] = ['PROFILE_ID' => '5', 'CARDROLE' => '1', 'CARDVALUE' => $n <= 20 ? sprintf('C%04d', $n) : null, 'N' => $n];
        }
        foreach (range(1, 30) as $n) {
            $cards[] = ['PROFILE_ID' => '5', 'CARDROLE' => '2', 'CARDVALUE' => sprintf('D%04d', $n), 'N' => 300 + $n];
        }
        $odbc = new class(['schema' => 'V8LIVE'], $cards) extends OdbcFidelioSource
        {
            /** @var list<string> */
            public array $sql = [];

            public function __construct(array $config, private readonly array $data)
            {
                parent::__construct($config);
            }

            protected function capped(string $sql): array
            {
                throw new RowCapException('tavan');   // tek profil: sayfalanır
            }

            /** Oracle anlamı: NVL(TO_CHAR(k), CHR(1)) ile sıralama (NULL ve '' aynı), ROWNUM aralığı; eski biçim: NULL ile karşılaştırma boş */
            protected function rows(string $sql): array
            {
                OdbcFidelioSource::assertBounded($sql);
                $this->sql[] = $sql;
                if (count($this->sql) > 10) {
                    throw new \RuntimeException('sayfa döngüsü');
                }
                $e = fn ($v) => $v === null || $v === '' ? "\x01" : (string) $v;
                $rows = $this->data;
                usort($rows, fn ($a, $b) => [$e($a['CARDROLE']), $e($a['CARDVALUE']), $a['N']] <=> [$e($b['CARDROLE']), $e($b['CARDVALUE']), $b['N']]);
                if (preg_match('/PAGE_RN > (\d+)/', $sql, $lo) && preg_match('/ROWNUM <= (\d+)/', $sql, $hi)) {
                    return array_map(fn ($r) => $r + ['PAGE_RN' => 0], array_slice($rows, (int) $lo[1], (int) $hi[1] - (int) $lo[1]));
                }
                if (preg_match("/CARDVALUE > '([^']*)'/", $sql, $m)) {   // eski keyset: NULL / '' karşılaştırması satır vermez
                    $rows = $m[1] === '' ? [] : array_values(array_filter($rows, fn ($r) => $r['CARDVALUE'] !== null && $r['CARDVALUE'] > $m[1]));
                }

                return array_slice($rows, 0, OdbcFidelioSource::SUB_PAGE);
            }
        };
        $got = iterator_to_array($odbc->rowsByIds('cards', ['5']), false);
        $this->assertCount(260, $got, 'NULL değerli satırlardan sonra sayfa kaybolmamalı');
        $this->assertCount(260, array_unique(array_column($got, 'N')));
        $this->assertArrayNotHasKey('PAGE_RN', $got[0]);
        $this->assertStringContainsString('ORDER BY NVL(TO_CHAR(CARDROLE), CHR(1)), NVL(TO_CHAR(CARDVALUE), CHR(1))', $odbc->sql[0]);
        $this->assertStringContainsString('PAGE_RN > 200', $odbc->sql[1]);
    }

    /** Eski 1: personelin RS PMS'te değiştirdiği misafir notu (guest_comments) yeniden aktarımda ezilmez; değişmemişse Fidelio'dan güncellenir. */
    public function test_batch_keeps_staff_guest_comments(): void
    {
        $this->profileRow();
        $this->source->reservations = array_merge($this->rows('750', $this->d(2), $this->d(5), 0, null, ['REMARKS' => 'Fidelio notu']),
            $this->rows('751', $this->d(2), $this->d(5), 0, null, ['REMARKS' => 'Fidelio notu']));
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $user = User::create(['username' => 'ONBURO', 'name' => 'Ön Büro', 'email' => 'fo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $this->actingAs($user);
        app(ReservationService::class)->update($this->res('750'), ['guest_comments' => 'Personel: geç giriş'], $user->id);
        auth()->logout();

        foreach ($this->source->reservations as &$r) {
            $r['REMARKS'] = 'Fidelio yeni not';
        }
        unset($r);
        $this->restart('reservations');
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $this->assertSame('Personel: geç giriş', $this->res('750')->guest_comments);
        $this->assertSame('Fidelio yeni not', $this->res('751')->guest_comments);
    }

    /** Eski 8: birleştirme kaynak başına Fidelio izlerini (özet, geç konaklama, alt kayıt izi) taşımaz; tek profilin yeniden aktarımı toplamı değiştirmez. */
    public function test_merge_keeps_per_source_legacy_rows_and_totals(): void
    {
        $src = $this->profileSource(['1002', '62']);
        $src->stats = ['1002' => ['STAYS' => 2, 'NIGHTS' => 5, 'FIRST_STAY' => '2020-01-01', 'LAST_STAY' => '2021-01-05', 'ROOM_REVENUE' => 1000, 'OTHER_REVENUE' => 0],
            '62' => ['STAYS' => 1, 'NIGHTS' => 3, 'FIRST_STAY' => '2019-05-01', 'LAST_STAY' => '2019-05-04', 'ROOM_REVENUE' => 600, 'OTHER_REVENUE' => 60]];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $id = fn (string $l) => (int) DB::table('pms_profiles')->where('legacy_id', $l)->value('id');
        $keep = Profile::query()->findOrFail($id('1002'));
        $drop = $id('62');
        $marks = DB::table('pms_legacy_child_marks')->where('profile_id', $drop)->count();
        app(ProfileMergeService::class)->merge($keep, Profile::query()->findOrFail($drop), null);
        $total = fn () => [ProfileStatistics::for($keep->id)['stays'], ProfileStatistics::for($keep->id)['nights'], ProfileStatistics::for($keep->id)['room_revenue']];
        $this->assertSame([3, 8, 1600.0], $total());
        $this->assertSame(1, DB::table('pms_legacy_profile_stats')->where('profile_id', $drop)->count(), 'kaynak satırı kaynak profilde kalır');
        $this->assertSame($marks, DB::table('pms_legacy_child_marks')->where('profile_id', $drop)->count());

        // Yalnız kalan profilin özeti yeniden gelir (canlı eşitleme / tek profil aktarımı): toplam değişmez
        app(FidelioImporter::class)->importFrom('stats', $this->property, [['PROFILE_ID' => '1002', 'STAYS' => 2, 'NIGHTS' => 5, 'FIRST_STAY' => '2020-01-01',
            'LAST_STAY' => '2021-01-05', 'ROOM_REVENUE' => 1000, 'OTHER_REVENUE' => 0]], 'test');
        $this->assertSame([3, 8, 1600.0], $total());
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame([3, 8, 1600.0], $total());
    }

    /** Eski 8: pms_profiles'a bağlanan her tablo birleştirmede bilinçli ele alınmış olmalı (yeni tablo listeye eklenmezse test düşer). */
    public function test_every_table_referencing_profiles_is_reviewed_for_merge(): void
    {
        $this->assertSame([], ProfileMergeService::unreviewedReferences(), 'ProfileMergeService::SPECIAL ya da MOVE listesine ekleyin');
    }

    /**
     * Eski 3: izi olmayan (iz öncesi aktarılmış) profilde RS PMS değeri Fidelio'dan farklıysa korunur ve veri farkı raporuna yazılır; aynıysa iz
     * benimsenir (sonraki Fidelio değişikliği gelir). Silinmiş bağ / kart izsiz profilde geri eklenmez, raporlanır.
     */
    public function test_unmarked_children_keep_rs_pms_values_and_adopt_equal_ones(): void
    {
        $src = $this->profileSource(['1002', '63'], ['1002' => ['EMAIL' => 'a@rocks.test', 'TELEPHONE' => '+90 392 111 11 11']]);
        $src->cards = [['PROFILE_ID' => 1002, 'CARDROLE' => 4, 'CARDVALUE' => 'LOY-1', 'SHORTDESC' => 'LOY']];
        $src->links = [['PROFILE_ID' => 1002, 'LINKED_PROFILE_ID' => 63, 'LINK_TYPE' => 'SPOUSE']];
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $p = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        $this->assertSame([1, 1], [DB::table('pms_profile_memberships')->where('profile_id', $p)->count(), DB::table('pms_profile_relations')->where('profile_id', $p)->count()]);

        // İz öncesi hâl: iz yok; personel e-postayı değiştirmiş, kartı ve bağı silmiş
        DB::table('pms_legacy_child_marks')->where('profile_id', $p)->delete();
        DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', 'email')->update(['value' => 'staff@rocks.test', 'value_normalized' => 'staff@rocks.test']);
        DB::table('pms_profile_memberships')->where('profile_id', $p)->delete();
        DB::table('pms_profile_relations')->where('profile_id', $p)->delete();
        $email = fn () => DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', 'email')->value('value');
        $phone = fn () => DB::table('pms_profile_communications')->where('profile_id', $p)->where('type', 'phone')->value('value');

        $this->restart('profiles');
        $this->assertSame('done', $this->batchUntilDone('profiles')->status);
        $this->assertSame('staff@rocks.test', $email());
        $this->assertSame([0, 0], [DB::table('pms_profile_memberships')->where('profile_id', $p)->count(), DB::table('pms_profile_relations')->where('profile_id', $p)->count()]);
        $this->assertTrue(DB::table('pms_legacy_field_gaps')->where('column_name', 'EMAIL')->where('kind', 'kept_rs_pms')->exists(), 'rapora yazılır');
        $this->assertNotNull(DB::table('pms_legacy_child_marks')->where('profile_id', $p)->where('kind', 'comm_phone')->value('hash'), 'eşit değerin izi benimsenir');
        $this->assertNull(DB::table('pms_legacy_child_marks')->where('profile_id', $p)->where('kind', 'comm_email')->value('hash'), 'farklı değer izlenmez (bir sonraki aktarım da ezmez)');

        // Fidelio'da telefon ve e-posta değişti: benimsenen telefon gelir, izsiz farklı e-posta yine korunur
        $src = $this->profileSource(['1002', '63'], ['1002' => ['EMAIL' => 'b@rocks.test', 'TELEPHONE' => '+90 392 222 22 22']]);
        $src->cards = [['PROFILE_ID' => 1002, 'CARDROLE' => 4, 'CARDVALUE' => 'LOY-1', 'SHORTDESC' => 'LOY']];
        $src->links = [['PROFILE_ID' => 1002, 'LINKED_PROFILE_ID' => 63, 'LINK_TYPE' => 'SPOUSE']];
        $this->restart('profiles');
        $this->batchUntilDone('profiles');
        $this->assertSame(['+90 392 222 22 22', 'staff@rocks.test'], [$phone(), $email()]);
        $this->assertSame([0, 0], [DB::table('pms_profile_memberships')->where('profile_id', $p)->count(), DB::table('pms_profile_relations')->where('profile_id', $p)->count()]);
    }

    /**
     * Y2 / Y5 / eski 11: ekrandaki işlemler (bağlantı denemesi, deneme partisi, şimdi bir parti, toplamı say, bakiyeler, canlı eşitleme) yalnız
     * istek kaydı bırakır; web isteği süreç başlatmaz, Fidelio okumaz. Dakikalık zamanlayıcı (CLI) her isteği ayrı süreçte kesin sınırla
     * çalıştırır; PHP yolu yapılandırmadan. Ekran sırada / çalışıyor / sonuç ve zamanlayıcı nabzı yoksa uyarı gösterir.
     */
    public function test_web_actions_only_queue_and_the_scheduler_runs_them_in_a_child(): void
    {
        $this->source = new FakeFidelioSource($this->dense(30));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 20, 'start_batch' => 20, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id']);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $spawned = [];
        config(['services.fidelio_sync.php_binary' => '/opt/php83/bin/php']);
        FidelioSyncService::$isolate = true;
        FidelioSyncService::$runner = function (array $cmd, int $seconds) use (&$spawned) {
            $spawned[] = [$cmd[0], $cmd[2], $seconds];
            $owner = substr((string) collect($cmd)->first(fn ($a) => str_starts_with($a, '--owner=')), 8);

            return Artisan::call('pms:fidelio-request', ['id' => $cmd[3], '--owner' => $owner]);
        };
        // Açık bakiye kapısı (geçiş gecesi koşulları) FidelioBalancesGateTest'te; burada yalnız sıra ve ayrı süreç denenir
        $this->app->instance(\App\Domain\Migration\Sync\FidelioBalancesGate::class, new class extends \App\Domain\Migration\Sync\FidelioBalancesGate
        {
            public function blocker(int $propertyId): ?string
            {
                return null;
            }
        });
        try {
            $this->actingAs($user);
            $sync->cursors($this->property);
            DB::table('pms_fidelio_sync_cursors')->where('entity', 'reservations')->update(['status' => 'done']);   // açık bakiye rezervasyonu bekler
            foreach ([route('setup.fidelio-sync.test'), route('setup.fidelio-sync.trial'), route('setup.fidelio-sync.control', ['profiles', 'run']),
                route('setup.fidelio-sync.control', ['profiles', 'estimate']), route('setup.fidelio-sync.balances'), route('setup.migration.live')] as $url) {
                $this->post($url)->assertRedirect()->assertSessionHas('status', __('pms.fidelio_sync.queued'));
            }
            $this->post(route('setup.fidelio-sync.trial'))->assertSessionHas('status', __('pms.fidelio_sync.already_queued'));
            $this->assertSame([], $spawned, 'web isteği süreç başlatmaz');
            $this->assertSame([0, 0, 0], [$this->source->pings, $this->source->counts, $this->source->read], 'web isteği Fidelio okumaz');
            $this->assertSame(6, DB::table('pms_fidelio_sync_requests')->where('status', 'queued')->count());
            $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-requests', false)->assertSee('data-no-heartbeat', false)
                ->assertSee(__('pms.fidelio_sync.request_states.queued'));

            $this->artisan('pms:fidelio-sync')->assertSuccessful();   // dakikalık zamanlayıcı
            $this->assertSame(0, DB::table('pms_fidelio_sync_requests')->whereIn('status', ['queued', 'running'])->count());
            $this->assertCount(6, $spawned);
            foreach ($spawned as $s) {
                $this->assertSame(['/opt/php83/bin/php', 'pms:fidelio-request', FidelioSyncService::HARD_SECONDS], $s);
            }
            $req = fn (string $kind) => DB::table('pms_fidelio_sync_requests')->where('kind', $kind)->first();
            $this->assertSame('done', $req('test')->status);
            $this->assertStringContainsString('şğİçöüı', (string) json_decode((string) $req('test')->result, true)['message']);
            $this->assertSame(30, json_decode((string) $req('trial')->result, true)['read']);
            $this->assertSame([20, 30], [(int) $sync->cursor($this->property, 'profiles')->processed, (int) $sync->cursor($this->property, 'profiles')->estimated_total]);
            $this->assertSame(['failed', __('pms.fidelio_sync.err_no_in_house')], [$req('balances')->status, \App\Domain\Migration\Center\MigrationNote::render($req('balances')->error)]);
            $this->assertSame('done', $req('live')->status);
            $this->assertTrue(FidelioSyncService::LOCK_SECONDS > FidelioSyncService::HARD_SECONDS, 'kilit süresi kesin sınırdan uzun');

            $this->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-no-heartbeat', false)->assertSee('data-trial-result', false)
                ->assertSee(__('pms.fidelio_sync.request_states.done'));
        } finally {
            FidelioSyncService::$runner = null;
            FidelioSyncService::$isolate = null;
        }
    }

    /** Y4: ayrı sürecin sıfırdan farklı her çıkışı (çökme, sinyal) hata sayılır: sayaç, yarıya, üçte duraklama, ekranda metin; imleç "çalışıyor"da kalmaz. */
    public function test_any_nonzero_child_exit_is_a_failure_and_the_cursor_never_stays_running(): void
    {
        $this->source = new FakeFidelioSource($this->dense(30));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 20, 'start_batch' => 20, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id']);
        $codes = [255, 137, 1];
        FidelioSyncService::$isolate = true;
        FidelioSyncService::$runner = function () use (&$codes) {   // çocuk partiyi "çalışıyor" yapıp düştü
            DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['status' => 'running', 'running_since' => now()]);

            return array_shift($codes);
        };
        try {
            $c = $sync->runIsolated($this->property, 'profiles');
            $this->assertSame([1, 10, 'active'], [(int) $c->failures_in_row, (int) $c->batch_size, $c->status]);
            $this->assertStringContainsString('255', (string) $c->last_error);
            $c = $sync->runIsolated($this->property, 'profiles');
            $this->assertSame([2, 5, 'active'], [(int) $c->failures_in_row, (int) $c->batch_size, $c->status]);
            $this->assertStringContainsString('137', (string) $c->last_error);

            app(FidelioRequests::class)->queue($this->property, 'batch', 'profiles', null);
            $this->artisan('pms:fidelio-sync');
            $c = $sync->cursor($this->property, 'profiles');
            $this->assertSame([3, 5, 'paused', null], [(int) $c->failures_in_row, (int) $c->batch_size, $c->status, $c->running_since]);
            $r = DB::table('pms_fidelio_sync_requests')->latest('id')->first();
            $this->assertSame('failed', $r->status);
            $this->assertStringContainsString('1', (string) $r->error);
            $this->assertNull($c->last_id, 'imleç ilerlemedi');
        } finally {
            FidelioSyncService::$runner = null;
            FidelioSyncService::$isolate = null;
        }
    }

    /**
     * İçerideki misafir geçişinin geliş aralığı Fidelio'nun kesimine göre (son kapanan gün + 1): paralel dönemde RS iş günü geride kalsa da
     * son günlerde gelen içerideki misafir ilk geçişte gelir. Kapanan gün okunamazsa RS iş günü ile otelin bugününden ileri olanı.
     */
    public function test_in_house_window_follows_fidelio_cutoff_not_the_lagging_business_date(): void
    {
        $this->profileRow();
        $src = $this->source;
        $src->closed = $this->d(3);   // Fidelio 3 gün ileride kapandı; RS iş günü geride
        $src->reservations = $this->rows('760', $this->d(4), $this->d(7), 2, null, ['PROFILE_ID' => 1002]);   // kesim gününde geldi, içeride
        $this->assertSame('done', $this->batchUntilDone('reservations')->status);
        $this->assertSame($this->d(4), $src->inHouseReads[0][1]);
        $this->assertSame('in_house', $this->res('760')->status);

        // Kapanan gün okunamıyor: RS iş günü (10 gün geride) ile otelin bugününden ileri olanı
        $today = now()->toDateString();
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => date('Y-m-d', strtotime($today.' -10 days'))]);
        $src->closed = null;
        $src->inHouseReads = [];
        $this->restart('reservations');
        $this->batchUntilDone('reservations');
        $this->assertSame($today, $src->inHouseReads[0][1]);
    }

    /** A8: dilimli yazımda yarıda kalan parti yeniden çalışınca yeni / güncellenen ve eşlenmemiş alan sayaçları şişmez. */
    public function test_half_written_batch_rerun_does_not_inflate_counters(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tetikleyiciyle hata benzetimi yalnız SQLite');
        }
        $rows = array_map(fn ($r) => $r + ['HOBBYNOTE' => 'not '.$r['PROFILE_ID']], $this->dense(60));
        $this->source = new FakeFidelioSource($rows);
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 60, 'start_batch' => 60, 'min_batch' => 5, 'adaptive' => false, 'strategy' => 'id', 'span' => 1000]);
        DB::statement("CREATE TRIGGER fail_5010 BEFORE INSERT ON pms_profiles WHEN NEW.legacy_id = '5010' BEGIN SELECT RAISE(ABORT, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'); END");
        $c = $sync->runBatch($this->property, 'profiles');
        DB::statement('DROP TRIGGER fail_5010');
        $this->assertSame(1, (int) $c->failures_in_row);
        $this->assertGreaterThan(0, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(), 'önceki dilimler kaldı');
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
        $this->assertSame(60, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());
        $this->assertSame([60, 60], [(int) DB::table('pms_legacy_field_gaps')->where('column_name', 'HOBBYNOTE')->where('kind', 'unmapped')->value('non_empty'),
            (int) DB::table('pms_legacy_field_gaps')->where('entity', 'profiles')->where('kind', 'seen')->sum('non_empty')]);
        $this->assertSame([60, 60, 0], [(int) $c->processed, (int) $c->created, (int) $c->updated], 'sayaçlar şişmez');
    }

    /** A6: tür (ve varlık) başına tek açık istek: denetim ile ekleme arasına giren ikinci tıklama da yeni satır açamaz (benzersiz anahtar). */
    public function test_one_open_request_per_kind_even_under_a_race(): void
    {
        $requests = app(FidelioRequests::class);
        $first = $requests->queue($this->property, 'trial', null, null);
        // Başka bağlantı aynı anda eklemiş gibi: doğrudan açık satır eklemek benzersiz anahtara takılır
        $this->expectException(UniqueConstraintViolationException::class);
        try {
            $this->assertTrue($requests->queue($this->property, 'trial', null, null)->duplicate);
            $this->assertSame(1, DB::table('pms_fidelio_sync_requests')->where('kind', 'trial')->count());
            $this->assertFalse($requests->queue($this->property, 'batch', 'profiles', null)->duplicate);   // başka tür ayrı
            $this->assertFalse($requests->queue($this->property, 'batch', 'reservations', null)->duplicate);
            DB::table('pms_fidelio_sync_requests')->where('id', $first->id)->update(['status' => 'done', 'open_key' => null]);
            $this->assertFalse($requests->queue($this->property, 'trial', null, null)->duplicate);   // biten tekrar istenebilir
        } catch (UniqueConstraintViolationException $e) {
            $this->fail('queue benzersiz anahtar çakışmasını yakalamalı: '.$e->getMessage());
        }
        DB::table('pms_fidelio_sync_requests')->insert(['property_id' => $this->property, 'kind' => 'trial', 'status' => 'queued',
            'open_key' => FidelioRequests::openKey($this->property, 'trial', null), 'created_at' => now()]);
    }

    /** A7: süresi dolan istek (60 dk sırada beklemiş) çalışmaz, "süresi doldu" görünür. */
    public function test_expired_request_does_not_run(): void
    {
        $requests = app(FidelioRequests::class);
        $r = $requests->queue($this->property, 'test', null, null);
        DB::table('pms_fidelio_sync_requests')->where('id', $r->id)->update(['created_at' => now()->subMinutes(FidelioRequests::EXPIRE_MINUTES + 1)]);
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $this->assertSame(0, $this->source->pings, 'süresi dolan istek çalışmadı');
        $row = DB::table('pms_fidelio_sync_requests')->find($r->id);
        $this->assertSame(['expired', null], [$row->status, $row->open_key]);
        $this->assertFalse($requests->queue($this->property, 'test', null, null)->duplicate, 'yeniden istenebilir');
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertSee(__('pms.fidelio_sync.request_states.expired'));
    }

    /** A5: geç konaklama satırına yazılmış rezervasyon sonradan RS PMS'e gelip çıkış yaparsa bir kez sayılır; özet yeniden kurulsa da. */
    public function test_late_stay_is_dropped_when_the_reservation_reaches_rs_pms(): void
    {
        $src = $this->profileSource(['1002']);
        $src->closed = $this->d(-8);
        $src->statStays = [
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '740', 'ARR' => $this->d(-12), 'DEP' => $this->d(-10), 'ROOM' => 1000, 'OTHER' => 100],
            ['PROFILE_ID' => '1002', 'RESERVATION_ID' => '741', 'ARR' => $this->d(-6), 'DEP' => $this->d(-4), 'ROOM' => 500, 'OTHER' => 20],
        ];
        $this->batchUntilDone('profiles');
        $p = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        $src->closed = $this->d(-1);
        $src->reservations = $this->rows('741', $this->d(-6), $this->d(-4), 6, null, ['PROFILE_ID' => 1002]);
        $this->batchUntilDone('reservations');
        $this->assertSame(2, ProfileStatistics::for($p)['stays']);   // 740 özet + 741 geç kayıt

        // 741 sonradan RS PMS'e gelir (ör. Fidelio'da çıkış geri alındı, içeride aktarıldı) ve RS PMS'te çıkış yapar
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $this->rows('741', $this->d(-6), $this->d(-4), 2, null, ['PROFILE_ID' => 1002]), 'test', ['from' => $this->d(-60)]);
        DB::table('pms_reservations')->where('legacy_id', '741')->update(['status' => 'checked_out']);
        $this->assertSame(0, DB::table('pms_legacy_late_stays')->where('reservation_legacy_id', '741')->count(), 'geç kayıt düşer');
        $this->assertSame(2, ProfileStatistics::for($p)['stays'], '741 bir kez');

        // Özet yeniden kurulsa da (geç kayıt yeniden okunsa da) bir kez
        DB::table('pms_legacy_late_stays')->insert(['property_id' => $this->property, 'profile_id' => $p, 'reservation_legacy_id' => '741', 'nights' => 2,
            'arrival_date' => $this->d(-6), 'departure_date' => $this->d(-4), 'room_revenue' => 500, 'other_revenue' => 20, 'updated_at' => now()]);
        $this->restart('profiles');
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['stats_cutoff' => $this->d(-7)]);
        $this->batchUntilDone('profiles');
        $this->assertSame(2, ProfileStatistics::for($p)['stays']);
    }

    /**
     * A4: hata metinleri kişisel veri taşımaz (aktarım hata kaydı, imleç, istek sonucu, günlük): sorgu istisnasında SQLSTATE, tablo / kolon,
     * eski kimlik; bağlı değerler yok. Anonimleştirme eski hata kayıtlarını da temizler.
     */
    public function test_error_texts_carry_no_personal_data(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tetikleyiciyle hata benzetimi yalnız SQLite');
        }
        Log::spy();
        $this->profileSource(['77', '78'], ['77' => ['NAME1' => 'ZEYNEPOVA', 'NAME2' => 'GIZEMLI'], '78' => ['NAME1' => 'KARAKAYALI', 'NAME2' => 'BURCU']]);
        // Kayıt hatası (satır düzeyi) ve parti hatası (kilitlenme): ikisinin de iletisinde SQL ve misafir adı var
        DB::statement("CREATE TRIGGER fail_77 BEFORE INSERT ON pms_profiles WHEN NEW.legacy_id = '77' BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: last_name'); END");
        $this->batchUntilDone('profiles');
        DB::statement('DROP TRIGGER fail_77');
        $err = (string) DB::table('pms_legacy_import_errors')->where('legacy_id', '77')->value('error');
        $this->assertStringContainsString('pms_profiles', $err);
        $this->assertStringNotContainsString('ZEYNEPOVA', $err);

        DB::statement("CREATE TRIGGER dl_78 BEFORE UPDATE ON pms_profiles WHEN NEW.legacy_id = '78' BEGIN SELECT RAISE(ABORT, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'); END");
        $this->restart('profiles');
        $req = app(FidelioRequests::class)->queue($this->property, 'batch', 'profiles', null);
        $this->artisan('pms:fidelio-sync');
        DB::statement('DROP TRIGGER dl_78');
        $c = app(FidelioSyncService::class)->cursor($this->property, 'profiles');
        $r = DB::table('pms_fidelio_sync_requests')->find($req->id);
        foreach (['cursor' => (string) $c->last_error, 'request' => $r->error.' '.$r->result] as $where => $text) {
            $this->assertNotSame('', trim($text), $where);
            $this->assertStringNotContainsString('KARAKAYALI', $text, $where);
            $this->assertStringNotContainsString('BURCU', $text, $where);
        }
        $this->assertStringContainsString('1213', (string) $c->last_error);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, 'KARAKAYALI') || str_contains((string) $m, 'ZEYNEPOVA'))]);
    }

    /** A3: çocuk süreç sinyalle ölürse (gerçek kill -9) parti hatalı sayılır; imleç ve istek "çalışıyor"da kalmaz, hemen kapanır. */
    public function test_child_killed_by_a_signal_is_a_failure(): void
    {
        if (! function_exists('posix_getpid') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX sinyali gerekir');
        }
        $this->source = new FakeFidelioSource($this->dense(10));
        $this->app->instance(FidelioSource::class, $this->source);
        $script = tempnam(sys_get_temp_dir(), 'kill9');
        file_put_contents($script, "#!/bin/sh\nkill -9 \$\$\n");
        chmod($script, 0700);
        config(['services.fidelio_sync.php_binary' => $script]);
        FidelioSyncService::$isolate = true;
        try {
            app(FidelioSyncService::class)->cursors($this->property);
            $req = app(FidelioRequests::class)->queue($this->property, 'batch', 'profiles', null);
            $this->artisan('pms:fidelio-sync')->assertSuccessful();
            $c = app(FidelioSyncService::class)->cursor($this->property, 'profiles');
            $this->assertSame([1, null], [(int) $c->failures_in_row, $c->running_since]);
            $this->assertNotSame('running', $c->status);
            $this->assertStringContainsString('137', (string) $c->last_error);
            $r = DB::table('pms_fidelio_sync_requests')->find($req->id);
            $this->assertSame(['failed', null], [$r->status, $r->open_key]);
            $this->assertNotNull($r->finished_at);
        } finally {
            FidelioSyncService::$isolate = null;
            @unlink($script);
        }
    }

    /** Otel 1: şema varsayılanı PROISV (çalışan sorgular orada); kayıtlı ayar korunur. */
    public function test_schema_defaults_to_proisv_and_a_saved_schema_is_kept(): void
    {
        $sync = app(FidelioSyncService::class);
        $this->assertSame('PROISV', $sync->settings($this->property)['schema']);
        $this->assertStringContainsString('FROM PROISV.PRO_ISV_PROFILEINFO', (new OdbcFidelioSource($sync->settings($this->property)))->maxIdSql('profiles'));
        $sync->save($this->property, ['schema' => 'V8LIVE'], null);
        $this->assertSame('V8LIVE', $sync->settings($this->property)['schema']);
    }

    /**
     * Otel 2: profil 5 dakikada bir 1000'er (kendiliğinden büyümez, aralık kısalmaz); öteki varlıklar 100'den. Yeni imleçte pencere en az
     * 2 × parti; ekranda başlangıç / üst sınır değişince pencere uyar, elle verilen genişlik korunur. Aralık tek yerden (Geçiş Merkezi).
     * Rezervasyon ve folyo 500'den, üst sınır 1000.
     */
    public function test_profile_cursor_defaults_and_span_follow_the_batch(): void
    {
        $sync = app(FidelioSyncService::class);
        $c = $sync->cursors($this->property);
        $this->assertSame([1000, 1000, 1000, 5, 5, 2000], [(int) $c['profiles']->start_batch, (int) $c['profiles']->batch_size, (int) $c['profiles']->max_batch,
            (int) $c['profiles']->every_minutes, (int) $c['profiles']->min_every_minutes, (int) $c['profiles']->span]);
        $this->assertSame([500, 500, 1000, 5, 1000], [(int) $c['reservations']->start_batch, (int) $c['reservations']->batch_size, (int) $c['reservations']->max_batch,
            (int) $c['reservations']->every_minutes, (int) $c['reservations']->span]);
        $this->assertSame(5, (int) $sync->settings($this->property)['every_minutes'], 'Geçiş Merkezi satırı aynı aralığı gösterir');

        $form = fn (object $c, array $v) => $v + collect(FidelioSyncService::ENTITY_FIELDS)->mapWithKeys(fn ($k) => [$k => $c->{$k} ?? null])->all();
        $sync->configure($this->property, 'reservations', $form($c['reservations'], ['start_batch' => 600, 'max_batch' => 1500]));
        $this->assertSame(1200, (int) $sync->cursor($this->property, 'reservations')->span, 'pencere partiye uyar');
        $sync->configure($this->property, 'reservations', $form($sync->cursor($this->property, 'reservations'), ['span' => 700]));
        $sync->configure($this->property, 'reservations', $form($sync->cursor($this->property, 'reservations'), ['start_batch' => 800]));
        $this->assertSame(700, (int) $sync->cursor($this->property, 'reservations')->span, 'elle verilen genişlik korunur');
    }

    /**
     * Otel 3: küçülme Fidelio okumasına bakar. Yazma uzun sürse de (okuma hızlı) parti küçülmez; okuma hedefi aşınca küçülür. Toplam süre
     * için yavaş parti koruması kalır.
     */
    public function test_batch_shrinks_on_fidelio_read_time_not_on_write_time(): void
    {
        $this->source = new FakeFidelioSource($this->dense(200));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        $set = fn (array $v) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update($v);
        $set(['batch_size' => 40, 'start_batch' => 40, 'min_batch' => 20, 'max_batch' => 40, 'span' => 1000, 'adaptive' => true, 'target_seconds' => 1, 'slow_seconds' => 60, 'strategy' => 'id']);
        DB::listen(function ($q) {   // yazma yavaş: her profil eklemesi 40 ms (40 profil 1,6 sn > hedef 1 sn)
            if (preg_match('/^insert into ["`]pms_profiles["`]/', $q->sql)) {   // SQLite çift tırnak, MariaDB ters tırnak
                usleep(40_000);
            }
        });
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertGreaterThan(1000, (int) $c->last_duration_ms, 'toplam süre hedefi aştı');
        $this->assertSame(40, (int) $c->batch_size, 'okuma hızlı: küçülmez');
        $this->source->sleepMs = 1200;   // Fidelio yavaş
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(30, (int) $c->batch_size, 'okuma hedefi aştı: ×0,75');
        $batches = DB::table('pms_fidelio_sync_batches')->where('property_id', $this->property)->orderBy('id')->get();
        $this->assertCount(2, $batches);
        $this->assertLessThan(1000, (int) $batches[0]->read_ms);
        $this->assertGreaterThanOrEqual(1200, (int) $batches[1]->read_ms);
    }

    /** Otel (5 dk): parti aralıktan uzun sürerse ikincisi başlamaz (kilit); bitince sıradaki dakikada başlar (aralık başlangıçtan sayılır). */
    public function test_long_batch_blocks_the_next_and_the_next_starts_the_minute_after(): void
    {
        $this->source = new FakeFidelioSource($this->dense(20));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->save($this->property, ['auto' => true], null);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', '<>', 'profiles')->update(['status' => 'stopped']);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['status' => 'active', 'batch_size' => 5, 'start_batch' => 5, 'adaptive' => false, 'every_minutes' => 5]);
        FidelioSyncService::$isolate = false;
        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 600);
        $this->assertTrue($lock->get());   // 7 dakikalık parti sürüyor
        $this->assertNull($sync->runDue($this->property), 'ikinci parti başlamaz');
        $this->assertSame(0, $this->source->read);
        $lock->release();
        // Parti 7 dakika sürdü, 30 sn önce bitti: aralık başlangıçtan (7,5 dk önce) sayılır, hemen başlar
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['last_run_at' => now()->subSeconds(30), 'last_duration_ms' => 7 * 60 * 1000]);
        $this->assertNotNull($sync->runDue($this->property), 'bitince sıradaki dakikada başlar');
        // Kısa parti (10 sn) 1 dk önce bitti: 5 dakika dolmadı, beklenir
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['last_run_at' => now()->subMinute(), 'last_duration_ms' => 10_000]);
        $this->assertNull($sync->runDue($this->property));
    }

    /** Hata metni: Windows-1254 bayt metni silinmez, çevrilir; boşsa genel metin; kesme işaretli ad sızmaz. */
    public function test_safe_error_handles_encoding_empty_text_and_apostrophes(): void
    {
        $cp = fn (string $s) => mb_convert_encoding($s, 'Windows-1254', 'UTF-8');
        $this->assertSame('ORA-01017: geçersiz kullanıcı şifresi', SafeError::of(new \RuntimeException($cp('ORA-01017: geçersiz kullanıcı şifresi'))));
        $this->assertStringContainsString('RuntimeException', SafeError::of(new \RuntimeException('')));
        $this->assertSame('', SafeError::text(''));
        foreach ([
            "Duplicate entry 'O'Brien Patrick' for key 'pms_profiles.x_unique'", "Duplicate entry 'Dias' Maria for key Lopes' for key 'x'", "Duplicate entry 'O'Brien Pat",
            "Incorrect string value: 'O'Brien' Patrick' for column `db`.`t`.`first_name` at row 1", "Incorrect integer value: 'O'Brien Patrick' for column 'adults' at row 1",
            "Profil 'O'Brien Patrick' yazılamadı", $cp("Profil 'O'Brien Şükrü Patrick' yazılamadı"),
        ] as $text) {
            $safe = SafeError::text($text);
            $this->assertNotSame('', $safe);
            $this->assertDoesNotMatchRegularExpression('/Brien|Patrick|Pat\b|Şükrü|Maria|Lopes|Dias/u', $safe, $safe);
        }
        $pdo = new \PDOException("SQLSTATE[23000]: 1062 Duplicate entry 'key O'Brien' for key 'pms_profiles_legacy_unique'");
        $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'key O'Brien' for key 'pms_profiles_legacy_unique'"];
        $safe = SafeError::of(new QueryException('mysql', 'insert into `pms_profiles` (`last_name`) values (?)', ["O'Brien"], $pdo));
        $this->assertStringContainsString('SQLSTATE[23000] 1062 tablo pms_profiles kolon pms_profiles_legacy_unique', $safe);
        $this->assertStringNotContainsString('Brien', $safe);
    }

    /** Canlı istekte kaynağın hatası (Windows-1254 ya da boş metin) isteği "bitti" göstermez; Geçiş Merkezi'nde de hata kalır. */
    public function test_a_source_exception_always_fails_the_request(): void
    {
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        foreach ([mb_convert_encoding('ORA-00942: tablo ya da görünüm yok: şema', 'Windows-1254', 'UTF-8') => 'görünüm yok', '' => 'RuntimeException'] as $message => $expected) {
            $this->mock(FidelioSuite8Adapter::class, function ($m) use ($message) {
                $m->shouldReceive('legacySystem')->andReturn('fidelio');
                $m->shouldReceive('syncSource')->andReturn('fidelio');
                $m->shouldReceive('liveReservations')->andThrow(new \RuntimeException((string) $message));
            });
            $r = app(FidelioRequests::class)->runNow($this->property, 'live');
            $this->assertSame('failed', $r->status);
            $this->assertStringContainsString($expected, (string) $r->error);
            $this->assertNotEmpty(json_decode((string) $r->result, true));
            $this->assertStringContainsString($expected, (string) (MigrationSettings::state($this->property, 'live_sync')['last_error'] ?? ''));
        }
    }

    /** En büyük parti (5000): yarım parti izi sığar (MariaDB'de text 64 KB idi, 1406). */
    public function test_pending_mark_fits_the_largest_batch(): void
    {
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        $ids = range(1000001, 1000000 + FidelioSyncService::MAX_BATCH);
        foreach (array_chunk($ids, 500) as $part) {
            DB::table('pms_profiles')->insert(array_map(fn ($id) => ['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'A', 'display_name' => 'A',
                'legacy_system' => 'fidelio', 'legacy_id' => (string) $id, 'created_at' => now(), 'updated_at' => now()], $part));
        }
        $c = $sync->cursor($this->property, 'profiles');
        (fn () => $this->beginWrite((int) $c->property_id, $c, array_map(fn ($id) => ['PROFILE_ID' => $id], $ids)))->call($sync);
        $pending = json_decode((string) $sync->cursor($this->property, 'profiles')->pending, true);
        $this->assertSame([5000, 5000], [count($pending['ids']), count($pending['before'])]);
    }

    /**
     * Geçici yavaşlıkla küçülmüş parti başlangıç büyüklüğüne ikiye katlanarak döner; başlangıcın üstünde okuma hedefin yarısından kısaysa
     * ikiye katlanır (500 → 1000 bir partide), değilse adım kadar büyür; tavanı aşmaz.
     */
    public function test_shrunken_batch_doubles_back_to_the_start_size(): void
    {
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        $c = $sync->cursor($this->property, 'profiles');
        $size = function (int $from, int $start, int $max, int $ms = 1000) use ($sync, $c): int {
            $cursor = (object) (['batch_size' => $from, 'start_batch' => $start, 'max_batch' => $max, 'min_batch' => 20, 'step' => 10, 'adaptive' => 1, 'target_seconds' => 20,
                'slow_seconds' => 60, 'phase' => 'id'] + (array) $c);

            return (fn () => $this->resize($cursor, $ms, true, $from)['batch_size'])->call($sync);
        };
        $this->assertSame([1000, 1000, 250, 500, 1000], [$size(500, 1000, 1000), $size(750, 1000, 1000), $size(125, 1000, 1000), $size(250, 1000, 1000), $size(500, 1000, 2000)]);
        $this->assertSame([1000, 510, 1000, 600], [$size(500, 500, 1000), $size(500, 500, 1000, 15_000), $size(995, 500, 1000), $size(300, 1000, 600)]);
        $this->assertSame([375, 250], [$size(500, 1000, 1000, 21_000), $size(500, 1000, 1000, 61_000)], 'küçülme kuralı aynı');
    }
}
