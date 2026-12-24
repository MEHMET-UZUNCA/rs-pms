<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Profile bağlı PROISV view'ları (proisv-tam, docs/06 §6.10): kimlik bildirimi RS PMS'te boş alanları doldurur, dolunun üstüne yazmaz;
 * bütün satırlar ham kayıtta ve veri farkında kalır; tamamlama imleci aktarılmış profillere yalnız bu view'ları okuyarak ekler. Veriler uydurmadır.
 */
class FidelioCompletionTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([
            self::profile('3001', 'YILMAZ', 'ZEYNEP', ['OCCUPATION' => 'MUHENDIS']),
            self::profile('3002', 'KAYA', 'ALI', ['TELEPHONE' => '+90 532 000 00 01']),
            self::profile('3003', 'DEMIR', 'CAN'),
        ]);
        $this->app->instance(FidelioSource::class, $this->source);
        // Rezervasyon aktarımı bitmiş (tamamlamanın rezervasyon aşaması bitmemiş aktarımı bekler; bekleme FidelioCompletionWaitTest'te)
        app(FidelioSyncService::class)->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['status' => 'done']);
    }

    private static function profile(string $id, string $name1, string $name2, array $extra = []): array
    {
        return ['PROFILE_ID' => $id, 'NAME1' => $name1, 'NAME2' => $name2, 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-03-0'.substr($id, -1).' 10:00:00',
            'NATION' => 'TR', 'ACTIVE_STATUS' => '1'] + $extra;
    }

    /** @return array<string, mixed> bir bildirim satırı (38 kolonun çoğu) */
    private static function kbs(string $profile, string $tc, string $arrival, array $extra = []): array
    {
        return array_merge(['SIRANO' => '1', 'PROFILE_ID' => $profile, 'YDET_ID' => null, 'TCKIMLIKNO' => $tc, 'HES_CODE' => 'X1Y2Z3', 'SOYADI' => 'YILMAZ', 'ADI' => 'ZEYNEP',
            'BABAADI' => 'MEHMET', 'ANAADI' => 'FATMA', 'DOGUMYERI' => 'LEFKOSA', 'DOGUMTARIHI' => '1980-02-01', 'DOGUMTARIHI2' => '1980-02-01', 'UYRUGU' => 'T.C.',
            'UYRUK_KODU' => '052', 'KIMLIKBELGESITURU' => 'NUFUS CUZDANI', 'KIMLIKSERINO' => 'A12B34567', 'NUFUSAKAYITLIOLDUGUIL' => 'ANKARA',
            'NUFUSAKAYITLIOLDUGUILCE' => 'CANKAYA', 'NUFUSAKAYITLIOLDUGUMAHALLE' => 'KIZILAY', 'NUFUSCILT' => '12', 'NUFUSAILESIRA' => '34', 'NUFUSSIRANO' => '56',
            'CINSIYET' => 'K', 'MEDENIHALI' => 'E', 'ISI' => 'OGRETMEN', 'IKAMETADRESI' => 'ATATURK CAD. 5 GIRNE', 'TELEPHONE' => '+90 392 000 00 02',
            'MOBILETELEPHONE' => '+90 533 000 00 03', 'GELISTARIHI' => $arrival, 'GELISTARIHI2' => $arrival, 'ARACPLAKANO' => null, 'RESORT' => 'ROCKS'], $extra);
    }

    private function profileId(string $legacy): int
    {
        return (int) DB::table('pms_profiles')->where('legacy_system', 'fidelio')->where('legacy_id', $legacy)->value('id');
    }

    private function importProfiles(): void
    {
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 50, 'start_batch' => 50, 'adaptive' => false]);
        $c = $sync->runBatch($this->property, 'profiles');
        $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
    }

    public function test_identity_report_fills_only_empty_fields_keeps_every_row_raw_and_shows_unused_columns(): void
    {
        $roomType = $this->roomType();
        $res = $this->reservation($roomType, $this->rateCode(), '2026-12-01', 2);
        DB::table('pms_reservation_nights')->where('reservation_id', $res)->orderBy('stay_date')->limit(1)->update(['legacy_id' => '77001']);
        $this->source->identities = [
            self::kbs('3001', '10000000146', '2024-05-01', ['YDET_ID' => '77001', 'ARACPLAKANO' => 'ABC 123']),
            self::kbs('3001', '10000000146', '2023-01-01', ['BABAADI' => 'ESKI', 'KIMLIKSERINO' => 'ESKI1']),   // eski bildirim: alanlara yazılmaz, ham kayıtta kalır
            self::kbs('3002', '10000000146', '2024-04-01', ['MEDENIHALI' => 'DUL']),   // tanınmayan medeni hal: yazılmaz, veri farkında
        ];
        $this->importProfiles();

        $p = DB::table('pms_profiles')->where('id', $this->profileId('3001'))->first();
        $this->assertSame(['MEHMET', 'FATMA', 'LEFKOSA', '1980-02-01', 'female', 'married'],
            [$p->father_name, $p->mother_name, $p->birth_place, substr((string) $p->birth_date, 0, 10), $p->gender, $p->marital_status]);
        $this->assertSame('MUHENDIS', $p->occupation, 'dolu alanın üstüne yazılmaz');
        $doc = DB::table('pms_profile_identities')->where('profile_id', $p->id)->where('document_type', 'tc_id')->first();
        $this->assertSame('A12B34567', $doc->serial_number);
        $this->assertSame(['il' => 'ANKARA', 'ilce' => 'CANKAYA', 'mahalle' => 'KIZILAY', 'cilt' => '12', 'aile_sira' => '34', 'sira_no' => '56', 'hes_code' => 'X1Y2Z3'],
            json_decode((string) $doc->registry, true));
        $this->assertSame(['home', 'ATATURK CAD. 5 GIRNE'], array_values((array) DB::table('pms_profile_addresses')->where('profile_id', $p->id)->first(['type', 'line1'])));
        $this->assertSame(['mobile' => '+90 533 000 00 03', 'phone' => '+90 392 000 00 02'],
            DB::table('pms_profile_communications')->where('profile_id', $p->id)->whereIn('type', ['phone', 'mobile'])->orderBy('type')->pluck('value', 'type')->all());
        $this->assertSame('ABC 123', DB::table('pms_reservations')->where('id', $res)->value('vehicle_plate'));

        // Profilde telefon vardı: eklenmez (cep yoktu: eklenir); tanınmayan medeni hal yazılmaz
        $p2 = $this->profileId('3002');
        $this->assertSame(['+90 532 000 00 01'], DB::table('pms_profile_communications')->where('profile_id', $p2)->where('type', 'phone')->pluck('value')->all());
        $this->assertSame(1, DB::table('pms_profile_communications')->where('profile_id', $p2)->where('type', 'mobile')->count());
        $this->assertNull(DB::table('pms_profiles')->where('id', $p2)->value('marital_status'), 'Fidelio kodu tahmin edilmez');

        // Ham kayıt: profilin bütün bildirim satırları, bütün kolonlarıyla
        $raw = LegacyRawRecords::get($this->property, 'identities', '3001');
        $this->assertSame('PRO_GIYKIMBIL', $raw['view']);
        $this->assertSame(['MEHMET', 'ESKI'], array_column($raw['rows'], 'BABAADI'));
        $this->assertSame('NUFUS CUZDANI', $raw['common']['KIMLIKBELGESITURU']);
        // Veri farkı: okunmayan dolu kolon (belge türü) yazılmıyor; tanınmayan medeni hal
        $gaps = DB::table('pms_legacy_field_gaps')->where('view_name', 'PRO_GIYKIMBIL')->where('kind', '!=', 'columns')->pluck('kind', 'column_name')->all();
        $this->assertSame('unmapped', $gaps['KIMLIKBELGESITURU'] ?? null);
        $this->assertArrayNotHasKey('DOGUMTARIHI', $gaps, 'DOGUMTARIHI2\'nin yedeği: saklanmıyor görünmez (testçi ah)');
        $this->assertSame('unknown_code', $gaps['MEDENIHALI'] ?? null);
        $this->assertArrayNotHasKey('BABAADI', $gaps);
        $this->assertArrayNotHasKey('SOYADI', $gaps);

        // Yeniden okuma: çift kayıt yok, değişmiş RS PMS değeri korunur
        DB::table('pms_profiles')->where('id', $p->id)->update(['father_name' => 'RS PMS']);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['status' => 'active', 'phase' => 'backfill', 'last_key' => null, 'last_id' => null]);
        app(FidelioSyncService::class)->runBatch($this->property, 'profiles');
        $this->assertSame('RS PMS', DB::table('pms_profiles')->where('id', $p->id)->value('father_name'));
        $this->assertSame(1, DB::table('pms_profile_addresses')->where('profile_id', $p->id)->count());
        $this->assertSame(2, DB::table('pms_profile_communications')->where('profile_id', $p->id)->whereIn('type', ['phone', 'mobile'])->count());
        $this->assertSame(1, DB::table('pms_legacy_raw_records')->where('entity', 'identities')->where('legacy_id', '3001')->count());
    }

    public function test_links_and_cards_are_kept_raw_with_every_column(): void
    {
        $this->source->links = [['PROFILE_ID' => '3001', 'PROFILE_GLOBAL_ID' => 'G1', 'LINKED_PROFILE_ID' => '3002', 'LINKED_PROFILE_GLOBAL_ID' => 'G2', 'LINK_TYPE' => 'SPOUSE',
            'LP_ACTIVE_STATUS' => '1', 'LP_NAME1' => 'KAYA', 'LP_FORMATTEDNAME' => 'KAYA, ALI', 'EXTRA_COL' => 'yeni']];
        $this->source->cards = [['PROFILE_ID' => '3001', 'CARDROLE' => '4', 'SHORTDESC' => 'LOY', 'LONGDESC' => 'Sadakat', 'CARDVALUE' => '4111111111111111']];
        $this->importProfiles();

        $links = LegacyRawRecords::get($this->property, 'links', '3001');
        $this->assertSame(['PROFILE_ID' => '3001', 'PROFILE_GLOBAL_ID' => 'G1', 'LINKED_PROFILE_ID' => '3002', 'LINKED_PROFILE_GLOBAL_ID' => 'G2', 'LINK_TYPE' => 'SPOUSE',
            'LP_ACTIVE_STATUS' => '1', 'LP_NAME1' => 'KAYA', 'LP_FORMATTEDNAME' => 'KAYA, ALI', 'EXTRA_COL' => 'yeni'], $links['common'], 'bütün kolonlar ham kayıtta');
        $this->assertSame('4111111111111111', LegacyRawRecords::get($this->property, 'cards', '3001')['common']['CARDVALUE'], 'kart view\'ı maskelenmez');
        $gaps = DB::table('pms_legacy_field_gaps')->where('view_name', 'PRO_ISV_IND_FAM_LINKS')->where('kind', 'unmapped')->pluck('column_name')->all();
        $this->assertSame(['EXTRA_COL'], $gaps, 'bağlı profilin adı / durumu türetilir, fark sayılmaz');
    }

    public function test_completion_cursor_adds_identity_links_and_cards_to_imported_profiles_in_batches_and_can_pause(): void
    {
        $this->importProfiles();   // view'lar boşken aktarılmış (04cbd9f ile aktarılanlar gibi)
        $this->assertSame(0, DB::table('pms_legacy_raw_records')->where('entity', 'identities')->count());
        $this->source->identities = [self::kbs('3001', '10000000146', '2024-05-01'), self::kbs('3003', '10000000146', '2024-05-02')];
        $this->source->links = [['PROFILE_ID' => '3003', 'LINKED_PROFILE_ID' => '3001', 'LINK_TYPE' => 'SPOUSE']];
        $this->source->cards = [['PROFILE_ID' => '3003', 'CARDROLE' => '3', 'SHORTDESC' => 'VAT', 'CARDVALUE' => 'VAT-9']];
        $completion = app(FidelioCompletion::class);
        $this->assertSame('idle', $completion->runBatch($this->property)['status'], 'başlatılmadan çalışmaz');
        $completion->control($this->property, 'start', null, 2);
        $this->assertSame(FidelioCompletion::MIN_BATCH, $completion->state($this->property)['batch']);

        // Parti büyüklüğü en az MIN_BATCH: üç profil tek partide; profiller yeniden okunmaz
        $this->source->byIds = [];
        $s = $completion->runBatch($this->property);
        $this->assertSame(['running', 3, 3], [$s['status'], $s['processed'], $s['last_rows']], (string) $s['last_error']);
        $this->assertSame(['identities', 'links', 'cards'], array_column($this->source->byIds, 0));
        $this->assertSame('FATMA', DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'));
        $this->assertSame(1, DB::table('pms_profile_relations')->where('profile_id', $this->profileId('3003'))->count());
        $this->assertSame(['3001', '3003'], DB::table('pms_legacy_raw_records')->where('entity', 'identities')->orderBy('legacy_id')->pluck('legacy_id')->all());
        // Sonraki aşamalar (rezervasyon, geçmiş konaklama, envanter) boş: her parti bir aşama ilerler
        $s = $completion->runBatch($this->property);
        $this->assertSame(['running', 'reservations'], [$s['status'], $s['phase']]);
        $this->assertSame('history', $completion->runBatch($this->property)['phase']);
        $completion->runBatch($this->property);
        $this->assertSame('done', $completion->runBatch($this->property)['status']);

        // Baştan: tekrar çalışınca çift kayıt yok
        $before = [DB::table('pms_profile_relations')->count(), DB::table('pms_profile_memberships')->count(), DB::table('pms_profile_addresses')->count(),
            DB::table('pms_profile_communications')->count(), DB::table('pms_legacy_raw_records')->count()];
        $completion->control($this->property, 'restart');
        $completion->control($this->property, 'pause');
        $this->assertSame('paused', $completion->runBatch($this->property)['status'], 'duraklatılmış imleç okumaz');
        $completion->control($this->property, 'resume');
        $s = $completion->runBatch($this->property);
        $this->assertSame([3, 0], [$s['processed'], $s['failures']], (string) $s['last_error']);
        for ($i = 0; $i < 5 && $completion->runBatch($this->property)['status'] === 'running'; $i++);
        $this->assertSame('done', $completion->state($this->property)['status']);
        $this->assertSame($before, [DB::table('pms_profile_relations')->count(), DB::table('pms_profile_memberships')->count(), DB::table('pms_profile_addresses')->count(),
            DB::table('pms_profile_communications')->count(), DB::table('pms_legacy_raw_records')->count()]);
    }

    public function test_completion_failure_keeps_position_and_pauses_after_three_and_missing_view_is_noted(): void
    {
        $this->importProfiles();
        $this->source->identities = [self::kbs('3001', '10000000146', '2024-05-01')];
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $this->source->failSub['links'] = 3;   // bağlantı koptu: konum ilerlemez, hiçbir şey yazılmaz
        for ($i = 1; $i <= 3; $i++) {
            $s = $completion->runBatch($this->property);
            $this->assertSame([0, $i], [(int) $s['last_id'], $s['failures']]);
        }
        $this->assertSame('paused', $s['status']);
        $this->assertStringContainsString('ORA-03113', (string) $s['last_error']);
        $this->assertNull(DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'), 'okuma bitmeden yazılmaz');

        // Kartlar view'ı yok (ORA-00942): not düşülür, diğerleri yazılır
        $this->source->failCards = true;
        $completion->control($this->property, 'resume');
        $s = $completion->runBatch($this->property);
        $this->assertSame(0, $s['failures']);
        $this->assertArrayHasKey('cards', $s['notes']);
        $this->assertSame('FATMA', DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'));
    }

    public function test_completion_runs_from_scheduler_command_under_the_sync_lock_and_from_the_screen(): void
    {
        $this->importProfiles();
        $this->source->identities = [self::kbs('3001', '10000000146', '2024-05-01')];
        Artisan::call('pms:fidelio-complete');   // başlatılmamış: bir şey yapmaz
        $this->assertSame('idle', app(FidelioCompletion::class)->state($this->property)['status']);

        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $this->assertTrue($lock->get());
        app(FidelioCompletion::class)->control($this->property, 'start');
        Artisan::call('pms:fidelio-complete');   // aktarım partisi sürüyor: istek sırada kalır
        $this->assertSame(0, app(FidelioCompletion::class)->state($this->property)['processed']);
        $this->assertSame('queued', DB::table('pms_fidelio_sync_requests')->where('kind', 'complete')->value('status'));
        $lock->release();
        Artisan::call('pms:fidelio-complete');
        $this->assertSame(3, app(FidelioCompletion::class)->state($this->property)['processed']);
        $this->assertSame('FATMA', DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'));
        $this->assertContains('complete', FidelioRequests::KINDS);

        // Ekran: kart ve düğmeler
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-completion="running"', false)
            ->assertSee(__('pms.fidelio_completion.title'));
        $this->actingAs($user)->post(route('setup.fidelio-sync.completion', 'pause'))->assertRedirect();
        $this->assertSame('paused', app(FidelioCompletion::class)->state($this->property)['status']);
    }

    /** İnceleme Dev3-3: parti sürerken "Baştan" basılırsa parti sonu eski konumu yazmaz; o sırada verilen parti büyüklüğü de kalır. */
    public function test_restart_during_a_batch_is_not_overwritten_by_the_batch_end(): void
    {
        $this->importProfiles();
        $completion = app(FidelioCompletion::class);
        $this->assertSame(1000, $completion->state($this->property)['batch'], 'varsayılan parti 1000 (317 bin profil ≤ 6 saat)');
        $completion->control($this->property, 'start', null, 10);

        $this->source->onIds = function (string $part) use ($completion) {
            if ($part === 'identities') {
                $this->source->onIds = null;
                $completion->control($this->property, 'restart', null, 50);
            }
        };
        $s = $completion->runBatch($this->property);
        $this->assertSame([0, 0, 'profiles', 50, 1], [$s['last_id'], $s['processed'], $s['phase'], $s['batch'], $s['round']]);
        $this->assertSame($s, $completion->state($this->property));
    }

    /** İnceleme Dev3-5: alt view dilimi bütün profil eşlemesini okumaz (dilimin profilleri kilitlenirken okunur). */
    public function test_child_slices_read_only_the_profiles_they_touch(): void
    {
        $this->importProfiles();
        $this->source->identities = [self::kbs('3001', '10000000146', '2024-05-01')];
        $full = 0;
        DB::listen(function ($q) use (&$full) {
            if (preg_match('/from .pms_profiles. where .property_id. = \\? and .legacy_system. = \\?$/i', $q->sql)) {
                $full++;
            }
        });
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $completion->runBatch($this->property);
        $this->assertSame(0, $full);
        $this->assertSame('FATMA', DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'));
    }

    /** İnceleme Dev4: parti bitmeden süreç sonlanırsa (çökme, süre sınırı) hata sayılır; üçüncüde imleç duraklar, aynı parti sonsuz denenmez. */
    public function test_a_batch_killed_midway_counts_as_a_failure_and_pauses_after_three(): void
    {
        $this->importProfiles();
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        $crashed = null;
        $this->source->onIds = function () use (&$crashed, $completion) {
            $crashed ??= $completion->state($this->property);   // süreç burada ölür: kalan durum budur
        };
        for ($i = 1; $i <= 3; $i++) {
            $crashed = null;
            $completion->runBatch($this->property);
            $this->assertNotNull($crashed['in_flight']);
            DB::table('pms_settings')->where('property_id', $this->property)->where('key', FidelioCompletion::KEY)->update(['value' => json_encode($crashed)]);
        }
        $s = $completion->runBatch($this->property);
        $this->assertSame(['paused', 3, 0], [$s['status'], $s['failures'], $s['processed']]);
        $this->assertSame(__('pms.fidelio_completion.interrupted', ['at' => now()->toDateTimeString()]), $s['last_error']);
        $this->assertNull($s['in_flight']);

        // Sürdürünce işaret kalkar, parti biter, sayaç sıfırlanır
        $this->source->onIds = null;
        $completion->control($this->property, 'resume');
        $s = $completion->runBatch($this->property);
        $this->assertSame(['running', 0, 3, null], [$s['status'], $s['failures'], $s['processed'], $s['in_flight']]);
        $this->assertSame(['Tamamlama partisi', 'Completion batch'], [__('pms.fidelio_sync.request_kinds.complete', [], 'tr'), __('pms.fidelio_sync.request_kinds.complete', [], 'en')], 'HATA-147');
    }

    /** Sıra koruması (AFTER) yalnız rezervasyonu bağlar: tamamlama profil bitmeden de çalışır, ilerlemesi sırayı açmaz; kilit iki yönlü. */
    public function test_completion_runs_before_profiles_finish_but_never_beside_a_batch_and_does_not_unlock_reservations(): void
    {
        $this->importProfiles();
        $sync = app(FidelioSyncService::class);
        $completion = app(FidelioCompletion::class);
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['status' => 'active', 'floor_id' => null]);   // profil aktarımı sürüyor
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'reservations')->update(['status' => 'stopped', 'floor_id' => null]);
        $this->source->identities = [self::kbs('3001', '10000000146', '2024-05-01')];
        $this->assertSame('profiles', $sync->blockedBy($this->property, 'reservations'));

        $completion->control($this->property, 'start');
        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $this->assertTrue($lock->get());
        $this->assertNull($completion->runBatch($this->property), 'aktarım partisi sürerken çalışmaz');
        $lock->release();
        $during = 'okunmadı';   // tamamlama partisi okurken başlayan aktarım partisi kilidi alamaz
        $this->source->onIds = function () use (&$during, $sync) {
            $this->source->onIds = null;
            $during = $sync->runBatch($this->property, 'profiles');
        };
        $this->assertSame(3, $completion->runBatch($this->property)['processed']);
        $this->assertNull($during);
        $completion->runBatch($this->property);   // aşama değişir
        $s = $completion->runBatch($this->property);
        $this->assertSame(['running', 'reservations', true], [$s['status'], $s['phase'], $s['waiting']], 'profil aşaması bitti, rezervasyon aktarımını bekler');
        $this->assertSame('FATMA', DB::table('pms_profiles')->where('id', $this->profileId('3001'))->value('mother_name'));

        $this->assertSame('profiles', $sync->blockedBy($this->property, 'reservations'), 'tamamlamanın ilerlemesi rezervasyonu açmaz');
        $this->assertSame('active', DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->value('status'));
    }

    /**
     * Yavaş view (gerçek beklemeden, saatle; kaynak 100 kimlikte bir sorgu, sorgu başına 60 sn): bütçeyi (450 sn) aşan partiden sonra
     * aşamanın partisi orantılı küçülür (100 kimlikten aşağı değil), kayıtlı parti değişmez, profil atlanmaz. Yarıda kalan partiden sonra yarıya.
     */
    public function test_slow_views_shrink_the_completion_batch_inside_the_budget_and_keep_the_saved_batch(): void
    {
        $this->source = new FakeFidelioSource(array_map(fn ($i) => self::profile((string) (5000 + $i), 'AD'.$i, 'SOYAD'), range(1, 450)));
        $this->app->instance(FidelioSource::class, $this->source);
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['batch_size' => 500, 'start_batch' => 500, 'max_batch' => 500, 'adaptive' => false]);
        $sync->runBatch($this->property, 'profiles');
        $this->assertSame(450, DB::table('pms_profiles')->where('property_id', $this->property)->where('legacy_system', 'fidelio')->count());

        $now = 0.0;
        FidelioSyncService::$clock = function () use (&$now) {
            return $now;
        };
        $this->source->onIds = function () use (&$now) {
            $now += (int) ceil(end($this->source->byIds)[1] / 100) * 60_000;
        };
        try {
            $completion = app(FidelioCompletion::class);
            $completion->control($this->property, 'start', null, 300);
            $s = $completion->runBatch($this->property);   // 300 profil: 3 view × 3 sorgu × 60 sn = 540 sn
            $this->assertSame([300, 0, 300, 250], [$s['last_rows'], $s['failures'], $s['batch'], $s['cap']['profiles']], (string) $s['last_error']);
            $s = $completion->runBatch($this->property);   // kalan 150 (250'lik sınırla)
            $this->assertSame([150, 450, 'profiles', 300], [$s['last_rows'], $s['processed'], $s['phase'], $s['batch']]);

            // Yarıda kalan parti (kesin sınır): sonraki parti yarıya
            $state = $completion->state($this->property);
            DB::table('pms_settings')->where('key', FidelioCompletion::KEY)->update(['value' => json_encode(['in_flight' => now()->toDateTimeString(),
                'phase' => 'profiles', 'last_id' => 0, 'cap' => []] + $state)]);
            $this->source->byIds = [];
            $s = $completion->runBatch($this->property);
            $this->assertSame(150, $s['cap']['profiles']);
            $this->assertSame(150, $s['last_rows']);
            $this->assertSame([150, 150, 150], array_column($this->source->byIds, 1));
        } finally {
            FidelioSyncService::$clock = null;
        }
    }

    /**
     * Geçiş provası bulgusu (docs/28 §28.7 adım 8, paralel dönem): tamamlama bittikten sonra gelen rezervasyonlar (eksik kod açılıp
     * *Yeniden başlat*, canlı eşitleme) ve profiller işlenmez; kart "Bitti · 137 / 145" diyordu. Artık kaç kaydın sonradan geldiği ve ne
     * zaman işleneceği yazar; *Başlat* ile işlenir.
     */
    public function test_finished_completion_says_how_many_records_arrived_after_it(): void
    {
        $this->importProfiles();
        $completion = app(FidelioCompletion::class);
        $completion->control($this->property, 'start');
        for ($i = 0; $i < 20 && $completion->state($this->property)['status'] !== 'done'; $i++) {
            $completion->runBatch($this->property);
        }
        $this->assertSame('done', $completion->state($this->property)['status']);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-completion-behind', false);

        // Sonradan: bir profil (Yenileri al) ve bir rezervasyon (Yeniden başlat / canlı eşitleme)
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [self::profile('3004', 'OZ', 'CAN')], 'test');
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->value('id');
        $res = $this->reservation($type, $this->rateCode('BAR'), '2026-12-10', 2);
        DB::table('pms_reservations')->where('id', $res)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9001']);
        $page = $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()
            ->assertSee('data-completion-behind="1/1"', false)
            ->assertSee(__('pms.fidelio_completion.behind', ['profiles' => 1, 'reservations' => 1]));
        $this->assertStringContainsString('data-completion="done"', $page->getContent());
    }
}
