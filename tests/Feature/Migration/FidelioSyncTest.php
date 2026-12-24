<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NotedException;
use App\Domain\Migration\Sync\Connection\BridgeException;
use App\Domain\Migration\Sync\FidelioBalancesGate;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Migration\Sync\OdbcFidelioSource;
use App\Domain\Profiles\Services\ProfileStatistics;
use App\Http\Controllers\Setup\FidelioSyncController;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\SafeError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Tests\Feature\Domain\DomainTestCase;

/** Ayarlar → Fidelio aktarımı: varlık başına yeniden eskiye parti aktarımı (docs/06-fidelio-gecis.md §6.6). Veriler uydurmadır. */
class FidelioSyncTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private FidelioSyncService $sync;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new FakeFidelioSource([
            self::profile('1001', 'DEMIR', 'ALI', '2024-01-03 10:00:00'),
            self::profile('1002', 'KAYA', 'AYSE', '2024-01-15 23:59:00'),
            self::profile('1003', 'ACME TUR', null, '2024-01-16 00:00:00', 2),
            self::profile('1004', 'SMITH', 'JOHN', '2024-02-29 12:00:00', 4, 'GB', 'MERGED'),
            self::profile('1005', 'MULLER', 'HANS', null, 4, 'DE'),
            self::profile('1006', 'OZ', 'CAN', '2024-01-15 23:59:00'),   // 1002 ile aynı an: kimlik sırası belirler
        ]);
        $this->app->instance(FidelioSource::class, $this->source);
        $this->sync = app(FidelioSyncService::class);
    }

    private static function profile(string $id, string $name1, ?string $name2, ?string $created, int $category = 4, string $nation = 'TR', ?string $merged = null): array
    {
        return ['PROFILE_ID' => $id, 'NAME1' => $name1, 'NAME2' => $name2, 'PROFILE_INTERNALCATEGORY' => (string) $category, 'CREATIONDATE' => $created,
            'NATION' => $nation, 'COUNTRY' => $nation, 'EMAIL' => strtolower($name1).'@example.test', 'ACTIVE_STATUS' => '1',
            'MERGEDTO_PROFILE_ID' => $merged === 'MERGED' ? '1001' : null];
    }

    /** Deneme için ekrandaki alt sınırın altında, sabit (uyarlamasız) parti */
    private function batchSize(string $entity, int $size, array $extra = []): void
    {
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)
            ->update(['batch_size' => $size, 'start_batch' => $size, 'adaptive' => false] + $extra);
    }

    /** @return list<array<string, mixed>> $n profil, en yenisi en büyük kimlikte */
    private static function many(int $n): array
    {
        $base = CarbonImmutable::parse('2020-01-01 08:00:00');

        return array_map(fn ($i) => self::profile((string) (5000 + $i), 'GUEST'.$i, 'TEST', $base->addHours($i)->toDateTimeString()), range(1, $n));
    }

    private function cursor(string $entity): object
    {
        return $this->sync->cursor($this->property, $entity);
    }

    /** @return list<string> */
    private function legacyIds(): array
    {
        return DB::table('pms_profiles')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->pluck('legacy_id')->all();
    }

    private function runUntilDone(string $entity): void
    {
        for ($i = 0; $i < 20 && $this->cursor($entity)->status !== 'done'; $i++) {
            $c = $this->sync->runBatch($this->property, $entity);
            $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
        }
        $this->assertSame('done', $this->cursor($entity)->status);
    }

    /** Aktarım mantığı testleri imleci doğrudan açar: sıra koşulu (profil bitmiş olmalı) ayrı test edilir. */
    private function activate(string $entity): void
    {
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)->update(['status' => 'active']);
    }

    /** Uyarlama davranışı testleri genel varsayılanlarla (100'den, üst sınır 2000, pencere 200); profilin otel varsayılanı ayrı test edilir. */
    private function genericProfileCursor(): void
    {
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['start_batch' => 100, 'batch_size' => 100, 'max_batch' => 2000, 'min_every_minutes' => 2, 'span' => 200]);
    }

    public function test_profiles_highest_id_first_in_id_windows_exactly_n_per_batch(): void
    {
        $this->genericProfileCursor();
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $before = $this->legacyIds();
            $c = $this->sync->runBatch($this->property, 'profiles');
            $seen[] = [(int) $c->last_rows, $c->phase, $c->last_id, (int) $c->span, $c->status, array_values(array_diff($this->legacyIds(), $before))];
        }
        $this->assertSame([
            [2, 'id', '1005', 50, 'active', ['1005', '1006']],             // en büyük kimlik 1006 bir kez okundu; pencere [807, 1007) dolu: sıklığa iner
            [2, 'id', '1003', 50, 'active', ['1001', '1003', '1004']],     // 1004'ün birleştirme hedefi 1001 kimlikle getirildi
            [2, 'id', '1001', 50, 'active', ['1002']],
            [0, 'id', '951', 100, 'active', []],                           // boş pencere: altına geçilir, pencere genişler
        ], $seen);
        $this->assertSame('1006', $this->cursor('profiles')->start_id);
        $this->assertSame([['strategy' => 'id', 'upper' => '1007', 'span' => 200, 'floor' => null, 'null_dates' => false, 'stop_at' => null]], array_slice($this->source->windows, 0, 1));
        $this->runUntilDone('profiles');
        $c = $this->cursor('profiles');
        $this->assertSame([6, 5, 1, '1'], [(int) $c->processed, (int) $c->created, (int) $c->updated, $c->last_id]);
        $this->assertSame('travel_agent', DB::table('pms_profiles')->where('legacy_id', '1003')->value('type'));
        $this->assertSame('2024-01-03 10:00:00', (string) DB::table('pms_profiles')->where('legacy_id', '1001')->value('created_at'));
        $this->assertSame(DB::table('pms_profiles')->where('legacy_id', '1001')->value('id'), DB::table('pms_profiles')->where('legacy_id', '1004')->value('merged_into_id'));
        $this->assertSame('2024-01-03', FidelioSyncService::progress($c)['oldest']);
        $this->assertGreaterThan(0, (int) $c->windows);

        // En yeniden yeniden: sayaçlar sıfırlanır, kayıtlar güncellenir, çift kayıt olmaz
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->assertSame(['active', 'id', null, 0], [$this->cursor('profiles')->status, $this->cursor('profiles')->phase, $this->cursor('profiles')->last_id, (int) $this->cursor('profiles')->processed]);
        $this->runUntilDone('profiles');
        $c = $this->cursor('profiles');
        $this->assertSame([6, 0, 6], [(int) $c->processed, (int) $c->created, (int) $c->updated]);
        $this->assertSame(6, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());

        // Yenileri al: başlangıçtan sonra Fidelio'da açılan profiller (önceki başlangıcın üstü)
        $this->source = new FakeFidelioSource(array_merge($this->source->windows ? [] : [], [self::profile('1007', 'YENI', 'GELEN', '2024-03-05 09:00:00'), self::profile('1006', 'OZ', 'CAN', '2024-01-15 23:59:00')]));
        $this->app->instance(FidelioSource::class, $this->source);
        $this->sync->control($this->property, 'profiles', 'catchup');
        $this->assertSame(['active', '1006', null], [$this->cursor('profiles')->status, $this->cursor('profiles')->floor_id, $this->cursor('profiles')->start_id]);
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([1, 'done', '1007'], [(int) $c->last_rows, $c->status, $c->start_id]);   // yalnız 1007; pencere tabanda biter
        $this->assertSame(1, DB::table('pms_profiles')->where('legacy_id', '1007')->count());
        $this->assertSame([['1008', '1006']], array_map(fn ($w) => [$w['upper'], $w['floor']], $this->source->windows));   // tek pencere: [1007, 1008)
    }

    public function test_profile_details_links_cards_and_stay_history_by_batch_ids(): void
    {
        $this->source->lateProfiles = [self::profile('3001', 'OZ', 'ELA', '2010-01-01 10:00:00')];
        $this->source->links = [
            ['PROFILE_ID' => 1006, 'LINKED_PROFILE_ID' => 1001, 'LINK_TYPE' => 'SPOUSE'],
            ['PROFILE_ID' => 1006, 'LINKED_PROFILE_ID' => 3001, 'LINK_TYPE' => 'CHILD'],      // bağlı profil daha eski: kimlikle getirilir
            ['PROFILE_ID' => 1005, 'LINKED_PROFILE_ID' => 1003, 'LINK_TYPE' => 'EMPLOYEE'],   // 1003 acenta: firma bağı kalır
            ['PROFILE_ID' => 1002, 'LINKED_PROFILE_ID' => 1001, 'LINK_TYPE' => 'PERSON'],     // tanınmayan → aile (Varsayılan (Suite8))
        ];
        $this->source->cards = [
            ['PROFILE_ID' => 1006, 'CARDROLE' => 4, 'SHORTDESC' => 'GLD', 'LONGDESC' => 'Gold', 'CARDVALUE' => 'ab 123'],
            ['PROFILE_ID' => 1003, 'CARDROLE' => 2, 'SHORTDESC' => 'IAT', 'LONGDESC' => 'IATA', 'CARDVALUE' => '12345678'],
            ['PROFILE_ID' => 1005, 'CARDROLE' => 4, 'SHORTDESC' => 'GLD', 'LONGDESC' => 'Gold', 'CARDVALUE' => 'AB123'],   // başka profilde
        ];
        $this->source->stats = ['1006' => ['STAYS' => 3, 'NIGHTS' => 7, 'FIRST_STAY' => '2019-05-01', 'LAST_STAY' => '2023-08-10', 'ROOM_REVENUE' => '10000', 'OTHER_REVENUE' => '2500.5']];
        $this->batchSize('profiles', 2);
        $c = $this->sync->runBatch($this->property, 'profiles');   // 1006, 1005
        $d = json_decode($c->details, true);
        $this->assertSame([3, 3, 1, 1], [$d['links_added'] ?? 0, $d['link_profiles_fetched'] ?? 0, $d['cards_added'] ?? 0, $d['stats_profiles'] ?? 0]);
        $this->assertSame([['identities', 2], ['links', 2], ['profiles', 3], ['cards', 2]], $this->source->byIds);   // partinin kimlikleri + eksik bağlı profiller (1001, 3001, 1003)
        $this->runUntilDone('profiles');

        $pid = fn (string $legacy) => (int) DB::table('pms_profiles')->where('legacy_id', $legacy)->value('id');
        $legacy = DB::table('pms_profiles')->pluck('legacy_id', 'id')->map(fn ($v) => (int) $v)->all();
        $rel = DB::table('pms_profile_relations')->get()->map(fn ($r) => [$legacy[$r->profile_id], $legacy[$r->related_profile_id], $r->relation])->all();
        $this->assertEqualsCanonicalizing([[1006, 1001, 'spouse'], [1006, 3001, 'child'], [1005, 1003, 'employee_of'], [1002, 1001, 'family']], $rel);
        $this->assertSame([['GLD', 'AB123', 1006], ['IAT', '12345678', 1003]], DB::table('pms_profile_memberships as m')->join('pms_membership_types as t', 't.id', '=', 'm.membership_type_id')
            ->orderBy('m.id')->get(['t.code', 'm.number', 'm.profile_id'])->map(fn ($r) => [$r->code, $r->number, (int) DB::table('pms_profiles')->where('id', $r->profile_id)->value('legacy_id')])->all());
        $this->assertSame(['iata', '12345678'], [DB::table('pms_membership_types')->where('code', 'IAT')->value('role'), DB::table('pms_profiles')->where('id', $pid('1003'))->value('iata_code')]);
        $stats = ProfileStatistics::for($pid('1006'));
        $this->assertSame([3, 7, 10000.0, 12500.5, '2019-05-01', '2023-08-10'], [$stats['stays'], $stats['nights'], $stats['room_revenue'], $stats['total_revenue'], $stats['first_stay'], $stats['last_stay']]);
        $this->assertNotEmpty($this->source->statsReads);
        $this->assertSame(1, count(array_unique($this->source->statsReads)));   // kesim günü istek başına bir kez

        // Yeniden aktarım: çift bağ / kart / istatistik yok
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->runUntilDone('profiles');
        $this->assertSame([4, 2, 1], [DB::table('pms_profile_relations')->count(), DB::table('pms_profile_memberships')->count(), DB::table('pms_profile_stats')->count()]);
        $this->assertSame(['links' => 4, 'cards' => 2, 'documents' => DB::table('pms_profile_identities')->count(), 'stats' => 1],
            FidelioSyncController::detailCounts($this->property));

        // Bir parça okunamazsa parti durmaz, nota düşer
        $this->source->cards = [['PROFILE_ID' => 1006, 'CARDROLE' => 4, 'CARDVALUE' => 'X']];
        $this->source->failCards = true;
        $this->sync->control($this->property, 'profiles', 'restart');
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame(0, (int) $c->failures_in_row);
        $this->assertArrayHasKey('cards_error', json_decode($c->details, true));
    }

    public function test_id_window_narrows_when_slow_and_widens_over_gaps(): void
    {
        $this->batchSize('profiles', 2);
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['span' => 400, 'target_seconds' => 0]);   // her pencere "yavaş"
        $this->source->sleepMs = 5;
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([2, 50, '1005'], [(int) $c->last_rows, (int) $c->span, $c->last_id]);   // yavaş ve dolu: yarıya ve sıklığa (en az 50)
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([50, '1003'], [(int) $c->span, $c->last_id]);
        $this->assertNotNull($c->last_window_ms);
        $this->assertSame(2, (int) $c->windows);
        $this->source->sleepMs = 0;
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['target_seconds' => 20, 'last_id' => '500000', 'span' => 50]);
        $spans = [];
        for ($i = 0; $i < 4; $i++) {   // boşluk: pencere ikiye katlanır (üst sınır MAX_SPAN)
            $spans[] = (int) $this->sync->runBatch($this->property, 'profiles')->span;
        }
        $this->assertSame([100, 200, 400, 800], $spans);
        foreach ($this->source->windows as $w) {
            $this->assertLessThanOrEqual(FidelioSyncService::MAX_SPAN, $w['span']);
        }
    }

    public function test_date_window_walks_backward_with_ties_then_undated_by_id(): void
    {
        $this->sync->configure($this->property, 'profiles', ['strategy' => 'date', 'start_date' => '2024-03-01', 'window_days' => 30, 'stop_at' => '2023-12-01']);
        $this->batchSize('profiles', 2);
        $this->assertSame('dated', $this->cursor('profiles')->phase);
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $c = $this->sync->runBatch($this->property, 'profiles');
            $seen[] = [(int) $c->last_rows, $c->phase, $c->last_key, $c->last_id, substr((string) $c->window_to, 0, 10), (int) $c->window_days];
        }
        $this->assertSame([
            [1, 'dated', '2024-02-29 12:00:00', null, '2024-01-31', 30],                    // [31.01, 01.03): 1004; pencere bitti
            [2, 'dated', '2024-01-15 23:59:00', '1006', '2024-01-31', 30],                  // 1003, sonra aynı anda büyük kimlik 1006 (dolu; görülen sıklık ×2 = 32 ≥ 30)
            [2, 'dated', '2024-01-03 10:00:00', '1001', '2024-01-31', 30],                  // 1002, 1001 (pencere içinde keyset)
            [0, 'dated', '2024-01-01 00:00:00', null, '2024-01-01', 60],                    // boş pencere: geriye geçer, pencere genişler
        ], $seen);
        for ($i = 0; $i < 6 && $c->phase === 'dated'; $i++) {   // boş pencereler 01.12.2023'e (durma tarihi) dek, sınıra değince → tarihsizler
            $c = $this->sync->runBatch($this->property, 'profiles');
        }
        $this->assertSame(['undated', '2023-12-01'], [$c->phase, substr((string) $c->window_to, 0, 10)]);
        foreach ($this->source->windows as $w) {   // pencere hep sınırlı
            $this->assertTrue($w['strategy'] === 'id' || ($w['from'] >= '2023-12-01' && $w['to'] > $w['from']));
        }
        $this->runUntilDone('profiles');
        $this->assertSame(['1001', '1002', '1003', '1004', '1005', '1006'], $this->legacyIds());   // 1005 tarihsiz: kimlik penceresiyle
        $this->assertTrue((bool) end($this->source->windows)['null_dates']);
    }

    public function test_stop_at_date_and_profile_edited_in_rs_pms_is_kept(): void
    {
        $this->sync->configure($this->property, 'profiles', ['stop_at' => '2024-01-10']);
        $this->runUntilDone('profiles');
        $c = $this->cursor('profiles');
        $this->assertSame([5, '2024-01-15 23:59:00'], [(int) $c->processed, $c->last_key]);   // 1001 (03.01) süzüldü; tarihsiz 1005 aktarıldı
        $this->assertSame(0, DB::table('pms_audit_logs')->where('auditable_type', 'profile')->count());

        // Personel RS PMS'te düzenledi: yeniden aktarım üzerine yazmaz
        $user = User::create(['username' => 'FO1', 'name' => 'Ön büro', 'email' => 'fo1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $this->actingAs($user);
        $id = (int) DB::table('pms_profiles')->where('legacy_id', '1003')->value('id');
        DB::table('pms_profiles')->where('id', $id)->update(['display_name' => 'ACME TRAVEL']);
        Audit::record('profile', $id, 'updated', ['display_name' => 'ACME TUR'], ['display_name' => 'ACME TRAVEL'], null, $this->property);
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->runUntilDone('profiles');
        $this->assertSame('ACME TRAVEL', DB::table('pms_profiles')->where('id', $id)->value('display_name'));
        $this->assertSame(1, (int) $this->cursor('profiles')->skipped);
    }

    /**
     * 1. yayından (bdf18bdb) yükseltme: o sürüm aktarımın izini kaynak "manual", kullanıcısız yazar (zamanlayıcı / ayrı süreç). Bu iz profili
     * "RS PMS'te elle değişmiş" yapmaz, Fidelio güncellemesi engellenmez; yalnız kullanıcılı iz (personel) korur.
     */
    public function test_userless_manual_traces_from_the_first_release_do_not_block_profile_updates(): void
    {
        $this->runUntilDone('profiles');
        $id = (int) DB::table('pms_profiles')->where('legacy_id', '1003')->value('id');
        DB::table('pms_profiles')->where('id', $id)->update(['display_name' => 'ESKI AD']);
        foreach (['manual', null] as $source) {
            foreach (['updated', 'merged', 'negotiated_rate_added'] as $action) {
                DB::table('pms_audit_logs')->insert(['property_id' => $this->property, 'user_id' => null, 'auditable_type' => 'profile', 'auditable_id' => $id,
                    'action' => $action, 'source' => $source, 'new_values' => json_encode(['display_name' => 'ESKI AD']), 'created_at' => now()]);
            }
        }
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->runUntilDone('profiles');
        $this->assertSame(['ACME TUR', 0], [DB::table('pms_profiles')->where('id', $id)->value('display_name'), (int) $this->cursor('profiles')->skipped]);
    }

    public function test_scheduler_waits_for_interval_window_and_lock(): void
    {
        $this->sync->save($this->property, ['auto' => true, 'every_minutes' => 10], null);
        $this->batchSize('profiles', 2);
        $this->assertNull($this->sync->runDue($this->property));   // durdurulmuş varlık çalışmaz
        $this->sync->control($this->property, 'profiles', 'start');
        $this->assertSame(2, (int) $this->sync->runDue($this->property)->last_rows);
        $this->assertNull($this->sync->runDue($this->property));   // aralık dolmadı
        $this->travel(11)->minutes();
        $this->assertSame(2, (int) $this->sync->runDue($this->property)->batches);

        // Sessiz pencere dışında beklenir
        $this->travel(11)->minutes();
        $this->sync->configure($this->property, 'profiles', ['quiet_from' => now()->addHours(2)->format('H:i'), 'quiet_to' => now()->addHours(3)->format('H:i')]);
        $this->assertNull($this->sync->runDue($this->property));
        $this->sync->configure($this->property, 'profiles', ['quiet_from' => now()->subHour()->format('H:i'), 'quiet_to' => now()->addHour()->format('H:i')]);

        // Başka parti sürerken (kilit) hiçbir şey yapılmaz
        $lock = Cache::lock('fidelio-sync:'.$this->property, 60);
        $this->assertTrue($lock->get());
        $this->assertNull($this->sync->runDue($this->property));
        $this->assertNull($this->sync->runBatch($this->property, 'profiles'));
        $lock->release();
        $this->assertSame(3, (int) $this->sync->runDue($this->property)->batches);

        // Otomatik kapalıyken zamanlayıcı çalışmaz
        $this->travel(11)->minutes();
        $this->sync->save($this->property, ['auto' => false], null);
        $this->assertNull($this->sync->runDue($this->property));
        $this->assertSame(10, (int) $this->cursor('reservations')->every_minutes);   // aralık bütün varlıklara
    }

    public function test_adaptive_batch_doubles_up_to_max_then_shortens_interval(): void
    {
        $this->source = new FakeFidelioSource(self::many(440));
        $this->app->instance(FidelioSource::class, $this->source);
        $this->genericProfileCursor();
        $this->sync->configure($this->property, 'profiles', ['max_batch' => 120]);
        $c = $this->cursor('profiles');
        $this->assertSame([100, 100, 10, 20, 120, 20, 60, true], [(int) $c->batch_size, (int) $c->start_batch, (int) $c->step, (int) $c->min_batch, (int) $c->max_batch,
            (int) $c->target_seconds, (int) $c->slow_seconds, (bool) $c->adaptive]);   // Varsayılan (Suite8): 100'den başlar, 10'ar artar
        $seen = [];
        foreach (range(1, 4) as $i) {
            $c = $this->sync->runBatch($this->property, 'profiles');
            $seen[] = [(int) $c->last_rows, (int) $c->batch_size, $c->trend];
        }
        // Okuma hedefin yarısından kısa: ikiye katlanır, üst sınırda durur (adım kuralı: FidelioReviewFixesTest); son parti eksik
        $this->assertSame([[100, 120, 'up'], [120, 120, 'same'], [120, 120, 'same'], [100, 120, 'same']], $seen);
        $this->assertStringContainsString('100 → 120', (string) MigrationNote::render($this->cursor('profiles')->last_note));

        // Üst sınırda art arda üç hızlı dolu parti: aralık bir dakika kısalır (en kısa aralığa dek)
        $this->sync->configure($this->property, 'profiles', ['min_batch' => 5, 'max_batch' => 5, 'start_batch' => 5, 'every_minutes' => 3, 'min_every_minutes' => 2]);
        $this->sync->control($this->property, 'profiles', 'restart');
        $every = [];
        foreach (range(1, 4) as $i) {
            $every[] = (int) $this->sync->runBatch($this->property, 'profiles')->every_minutes;
        }
        $this->assertSame([3, 3, 2, 2], $every);
        $this->assertStringContainsString('3 → 2', (string) MigrationNote::render($this->cursor('profiles')->last_note));
    }

    public function test_adaptive_batch_shrinks_on_slow_batches_and_errors_never_below_min(): void
    {
        $this->source->sleepMs = 2;
        $this->genericProfileCursor();
        $set = fn (array $v) => DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update($v);
        $set(['target_seconds' => 0]);   // hedef aşıldı: ×0,75
        $this->assertSame([75, 'down'], [(int) ($c = $this->sync->runBatch($this->property, 'profiles'))->batch_size, $c->trend]);
        $this->assertStringContainsString('100 → 75', (string) MigrationNote::render($c->last_note));
        $this->sync->control($this->property, 'profiles', 'restart');   // başlangıca (100) döner
        $set(['slow_seconds' => 0]);     // yavaş parti sınırı: yarıya
        $this->assertSame(50, (int) $this->sync->runBatch($this->property, 'profiles')->batch_size);
        $set(['target_seconds' => 20, 'slow_seconds' => 60, 'min_batch' => 30]);
        $this->source->failAfter = 0;    // hata: ilkinde aynı büyüklükle yeniden, tekrarında yarıya; alt sınırın altına inmez
        $this->assertSame([50, 1], [(int) ($c = $this->sync->runBatch($this->property, 'profiles'))->batch_size, (int) $c->failures_in_row]);
        $this->assertSame([30, 2], [(int) ($c = $this->sync->runBatch($this->property, 'profiles'))->batch_size, (int) $c->failures_in_row]);
    }

    public function test_no_growth_on_partial_batch_and_fixed_size_when_adaptive_is_off(): void
    {
        $this->genericProfileCursor();
        $c = $this->sync->runBatch($this->property, 'profiles');   // 6 profil < 100: pencere bitti, büyümez
        $this->assertSame([6, 100, 'same'], [(int) $c->last_rows, (int) $c->batch_size, $c->trend]);

        $this->source = new FakeFidelioSource(self::many(250));
        $this->app->instance(FidelioSource::class, $this->source);
        $this->sync->configure($this->property, 'profiles', ['adaptive' => false, 'start_id' => null]);   // başlangıç yeniden okunur
        $this->sync->control($this->property, 'profiles', 'restart');
        $sizes = [];
        foreach (range(1, 2) as $i) {
            $c = $this->sync->runBatch($this->property, 'profiles');
            $sizes[] = [(int) $c->last_rows, (int) $c->batch_size];
        }
        $this->assertSame([[100, 100], [100, 100]], $sizes);

        // Uyarlama kapalı: yavaş parti sınırını aşan başarılı parti küçülmez (canlıda 500 → 62 olmuştu); hata tekrarında yine yarıya
        $this->source->sleepMs = 2;
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['slow_seconds' => 0, 'target_seconds' => 0]);
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([100, 'same', 0], [(int) $c->batch_size, $c->trend, (int) $c->failures_in_row]);
        $this->assertStringNotContainsString('→', (string) MigrationNote::render($c->last_note));
        $this->source->failAfter = 0;
        $this->assertSame([100, 1], [(int) ($c = $this->sync->runBatch($this->property, 'profiles'))->batch_size, (int) $c->failures_in_row]);
        $this->assertSame([50, 2], [(int) ($c = $this->sync->runBatch($this->property, 'profiles'))->batch_size, (int) $c->failures_in_row]);
    }

    public function test_three_failures_in_a_row_pause_until_retry(): void
    {
        $this->sync->save($this->property, ['auto' => true, 'every_minutes' => 1], null);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->source->failAfter = 1;   // ilk satırdan sonra bağlantı kopar
        $states = [];
        for ($i = 1; $i <= 4; $i++) {
            $this->travel(2)->minutes();
            $c = $this->sync->runDue($this->property);
            $states[] = $c ? [$c->status, (int) $c->failures_in_row] : null;
        }
        $this->assertSame([['active', 1], ['active', 2], ['paused', 3], null], $states);
        $c = $this->cursor('profiles');
        $this->assertSame([0, null, 0], [DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(), $c->last_key, (int) $c->processed]);   // hiçbir şey yazılmadı
        $this->assertStringContainsString('bağlantı koptu', (string) $c->last_error);

        $this->source->failAfter = null;
        $this->sync->control($this->property, 'profiles', 'resume');
        $this->assertSame(['active', 0, null], [$this->cursor('profiles')->status, (int) $this->cursor('profiles')->failures_in_row, $this->cursor('profiles')->last_error]);
        $this->travel(2)->minutes();
        $this->assertSame([2, '1005'], [(int) $this->sync->runDue($this->property)->last_rows, $this->cursor('profiles')->last_id]);
    }

    /** Demo: iş günü 2026-12-01 civarı; satırlar Fidelio RESERVATIONINFO biçiminde (gece başına bir satır). */
    private function reservationRows(): void
    {
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->orderBy('id')->first();
        $code = fn (string $t) => (string) DB::table($t)->where('property_id', $this->property)->orderBy('id')->value('code');
        $room = (string) DB::table('pms_rooms')->where('room_type_id', $type->id)->whereNull('current_reservation_id')->orderBy('id')->value('number');
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $r = fn ($id, $night, $arr, $dep, $calc, $extra = []) => array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => $id * 100 + (int) substr($night, -2),
            'DETAIL_DATE' => $night, 'ARRIVALDATE' => $arr, 'DEPARTUREDATE' => $dep, 'ROOMNUMBER' => '', 'ROOMTYPE' => $type->code, 'RATEROOMTYPE' => $type->code,
            'NOOFROOMS' => 1, 'NOOFADULTS' => 2, 'CHILDREN' => 0, 'RATECODE' => $code('pms_rate_codes'), 'MARKETCODE' => $code('pms_market_segments'),
            'SOURCECODE' => $code('pms_source_codes'), 'CURRENCY' => 'TRY', 'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1002, 'AGENTNAME_ID' => 1003,
            'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => $calc], $extra);
        $d = fn (int $days) => $bd->addDays($days)->toDateString();
        $this->source->reservations = [
            // içeride: geliş planın başından önce (uzun konaklama)
            $r(9002, $d(-40), $d(-40), $d(2), 3, ['ROOMNUMBER' => $room, 'AGENTNAME_ID' => '']),
            $r(9002, $d(0), $d(-40), $d(2), 3, ['ROOMNUMBER' => $room, 'AGENTNAME_ID' => '']),
            $r(9002, $d(1), $d(-40), $d(2), 3, ['ROOMNUMBER' => $room, 'AGENTNAME_ID' => '']),
            // gelecek: profili profil diliminden sonra açılmış
            $r(9001, $d(9), $d(9), $d(11), 0, ['PROFILE_ID' => 2001]),
            $r(9001, $d(10), $d(9), $d(11), 0, ['PROFILE_ID' => 2001]),
            // çıkmış: aktarılmaz
            $r(9003, $d(-20), $d(-20), $d(-19), 6),
        ];
        $this->source->lateProfiles = [self::profile('2001', 'YENI', 'MISAFIR', $d(-2).' 09:00:00'), self::profile('2002', 'EK', 'KISI', $d(-1).' 09:00:00')];
        $this->source->guests = [['RESERVATION_ID' => 9002, 'MULTIGUEST_PROFILE_ID' => 1001], ['RESERVATION_ID' => 9002, 'MULTIGUEST_PROFILE_ID' => 2002],
            ['RESERVATION_ID' => 9002, 'MULTIGUEST_PROFILE_ID' => 1002]];
        $post = fn ($id, $cdt, $amount, $window = 77) => ['POSTING_ID' => $id, 'POSTING_RES_ID' => 9002, 'POSTING_WINDOW_ID' => $window, 'CDT' => $cdt,
            'POSTING_SUMUPAMOUNT' => $amount, 'POSTING_LEDGERSTATUS' => 0];
        $this->source->postings = [$post(1, 1, '4500'), $post(2, 5, '3000'), $post(3, 1, '250.50', 78)];
    }

    /**
     * Zamanlayıcı adil sıra: vadesi gelenlerden en uzun bekleyen çalışır; profil partisi aralığından uzun sürse de rezervasyon aç kalmaz.
     * Profil bir kez bitmiş, *Yenileri al* turu sürüyor: rezervasyon partisi, profili gelmemiş rezervasyonun profilini kimliğiyle
     * Fidelio'dan okur, sonraki profil partisi aynı profili ikinci kez açmaz. İlk profil turu bitmeden rezervasyon çalışmaz.
     */
    public function test_scheduler_runs_the_entity_waiting_longest_and_a_reservation_still_brings_its_missing_profile(): void
    {
        $this->reservationRows();
        $this->sync->save($this->property, ['auto' => true, 'every_minutes' => 5], null);
        $this->batchSize('profiles', 2);
        $this->batchSize('reservations', 10);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->activate('reservations');
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['floor_id' => 0]);   // *Yenileri al* turu

        $first = $this->sync->runDue($this->property);   // ikisi de hiç çalışmadı: eşit bekleme, ENTITIES sırası
        $this->assertSame('profiles', $first->entity);
        $this->assertSame(0, DB::table('pms_profiles')->where('legacy_id', '1002')->count(), 'profil dilimi 1002\'ye gelmedi');
        // Profil partisi aralıktan uzun sürdü (6 dk > 5 dk): eski sırada her dakika yine profil vadeliydi
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['last_duration_ms' => 6 * 60_000]);
        $this->travel(1)->minutes();
        $res = $this->sync->runDue($this->property);
        $this->assertSame('reservations', $res->entity, 'en uzun bekleyen rezervasyon');
        $this->assertSame(0, (int) $res->failures_in_row, (string) $res->last_error);
        $this->assertGreaterThan(0, (int) (json_decode((string) $res->details, true)['profiles_fetched'] ?? 0), 'eksik profil kimliğiyle getirildi');
        $guest = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->where('legacy_id', '9002')->value('profile_id');
        $this->assertSame((int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id'), (int) $guest);

        $this->travel(1)->minutes();
        $this->assertSame('profiles', $this->sync->runDue($this->property)->entity, 'rezervasyonun aralığı dolmadı: sıra profilde');
        $this->runUntilDone('profiles');
        $this->assertSame(1, DB::table('pms_profiles')->where('legacy_id', '1002')->count(), 'profil ikinci kez açılmaz');
    }

    public function test_reservations_in_house_first_then_newest_arrival_with_guests_and_late_profiles(): void
    {
        $this->reservationRows();
        $this->runUntilDone('profiles');
        $this->batchSize('reservations', 2);
        $this->activate('reservations');

        $inHouse = $this->sync->runBatch($this->property, 'reservations');   // ilk parti: içerideki misafirler
        $this->assertSame(['id', 1, 1, null], [$inHouse->phase, (int) $inHouse->last_rows, (int) $inHouse->created, $inHouse->last_key]);
        $this->assertEquals(['guests' => 2, 'profiles_fetched' => 1, 'nights' => 3], array_intersect_key(json_decode($inHouse->details, true), array_flip(['guests', 'profiles_fetched', 'nights'])));

        $c = $this->sync->runBatch($this->property, 'reservations');   // kimlik penceresi [8804, 9004): 9003, 9002
        $this->assertSame([2, 'id', '9002', 'active', '9003'], [(int) $c->last_rows, $c->phase, $c->last_id, $c->status, $c->start_id]);
        $this->runUntilDone('reservations');                            // 9001, sonra boş pencereler
        $this->assertSame(4, (int) $this->cursor('reservations')->processed);

        $res = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->get(['legacy_id', 'status', 'profile_id', 'agent_profile_id']);
        $this->assertSame([['9001', 'confirmed'], ['9002', 'in_house']], $res->map(fn ($r) => [$r->legacy_id, $r->status])->all());
        $this->assertSame((int) DB::table('pms_profiles')->where('legacy_id', '2001')->value('id'), (int) $res[0]->profile_id);   // sonradan getirilen profil
        $this->assertSame((int) DB::table('pms_profiles')->where('legacy_id', '1003')->value('id'), (int) $res[0]->agent_profile_id);
        $this->assertSame(['1001', '2002'], DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')
            ->where('g.reservation_id', DB::table('pms_reservations')->where('legacy_id', '9002')->value('id'))->orderBy('p.legacy_id')->pluck('p.legacy_id')->all());
        $this->assertSame(0, DB::table('pms_reservations')->where('legacy_id', '9003')->count());   // çıkmış konaklama bu adımda aktarılmaz

        // Yeniden aktarım: güncellenir, çift kayıt / çift ek misafir yok
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
        $this->assertSame(2, DB::table('pms_reservations')->where('legacy_system', 'fidelio')->count());
        $this->assertSame(2, DB::table('pms_reservation_guests')->count());

        // Geçiş gecesi bakiyeleri: pencere başına devir; ikinci kez yazılmaz
        $r = $this->sync->balances($this->property);
        $this->assertSame([2, 2, 1750.5], [$r['windows'], $r['posted'], (float) $r['imported_balance']]);
        $this->sync->balances($this->property);
        $this->assertSame(2, DB::table('pms_postings')->where('source', 'import')->count());
        $this->assertSame(1750.5, (float) $this->sync->settings($this->property)['balances_result']['imported_balance']);
    }

    public function test_suite8_conventions_name3_identities_cancel_noshow_and_closed_day(): void
    {
        // Suite8: ad NAME3'te (NAME2 boş); TC kimlik ve uyruk PRO_GIYKIMBIL'de (en son geliş önce)
        $this->source = new FakeFidelioSource([
            ['PROFILE_ID' => '3001', 'NAME1' => 'YILMAZ', 'NAME2' => null, 'NAME3' => 'ZEYNEP', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-03-02 10:00:00', 'ACTIVE_STATUS' => '1'],
            ['PROFILE_ID' => '3002', 'NAME1' => 'BROWN', 'NAME2' => 'ANNA', 'NAME3' => 'MARIA', 'PROFILE_INTERNALCATEGORY' => '4', 'CREATIONDATE' => '2024-03-03 10:00:00', 'ACTIVE_STATUS' => '1'],
        ]);
        $this->source->identities = [
            ['PROFILE_ID' => '3001', 'TCKIMLIKNO' => '10000000146', 'UYRUGU' => 'T.C.', 'GELISTARIHI2' => '2024-05-01'],
            ['PROFILE_ID' => '3001', 'TCKIMLIKNO' => '99999999999', 'UYRUGU' => 'DE', 'GELISTARIHI2' => '2023-01-01'],   // eski kayıt: kullanılmaz
            ['PROFILE_ID' => '3002', 'TCKIMLIKNO' => 'P123', 'UYRUGU' => 'GB', 'GELISTARIHI2' => '2024-04-01'],
        ];
        $this->app->instance(FidelioSource::class, $this->source);
        $c = $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
        $this->assertSame(['tc_added' => 1, 'nationality_set' => 2], json_decode($c->details, true));
        $p = DB::table('pms_profiles')->whereIn('legacy_id', ['3001', '3002'])->orderBy('legacy_id')->get(['first_name', 'middle_name', 'nationality_code', 'id']);
        $this->assertSame([['ZEYNEP', null, 'TR'], ['ANNA', 'MARIA', 'GB']], $p->map(fn ($r) => [$r->first_name, $r->middle_name, $r->nationality_code])->all());
        $this->assertSame(['tc_id'], DB::table('pms_profile_identities')->where('profile_id', $p[0]->id)->pluck('document_type')->all());
        $this->assertSame(0, DB::table('pms_profile_identities')->where('profile_id', $p[1]->id)->count());

        // İptal (RESERVATIONSTATUS 3 / CANCEL metni) ve no-show metni; kesim Fidelio'nun son kapanan günü + 1
        $this->reservationRows();
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $this->source->closed = $bd->subDay()->toDateString();
        $row = fn ($id, $extra) => array_merge($this->source->reservations[3], ['RESERVATION_ID' => $id, 'DETAIL_ID' => $id * 100], $extra);
        $this->source->reservations[] = $row(9004, ['RESERVATIONSTATUS' => 3]);
        $this->source->reservations[] = $row(9005, ['CALCULATEDSTATUSTEXT' => 'No Show']);
        $this->source->reservations[] = $row(9006, ['CHTEXT' => 'Complimentary']);
        $skipped = $cutoffs = [];
        for ($i = 0; $i < 20 && $this->cursor('reservations')->status !== 'done'; $i++) {
            $c = $this->sync->runBatch($this->property, 'reservations');
            $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
            $details = json_decode((string) $c->details, true) ?: [];
            foreach ($details['skipped'] ?? [] as $why => $n) {
                $skipped[$why] = ($skipped[$why] ?? 0) + $n;
            }
            $cutoffs[] = $details['cutoff'] ?? null;
        }
        $this->assertSame(['cancelled' => 1, 'no_show' => 1], $skipped);
        $this->assertSame([$bd->toDateString()], array_values(array_unique($cutoffs)));
        $this->assertSame(0, DB::table('pms_reservations')->whereIn('legacy_id', ['9004', '9005'])->count());
        $comp = DB::table('pms_reservations')->where('legacy_id', '9006')->value('id');
        $this->assertTrue((bool) DB::table('pms_reservation_nights')->where('reservation_id', $comp)->value('is_complimentary'));
        $this->assertSame($bd->subDay()->toDateString(), $this->sync->settings($this->property)['fidelio_closed_date']);

        // Yazan (aktarım) ile okuyanlar aynı anahtarı kullanır: Geçiş Merkezi'nin eski PMS açık günü ve pms:health paralel dönem satırı
        $this->assertSame($bd->toDateString(), MigrationCenter::legacyOpenDay($this->property));
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        MigrationSettings::forget($this->property);
        Artisan::call('pms:health', ['--json' => true, '--min-free-gb' => 0.1]);
        $audit = collect(json_decode(Artisan::output(), true)['checks'])->firstWhere('check', 'Gece kapanışı (RCK)');
        $this->assertStringContainsString('Fidelio açık günü '.$bd->toDateString(), $audit['detail']);
    }

    public function test_settings_screen_saves_encrypted_password_settings_and_controls(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);

        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => 'deneme-sifre', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'balance_code' => '879'])
            ->assertRedirect(route('setup.fidelio-sync'));
        $stored = json_decode(DB::table('pms_settings')->where('key', FidelioSyncService::KEY)->value('value'), true);
        $this->assertNotSame('deneme-sifre', $stored['password']);
        $this->assertSame('deneme-sifre', Crypt::decryptString($stored['password']));
        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => '', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'balance_code' => '879']);
        $this->assertSame('deneme-sifre', $this->sync->settings($this->property)['password']);   // boş bırakılınca korunur

        // Bağlantı denemesi hafiftir: sayım yok; toplam yalnız *Toplamı say* ile
        $this->post(route('setup.fidelio-sync.test'))->assertSessionHas('status', __('pms.fidelio_sync.queued'));   // sıraya girer (ayrı süreç)
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $this->assertSame([1, 0, null], [$this->source->pings, $this->source->counts, $this->cursor('profiles')->estimated_total]);
        $this->assertStringStartsWith(__('pms.fidelio_sync.test_ok'), (string) MigrationNote::render(json_decode((string) DB::table('pms_fidelio_sync_requests')->where('kind', 'test')->value('result'), true)['message']));
        $this->get(route('setup.fidelio-sync'))->assertSee(__('pms.fidelio_sync.total_unknown'));
        $this->post(route('setup.fidelio-sync.control', ['profiles', 'estimate']))->assertSessionHas('status');
        $this->artisan('pms:fidelio-sync');
        $this->assertSame([1, 6], [$this->source->counts, (int) $this->cursor('profiles')->estimated_total]);

        $form = ['adaptive' => '1', 'start_batch' => 50, 'step' => 10, 'min_batch' => 20, 'max_batch' => 2000, 'target_seconds' => 20, 'slow_seconds' => 90,
            'every_minutes' => 5, 'min_every_minutes' => 2, 'stop_at' => '', 'quiet_from' => '22:00', 'quiet_to' => '07:00',
            'strategy' => 'id', 'start_id' => '', 'start_date' => '', 'span' => 200, 'window_days' => 7];
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['strategy' => 'rownum'] + $form)->assertSessionHasErrors('strategy');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['span' => 10, 'start_id' => '12a'] + $form)->assertSessionHasErrors(['span', 'start_id']);
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['window_days' => 0] + $form)->assertSessionHasErrors('window_days');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['min_batch' => 2] + $form)->assertSessionHasErrors('min_batch');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['max_batch' => 10] + $form)->assertSessionHasErrors(['max_batch', 'start_batch']);
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['slow_seconds' => 20] + $form)->assertSessionHasErrors('slow_seconds');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['min_every_minutes' => 6] + $form)->assertSessionHasErrors('min_every_minutes');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['quiet_to' => ''] + $form)->assertSessionHasErrors('quiet_to');
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), $form)->assertSessionHas('status');
        $c = $this->cursor('profiles');
        $this->assertSame([50, 50, 5, '22:00', '07:00', 90, true], [(int) $c->batch_size, (int) $c->start_batch, (int) $c->every_minutes, $c->quiet_from, $c->quiet_to, (int) $c->slow_seconds, (bool) $c->adaptive]);
        $this->assertSame(9.0, FidelioSyncService::progress($c)['window_hours']);
        $this->post(route('setup.fidelio-sync.entity', 'profiles'), ['adaptive' => null] + $form);
        $this->assertFalse((bool) $this->cursor('profiles')->adaptive);

        // Ana anahtarlar
        $this->post(route('setup.fidelio-sync.master', 'auto_on'))->assertSessionHas('status');
        $this->assertTrue($this->sync->settings($this->property)['auto']);
        $this->activate('reservations');
        $this->post(route('setup.fidelio-sync.master', 'pause_all'))->assertSessionHas('status');
        $this->assertSame(['stopped', 'stopped'], $this->sync->cursors($this->property)->pluck('status')->values()->all());
        $this->post(route('setup.fidelio-sync.master', 'auto_off'));
        $this->assertFalse($this->sync->settings($this->property)['auto']);
        $this->post(route('setup.fidelio-sync.master', 'nope'))->assertNotFound();

        $this->post(route('setup.fidelio-sync.control', ['profiles', 'start']))->assertSessionHas('status');
        $this->assertSame('active', $this->cursor('profiles')->status);
        $this->post(route('setup.fidelio-sync.control', ['profiles', 'run']))->assertSessionHas('status');
        $this->assertSame(0, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());   // web isteği aktarmaz
        $this->artisan('pms:fidelio-sync');
        $this->assertSame(6, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());   // tarihsiz dahil (kimlik penceresi)
        $this->post(route('setup.fidelio-sync.control', ['reservations', 'estimate']))->assertSessionHas('status');
        $this->post(route('setup.fidelio-sync.control', ['profiles', 'pause']))->assertSessionHas('status');
        $this->assertSame('stopped', $this->cursor('profiles')->status);
        $this->post(route('setup.fidelio-sync.control', ['profiles', 'nope']))->assertNotFound();

        $this->source->failAfter = 0;
        $this->post(route('setup.fidelio-sync.control', ['profiles', 'run']))->assertSessionHas('status');
        $this->artisan('pms:fidelio-sync');
        $this->assertSame('failed', DB::table('pms_fidelio_sync_requests')->where('kind', 'batch')->latest('id')->value('status'));

        $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-cursor="profiles"', false)->assertSee('data-sync-cursor="reservations"', false)
            ->assertDontSee('deneme-sifre')->assertSee(__('pms.fidelio_sync.total', ['done' => 6, 'total' => 6]))->assertSee('data-sync-window-ms', false)->assertSee('data-sync-error', false)
            ->assertSee('data-sync-trend', false)->assertSee(__('pms.fidelio_sync.current_size', ['count' => 50]));
    }

    public function test_admin_reaches_import_from_menu_and_others_do_not(): void
    {
        $admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin)->get(route('setup.migration'))->assertOk()->assertSee(__('pms.fidelio_sync.title'))->assertSee(route('setup.fidelio-sync'), false);
        $this->get(route('setup.fidelio-sync'))->assertOk();

        $acc = User::create(['username' => 'ACC1', 'name' => 'Muhasebe', 'email' => 'acc1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $acc->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($acc)->get(route('setup.fidelio-sync'))->assertForbidden();
        $this->post(route('setup.fidelio-sync.master', 'auto_on'))->assertForbidden();
        $this->get(route('home'))->assertDontSee(route('setup.fidelio-sync'), false);
    }

    public function test_every_oracle_query_is_windowed_and_capped_and_never_sorts_the_whole_view(): void
    {
        $odbc = new OdbcFidelioSource(['schema' => 'V8LIVE']);
        // Kimlik penceresi (varsayılan): ORDER BY yalnız pencerenin içinde; canlıda 200 kimlik 0,8 sn
        $this->assertSame('SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE PROFILE_ID < 217595 AND PROFILE_ID >= 217395 ORDER BY PROFILE_ID DESC) WHERE ROWNUM <= 100',
            $odbc->pageSql('profiles', ['strategy' => 'id', 'upper' => '217595', 'span' => 200], 100));
        $this->assertSame("SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE PROFILE_ID < 300 AND PROFILE_ID >= 251 AND (CREATIONDATE >= TO_DATE('2020-01-01', 'YYYY-MM-DD') OR CREATIONDATE IS NULL)"
            .' ORDER BY PROFILE_ID DESC) WHERE ROWNUM <= 20', $odbc->pageSql('profiles', ['strategy' => 'id', 'upper' => '300', 'span' => 400, 'floor' => '250', 'stop_at' => '2020-01-01'], 20));
        $this->assertSame('SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE PROFILE_ID < 77 AND PROFILE_ID >= -123 AND CREATIONDATE IS NULL ORDER BY PROFILE_ID DESC) WHERE ROWNUM <= 20',
            $odbc->pageSql('profiles', ['strategy' => 'id', 'upper' => '77', 'span' => 200, 'null_dates' => true], 20));
        $this->assertSame('SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE RESERVATION_ID < 900 AND RESERVATION_ID >= 700 GROUP BY RESERVATION_ID'
            .' ORDER BY RESERVATION_ID DESC) WHERE ROWNUM <= 5000', $odbc->pageSql('reservations', ['strategy' => 'id', 'upper' => '900', 'span' => 200], 99999));
        // Tarih penceresi (seçenek): pencere içinde (tarih, kimlik) keyset
        $this->assertSame("SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE CREATIONDATE >= TO_DATE('2024-01-09', 'YYYY-MM-DD') AND CREATIONDATE < TO_DATE('2024-01-16', 'YYYY-MM-DD')"
            ." AND (CREATIONDATE < TO_DATE('2024-01-15 23:59:00', 'YYYY-MM-DD HH24:MI:SS') OR (CREATIONDATE = TO_DATE('2024-01-15 23:59:00', 'YYYY-MM-DD HH24:MI:SS') AND PROFILE_ID < 1003))"
            .' ORDER BY CREATIONDATE DESC, PROFILE_ID DESC) WHERE ROWNUM <= 100',
            $odbc->pageSql('profiles', ['strategy' => 'date', 'from' => '2024-01-09', 'to' => '2024-01-16', 'key' => '2024-01-15 23:59:00', 'id' => '1003'], 100));
        // İçerideki misafirler: durum süzgecinin yanında geliş aralığı (iş gününden 60 gün geriye – yarın), liste bir kez
        $this->assertSame("SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE ARRIVALDATE >= TO_DATE('2026-10-23', 'YYYY-MM-DD')"
            ." AND ARRIVALDATE < TO_DATE('2026-12-24', 'YYYY-MM-DD') AND CALCULATEDSTATUS IN (2, 3, 4, 8) GROUP BY RESERVATION_ID) WHERE ROWNUM <= 5001",
            $odbc->inHouseSql(60, '2026-12-22'));
        $this->assertSame('SELECT MAX(PROFILE_ID) AS M FROM V8LIVE.PRO_ISV_PROFILEINFO', $odbc->maxIdSql('profiles'));
        // Profil ayrıntısı: bağ / kart kimlik listesiyle, konaklama özeti gelir view'ından profil başına tek satır
        $this->assertSame('SELECT * FROM V8LIVE.PRO_ISV_IND_FAM_LINKS WHERE PROFILE_ID IN (5, 6) AND ROWNUM <= 101', $odbc->idsSql('links', ['5', '6']));
        $this->assertSame('SELECT * FROM V8LIVE.PRO_ISV_MEMBERCARDINFO WHERE PROFILE_ID IN (5) AND ROWNUM <= 51', $odbc->idsSql('cards', ['5']));
        $stats = $odbc->statsSql(['5', '6'], '2026-12-22');
        $this->assertStringContainsString("FROM V8LIVE.PRO_ISV_RESERVATIONREVENUE WHERE PROFILE_ID IN (5, 6) AND DEPDATE < TO_DATE('2026-12-22', 'YYYY-MM-DD') GROUP BY PROFILE_ID) WHERE ROWNUM <= 3", $stats);
        OdbcFidelioSource::assertBounded($stats);
        // Alt okumalar: yalnız kimlik listesi, ORDER BY yok (sıra PHP'de)
        $this->assertSame('SELECT * FROM V8LIVE.PRO_GIYKIMBIL WHERE PROFILE_ID IN (1, 2) AND ROWNUM <= 101', $odbc->idsSql('identities', ['1', '2']));
        $this->assertSame('SELECT * FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE RESERVATION_ID IN (7) AND ROWNUM <= 401', $odbc->idsSql('reservations', ['7']));
        $this->assertSame([['RESERVATION_ID' => '7', 'DETAIL_DATE' => '2024-01-01'], ['RESERVATION_ID' => '7', 'DETAIL_DATE' => '2024-01-02'], ['RESERVATION_ID' => '10', 'DETAIL_DATE' => '2023-01-01']],
            OdbcFidelioSource::sortRows([['RESERVATION_ID' => '10', 'DETAIL_DATE' => '2023-01-01'], ['RESERVATION_ID' => '7', 'DETAIL_DATE' => '2024-01-02'],
                ['RESERVATION_ID' => '7', 'DETAIL_DATE' => '2024-01-01']], 'RESERVATION_ID, DETAIL_DATE'));
        // Canlı eşitleme: OR yerine her biri kendi aralığıyla dört sorgu (OR süzgeci indeks kullanamaz)
        $live = $odbc->liveSql(3, 15);
        $this->assertSame([
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE ARRIVALDATE >= TRUNC(SYSDATE) - 60 AND ARRIVALDATE < TRUNC(SYSDATE) + 2 AND CALCULATEDSTATUS IN (2, 3, 4, 8) GROUP BY RESERVATION_ID) WHERE ROWNUM <= 5001',
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE ARRIVALDATE >= TRUNC(SYSDATE) - 1 AND ARRIVALDATE < TRUNC(SYSDATE) + 4 GROUP BY RESERVATION_ID) WHERE ROWNUM <= 5001',
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE DEPARTUREDATE >= TRUNC(SYSDATE) - 1 AND DEPARTUREDATE < TRUNC(SYSDATE) + 4 GROUP BY RESERVATION_ID) WHERE ROWNUM <= 5001',
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE LASTUPDATETIME >= SYSDATE - 15 / 1440 GROUP BY RESERVATION_ID) WHERE ROWNUM <= 5001',
        ], $live);
        $this->assertSame("SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_POSTINGS WHERE POSTING_DATE >= TO_DATE('2026-12-01', 'YYYY-MM-DD') AND POSTING_DATE < TO_DATE('2026-12-01', 'YYYY-MM-DD') + 1"
            .' AND POSTING_ID > 5 ORDER BY POSTING_ID) WHERE ROWNUM <= 1000', $odbc->postingsSql('2026-12-01', '5', 1000));
        $this->assertStringEndsWith('AND ROWNUM <= 50000', $odbc->closedSql());
        $this->assertSame(['SELECT 1 AS OK FROM DUAL WHERE ROWNUM <= 1', 'SELECT PROFILE_ID FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE ROWNUM <= 1'], array_slice($odbc->pingSql(), 0, 2));

        // Koruma: her yol geçer, WHERE ya da ROWNUM'suz sorgu reddedilir
        foreach ([$odbc->pageSql('profiles', ['strategy' => 'id', 'upper' => '10', 'span' => 200], 100), $odbc->inHouseSql(60, '2026-12-22'),
            $odbc->pageSql('profiles', ['strategy' => 'date', 'from' => '2024-01-01', 'to' => '2024-01-08'], 100), $odbc->idsSql('guests', ['1']),
            ...$live, $odbc->postingsSql('2026-12-01', null, 10), $odbc->closedSql(), ...$odbc->pingSql()] as $sql) {
            OdbcFidelioSource::assertBounded($sql);
        }
        // ADAY 1'in bütün view'ı sıralayan sorgusu da (WHERE ve ROWNUM'u olsa bile pencere süzgeci yok) reddedilir
        foreach (['SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO', 'SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE PROFILE_ID > 1',
            'SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE ROWNUM < 5',
            'SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE CREATIONDATE IS NOT NULL ORDER BY CREATIONDATE DESC, PROFILE_ID DESC) WHERE ROWNUM <= 100',
            'SELECT * FROM (SELECT * FROM V8LIVE.PRO_ISV_PROFILEINFO WHERE PROFILE_ID < 500 ORDER BY PROFILE_ID DESC) WHERE ROWNUM <= 100',
            // yalnız durum süzgeci (indekssiz: her sayfada view'ın tamamı taranır) ve ADAY 1'in OR'lu canlı sorgusu
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE CALCULATEDSTATUS IN (2, 3, 4, 8) GROUP BY RESERVATION_ID ORDER BY RESERVATION_ID DESC) WHERE ROWNUM <= 100',
            'SELECT * FROM (SELECT RESERVATION_ID FROM V8LIVE.PRO_ISV_RESERVATIONINFO WHERE (CALCULATEDSTATUS IN (2, 3, 4, 8) OR LASTUPDATETIME >= SYSDATE) GROUP BY RESERVATION_ID) WHERE ROWNUM <= 200'] as $sql) {
            try {
                OdbcFidelioSource::assertBounded($sql);
                $this->fail('Sınırsız sorgu geçti: '.$sql);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Sınırsız', $e->getMessage());
            }
        }
        $this->expectException(\RuntimeException::class);   // kimlik listesi en çok 100
        $odbc->idsSql('profiles', array_map('strval', range(1, 101)));
    }

    public function test_sub_fetches_use_only_the_batch_ids_and_in_house_is_paged(): void
    {
        $this->batchSize('profiles', 2);
        $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([['identities', 2], ['links', 2], ['cards', 2]], $this->source->byIds);   // partinin 2 profili (1006, 1005)
        $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame([['identities', 2], ['links', 2], ['cards', 2], ['profiles', 1], ['identities', 2], ['links', 2], ['cards', 2]], $this->source->byIds);   // + 1004'ün birleştirme hedefi 1001

        // İçerideki misafirler partiye sığmazsa kimlik sırasıyla sayfalanır
        $this->reservationRows();
        $extra = fn (int $id) => array_map(fn ($r) => array_merge($r, ['RESERVATION_ID' => $id, 'ROOMNUMBER' => '']), array_slice($this->source->reservations, 0, 3));
        $this->source->reservations = array_merge($this->source->reservations, $extra(9010), $extra(9011));
        $this->batchSize('reservations', 2);
        $c = $this->sync->runBatch($this->property, 'reservations');
        $this->assertSame(['in_house', 2, '9010', ['9011', '9010', '9002']], [$c->phase, (int) $c->last_rows, $c->last_id, json_decode($c->in_house_ids, true)]);   // liste bir kez
        $this->assertNotNull($c->last_window_ms);   // liste okuma süresi ekranda
        $c = $this->sync->runBatch($this->property, 'reservations');
        $this->assertSame(['id', 1, null, null, null], [$c->phase, (int) $c->last_rows, $c->last_key, $c->last_id, $c->in_house_ids]);   // 9002, aşama bitti
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->assertSame([[60, max(substr($bd, 0, 10), now()->toDateString())]], $this->source->inHouseReads);   // ikinci parti Fidelio'yu yeniden taramadı (kapanan gün yok: iş günü / bugün)
        $this->assertSame([['reservations', 2], ['reservations', 1]], array_values(array_filter($this->source->byIds, fn ($b) => $b[0] === 'reservations')));
    }

    public function test_in_house_pass_uses_an_arrival_range_older_guests_come_by_id_windows_and_admin_can_skip(): void
    {
        $this->reservationRows();
        $this->runUntilDone('profiles');
        $this->sync->configure($this->property, 'reservations', ['in_house_days' => 30]);   // 9002 40 gün önce geldi: aralık dışında
        $this->activate('reservations');
        $c = $this->sync->runBatch($this->property, 'reservations');
        $this->assertSame(['id', 0, null], [$c->phase, (int) $c->last_rows, $c->in_house_ids]);   // içeride (aralıkta) kimse yok: geçiş biter
        $this->assertSame(0, DB::table('pms_reservations')->where('legacy_id', '9002')->count());
        $this->runUntilDone('reservations');   // kimlik pencereleri hepsini getirir: kimse kaybolmaz
        $this->assertSame('in_house', DB::table('pms_reservations')->where('legacy_id', '9002')->value('status'));

        // Yönetici yavaş geçişi atlayabilir
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->assertSame('in_house', $this->cursor('reservations')->phase);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user)->post(route('setup.fidelio-sync.control', ['reservations', 'skip_in_house']))->assertSessionHasNoErrors();
        $this->assertSame('id', $this->cursor('reservations')->phase);
        $this->post(route('setup.fidelio-sync.control', ['reservations', 'skip_in_house']))->assertSessionHasErrors('sync');   // zaten bitti
        $form = ['adaptive' => '1', 'start_batch' => 50, 'step' => 10, 'min_batch' => 20, 'max_batch' => 2000, 'target_seconds' => 20, 'slow_seconds' => 90,
            'every_minutes' => 5, 'min_every_minutes' => 2, 'stop_at' => '', 'strategy' => 'id', 'start_id' => '', 'start_date' => '', 'span' => 200, 'window_days' => 7];
        $this->post(route('setup.fidelio-sync.entity', 'reservations'), ['in_house_days' => 4000] + $form)->assertSessionHasErrors('in_house_days');
        $this->post(route('setup.fidelio-sync.entity', 'reservations'), ['in_house_days' => 45] + $form)->assertSessionHasNoErrors();
        $this->assertSame(45, (int) $this->cursor('reservations')->in_house_days);
        $this->get(route('setup.fidelio-sync'))->assertSee('reservations-in_house_days', false);
    }

    public function test_odbc_source_reports_missing_driver_or_dsn(): void
    {
        $this->app->forgetInstance(FidelioSource::class);
        unset($this->app[FidelioSource::class]);
        $this->expectException(\RuntimeException::class);
        $this->sync->source($this->property)->count('profiles');
    }

    public function test_command_runs_one_batch(): void
    {
        $this->artisan('pms:fidelio-sync')->assertSuccessful();   // otomatik kapalı: bir şey yapmaz
        $this->assertSame(0, (int) $this->cursor('profiles')->batches);
        $this->artisan('pms:fidelio-sync --next')->assertSuccessful();
        $this->assertSame([1, 6], [(int) $this->cursor('profiles')->batches, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count()]);
        $this->artisan('pms:fidelio-sync --next --entity=reservations')->assertSuccessful();
        $this->assertSame(1, (int) $this->cursor('reservations')->batches);
    }

    /**
     * HATA-146: zamanlayıcı (İngilizce) hata ve notları metin değil anahtar + parametre olarak yazar; ekran kullanıcının dilinde gösterir.
     * Köprü (ORA) ve ODBC istisnaları da öyle saklanır. Eski düz metin kayıtlar olduğu gibi görünür.
     */
    public function test_stored_sync_errors_are_shown_in_the_users_language(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_users')->where('id', $user->id)->update(['locale' => 'tr']);
        $user->refresh();
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');

        app()->setLocale('en');   // zamanlayıcı
        FidelioSyncService::$isolate = true;
        try {
            FidelioSyncService::$runner = fn () => null;   // kesin sınır
            $this->sync->runIsolated($this->property, 'profiles');
        } finally {
            FidelioSyncService::$runner = null;
            FidelioSyncService::$isolate = null;
        }
        $stored = (string) $this->cursor('profiles')->last_error;
        $this->assertStringStartsWith('@{"k":"pms.fidelio_sync.hard_limit"', $stored);
        $ora = SafeError::of(new BridgeException('connect', 12514));
        $this->assertStringStartsWith('ORA-12514: @{"k":"pms.fidelio_sync.bridge.ora_12514"', $ora);
        $this->assertStringStartsWith('@{"k":"pms.fidelio_sync.err_no_odbc"', SafeError::of(new NotedException('pms.fidelio_sync.err_no_odbc')));
        $this->assertSame('ORA-12514: '.__('pms.fidelio_sync.bridge.ora_12514', [], 'en'), (new BridgeException('connect', 12514))->getMessage());   // anında gösterim / günlük
        DB::table('pms_fidelio_sync_requests')->insert(['property_id' => $this->property, 'kind' => 'test', 'status' => 'failed', 'error' => $ora,
            'created_at' => now(), 'finished_at' => now()]);

        $this->actingAs($user);
        $page = $this->get(route('setup.fidelio-sync'))->assertOk();
        $page->assertSee(__('pms.fidelio_sync.hard_limit', ['seconds' => FidelioSyncService::HARD_SECONDS], 'tr'))
            ->assertDontSee(__('pms.fidelio_sync.hard_limit', ['seconds' => FidelioSyncService::HARD_SECONDS], 'en'))
            ->assertSee('ORA-12514: '.__('pms.fidelio_sync.bridge.ora_12514', [], 'tr'))->assertDontSee('@{&quot;k&quot;', false)->assertDontSee('@{"k"', false);

        // Eski düz metin kayıt olduğu gibi
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['last_error' => 'Yarıda kaldı (zaman aşımı)']);
        $this->get(route('setup.fidelio-sync'))->assertSee('Yarıda kaldı (zaman aşımı)');
    }

    /**
     * af (test bulgusu): hata veren parti kartta önceki partinin "1.000 kayıt"ıyla başarılı görünmez; öldürülen / kesin sınırı aşan /
     * takılı kalan parti "Son partiler"de "yarım kaldı" olarak, gerçekten yazılan kayıt sayısıyla listelenir.
     */
    public function test_failed_and_interrupted_batches_are_listed_with_what_they_really_wrote(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->sync->runBatch($this->property, 'profiles');
        $this->assertSame(2, (int) $this->cursor('profiles')->last_rows);

        // Uygulama içinde hata (okuma koptu, hiçbir şey yazılmadı): kart "Hata · 0 kayıt yazıldı", liste "Hata"
        $this->source->failAfter = 0;
        $this->sync->runBatch($this->property, 'profiles');
        $this->source->failAfter = null;
        $this->assertSame(0, (int) $this->cursor('profiles')->last_rows);
        $last = DB::table('pms_fidelio_sync_batches')->orderByDesc('id')->first();
        $this->assertSame(['failed', 0, 0], [$last->result, (int) $last->rows_read, (int) $last->created]);
        $this->get(route('setup.fidelio-sync'))->assertSee('data-sync-last-batch="failed"', false)->assertSee(__('pms.fidelio_sync.batch_results.failed'));

        // Ayrı süreç öldürüldü (kill -9 → 137) iki kayıt açtıktan sonra: "yarım kaldı", okunan 3, yeni 2
        $before = $this->cursor('profiles')->pending;
        FidelioSyncService::$isolate = true;
        try {
            FidelioSyncService::$runner = function () {
                $c = $this->cursor('profiles');
                DB::table('pms_fidelio_sync_cursors')->where('id', $c->id)->update(['status' => 'running', 'running_since' => now()->subSeconds(5),
                    'pending' => json_encode(['ids' => ['1001', '1002', '1003'], 'before' => ['1003'], 'carry' => []])]);
                foreach (['1001', '1002'] as $id) {
                    DB::table('pms_profiles')->where('legacy_system', 'fidelio')->where('legacy_id', $id)->delete();
                    DB::table('pms_profiles')->insert(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'X'.$id, 'display_name' => 'X'.$id,
                        'legacy_system' => 'fidelio', 'legacy_id' => $id]);
                }

                return 137;
            };
            $this->sync->runIsolated($this->property, 'profiles');
        } finally {
            FidelioSyncService::$runner = null;
            FidelioSyncService::$isolate = null;
        }
        $this->assertNotSame($before, $this->cursor('profiles')->pending);
        $last = DB::table('pms_fidelio_sync_batches')->orderByDesc('id')->first();
        $this->assertSame(['aborted', 3, 2, '1001', '1003'], [$last->result, (int) $last->rows_read, (int) $last->created, $last->id_from, $last->id_to]);
        $this->assertSame([2, 'active'], [(int) $this->cursor('profiles')->last_rows, $this->cursor('profiles')->status]);
        $page = $this->get(route('setup.fidelio-sync'))->assertOk();
        $page->assertSee('data-sync-last-batch="aborted"', false)->assertSee('data-sync-batch-row="aborted"', false)
            ->assertSee(__('pms.fidelio_sync.batch_results.aborted'));
        $this->assertSame(3, substr_count($page->getContent(), 'data-sync-batch-row'));

        // Takılı kalan (süreç düştü, imleç "çalışıyor"da kaldı) parti de zamanlayıcıda "yarım kaldı" olarak listelenir
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')
            ->update(['status' => 'running', 'running_since' => now()->subMinutes(FidelioSyncService::STALE_MINUTES + 1), 'pending' => null]);
        (new \ReflectionMethod($this->sync, 'releaseStale'))->invoke($this->sync, $this->property);
        $this->assertSame(['aborted', 'active'], [DB::table('pms_fidelio_sync_batches')->orderByDesc('id')->value('result'), $this->cursor('profiles')->status]);

        // Başarılı parti yine "tamam" ve normal satır
        $this->sync->runBatch($this->property, 'profiles');
        $this->get(route('setup.fidelio-sync'))->assertSee('data-sync-last-batch="ok"', false);
    }

    /**
     * Otel 5: profil kartında parti büyüklüğü, aktarılan / kalan, yüzde çubuğu, sıradaki parti saati, tahmini bitiş ve son partiler listesi
     * (saat, kimlik aralığı, okunan, yeni, güncellenen, hatalı, Fidelio okuma, toplam, sonuç). Sıra: profil bitmeden rezervasyon,
     * rezervasyon bitmeden açık bakiye başlatılamaz (panel, sıradaki istek, CLI, zamanlayıcı); bitince de kendiliğinden başlamaz.
     */
    public function test_profile_card_shows_progress_and_last_batches_and_transfer_order_is_enforced(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->sync->runBatch($this->property, 'profiles');
        $this->sync->runBatch($this->property, 'profiles');
        $page = $this->get(route('setup.fidelio-sync'))->assertOk();
        $page->assertSee('data-sync-percent', false)->assertSee('data-sync-next', false)->assertSee('data-sync-remaining', false)
            ->assertSee('data-sync-batches="profiles"', false)->assertSee(__('pms.fidelio_sync.batch_cols.read_ms'))->assertSee(__('pms.fidelio_sync.batch_results.ok'))
            ->assertSee('1005 – 1006');
        $this->assertSame(2, substr_count($page->getContent(), 'data-sync-batch-row'));

        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->sync->save($this->property, ['auto' => true], null);
        $set = fn (string $entity, array $v) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)->update($v);
        $control = fn (string $action) => $this->post(route('setup.fidelio-sync.control', ['reservations', $action]));
        $page->assertSee('data-sync-blocked="reservations"', false)->assertSee('data-balances-blocker', false);
        foreach (['start', 'resume', 'run'] as $action) {
            $control($action)->assertSessionHasErrors(['sync' => __('pms.fidelio_sync.order_reservations')]);
        }
        $control('restart')->assertSessionHasNoErrors();   // yalnız konumu sıfırlar
        $this->assertSame('stopped', $this->cursor('reservations')->status);
        $set('reservations', ['status' => 'paused']);
        $control('restart')->assertSessionHasErrors('sync');   // duraklatılmışı yeniden başlatmak çalıştırırdı
        $this->artisan('pms:fidelio-sync --next --entity=reservations')->expectsOutputToContain(__('pms.fidelio_sync.order_reservations'))->assertFailed();
        $r = app(FidelioRequests::class)->runNow($this->property, 'batch', 'reservations');   // sıradayken profil yeniden başlatılmış
        $this->assertSame(['failed', __('pms.fidelio_sync.order_reservations')], [$r->status, MigrationNote::render($r->error)]);
        $set('profiles', ['status' => 'stopped']);
        $set('reservations', ['status' => 'active', 'last_run_at' => null]);
        $this->assertNull($this->sync->runDue($this->property), 'zamanlayıcı sırası gelmemiş varlığı çalıştırmaz');
        $this->assertSame(0, (int) $this->cursor('reservations')->batches);

        // Profil bitti: rezervasyon yine kendiliğinden başlamaz, elle başlar; açık bakiye rezervasyonu bekler
        $set('profiles', ['status' => 'done']);
        $set('reservations', ['status' => 'stopped']);
        $this->assertNull($this->sync->runDue($this->property));
        $this->get(route('setup.fidelio-sync'))->assertDontSee('data-sync-blocked', false)->assertSee('data-balances-blocker', false);
        $wait = __(FidelioBalancesGate::RESERVATIONS);
        $this->post(route('setup.fidelio-sync.balances'))->assertSessionHasErrors(['sync' => $wait]);
        $this->artisan('pms:fidelio-sync --balances')->expectsOutputToContain($wait)->assertFailed();
        $this->assertSame('pms.fidelio_folio.blocked_reservations', app(FidelioFolioArchive::class)->blocker($this->property));
        $control('start')->assertSessionHasNoErrors();
        $this->assertSame('active', $this->cursor('reservations')->status);
        $this->assertSame(FidelioBalancesGate::RESERVATIONS, app(FidelioBalancesGate::class)->blocker($this->property), 'başladı, bitmedi');
        $set('reservations', ['status' => 'done']);   // arşiv açılır; açık bakiye yalnız geçiş gecesi (kapının kendi testi: FidelioBalancesGateTest)
        $this->assertSame([null, FidelioBalancesGate::NIGHT], [app(FidelioFolioArchive::class)->blocker($this->property), app(FidelioBalancesGate::class)->blocker($this->property)]);
        $this->assertSame('idle', app(FidelioFolioArchive::class)->state($this->property)['status'], 'arşiv de elle başlatılır');
    }

    /** Profil bir kez bittiyse en yeniden başlatmak rezervasyonu ve Yenileri al turunu durdurmaz; ilk turda ve kayıtsız eski işarette kapalı. */
    public function test_restarting_finished_profiles_does_not_block_reservations(): void
    {
        $this->sync->save($this->property, ['auto' => true], null);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $blocked = fn () => $this->sync->blockedBy($this->property, 'reservations');
        $set = fn (string $entity, array $v) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)->update($v);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->sync->runBatch($this->property, 'profiles');
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->assertSame('profiles', $blocked(), 'ilk tur bitmeden baştan alındı');
        $this->assertNull($this->cursor('profiles')->first_done_at);

        for ($i = 0; $i < 50 && $this->cursor('profiles')->status !== 'done'; $i++) {
            $this->sync->runBatch($this->property, 'profiles');
        }
        $first = $this->cursor('profiles')->first_done_at;
        $this->assertNotNull($first);
        $this->sync->control($this->property, 'reservations', 'start');
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->assertSame(['stopped' => false, 'first' => $first], ['stopped' => FidelioSyncService::finished($this->property, 'profiles'), 'first' => $this->cursor('profiles')->first_done_at]);
        $this->assertNull($blocked());
        $set('profiles', ['status' => 'stopped']);
        $this->assertSame('reservations', $this->sync->dueCursor($this->property)?->entity, 'zamanlayıcı rezervasyonu sürdürür');
        $set('reservations', ['status' => 'done', 'strategy' => 'id', 'start_id' => 7001]);
        $this->sync->control($this->property, 'reservations', 'catchup');
        $this->assertSame('active', $this->cursor('reservations')->status);

        // Eski denemeden kalan işaret, aktarılmış profil yoksa sırayı açmaz
        DB::table('pms_profiles')->where('property_id', $this->property)->where('legacy_system', 'fidelio')->update(['legacy_system' => null]);
        $this->assertSame('profiles', $blocked());
        $this->assertNull($this->sync->dueCursor($this->property));
    }

    /** Güncellemeden önce bitmiş (ya da bittikten sonra Yenileri al turundaki) imlece ilk bitiş anı yazılır, sürene yazılmaz. */
    public function test_first_done_is_filled_for_already_finished_cursors(): void
    {
        $this->sync->cursors($this->property);
        $migration = require database_path('migrations/2026_12_29_150000_fidelio_sync_first_done.php');
        foreach ([[['status' => 'done', 'floor_id' => null], true], [['status' => 'active', 'floor_id' => 900], true], [['status' => 'active', 'floor_id' => null], false]] as [$v, $filled]) {
            DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update($v + ['first_done_at' => null, 'last_run_at' => '2026-12-20 10:00:00']);
            $migration->up();
            $migration->up();
            $this->assertSame($filled ? '2026-12-20 10:00:00' : null, $this->cursor('profiles')->first_done_at);
        }
    }

    /**
     * HATA-155: eski sürüm "bir kez bitti" bilgisini saklamaz. Yarım aktarılmış profille (ilk tur sürüyor ya da baştan alınmış) yükseltmede
     * göç tahminle açmaz: rezervasyon kapalı kalır, kart ne yapılacağını söyler; profil turu sonuna dek bitince açılır.
     */
    public function test_upgrade_with_half_imported_profiles_keeps_reservations_closed(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $this->batchSize('profiles', 2);
        $this->sync->control($this->property, 'profiles', 'start');
        $this->sync->runBatch($this->property, 'profiles');
        $this->assertGreaterThan(0, DB::table('pms_profiles')->where('property_id', $this->property)->where('legacy_system', 'fidelio')->count(), 'yarım aktarılmış');
        $migration = require database_path('migrations/2026_12_29_150000_fidelio_sync_first_done.php');
        foreach (['active', 'stopped'] as $status) {
            DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['status' => $status, 'floor_id' => null, 'first_done_at' => null]);
            $migration->up();
            $this->assertNull($this->cursor('profiles')->first_done_at, $status);
            $this->assertSame('profiles', $this->sync->blockedBy($this->property, 'reservations'), $status);
            $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-blocked="reservations"', false)->assertSee(__('pms.fidelio_sync.order_reservations'));
        }

        $this->sync->control($this->property, 'profiles', 'resume');
        for ($i = 0; $i < 50 && $this->cursor('profiles')->status !== 'done'; $i++) {
            $this->sync->runBatch($this->property, 'profiles');
        }
        $this->assertNotNull($this->cursor('profiles')->first_done_at);
        $this->assertNull($this->sync->blockedBy($this->property, 'reservations'));
    }

    /** Yükseltme: etkin kalmış rezervasyon imleci durdurulur, konumu ve profil imleci değişmez; zamanlayıcı ikisini de başlatmaz. */
    public function test_unlocking_leaves_reservation_transfer_not_started(): void
    {
        $this->sync->save($this->property, ['auto' => true], null);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $migration = require database_path('migrations/2026_12_29_140000_stop_unlocked_reservation_cursors.php');
        $this->sync->cursors($this->property);
        $all = fn () => DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->orderBy('id')->get();
        $row = (array) $all()->firstWhere('entity', 'reservations');
        DB::table('pms_fidelio_sync_cursors')->insert(['id' => $row['id'] + 1000, 'entity' => 'postings'] + $row);
        foreach (['active', 'running', 'paused', 'stopped'] as $status) {
            DB::table('pms_fidelio_sync_cursors')->whereIn('entity', ['reservations', 'postings'])->update(['status' => $status, 'last_id' => 42]);
            DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['status' => 'active', 'last_id' => 77, 'updated_at' => '2026-01-01 00:00:00']);
            $profile = (array) $all()->firstWhere('entity', 'profiles');
            $migration->up();
            $migration->up();
            $this->assertSame($profile, (array) $all()->firstWhere('entity', 'profiles'));
            foreach (['reservations', 'postings'] as $entity) {
                $this->assertSame([$status === 'paused' ? 'paused' : 'stopped', '42'], [($c = $all()->firstWhere('entity', $entity))->status, (string) $c->last_id]);
            }
        }
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['status' => 'done']);
        $this->assertNull($this->sync->runDue($this->property), 'zamanlayıcı başlatılmamış imlece dokunmaz');
        $this->artisan('pms:fidelio-sync')->assertSuccessful();
        $this->assertSame(0, DB::table('pms_reservations')->where('legacy_system', 'fidelio')->count());
    }

    /**
     * Geçiş provası bulgusu: kartın son parti ayrıntısı iç anahtarları gösteriyordu ("missing vip_levels: 16", "skipped no_show: 2",
     * "status_6", "changed_in_rs_pms"). Tür ve atlama nedeni ekranın dilinde yazılır.
     */
    public function test_last_batch_details_show_code_kinds_and_skip_reasons_in_words(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'reservations')->update(['last_run_at' => now(),
            'details' => json_encode(['skipped' => ['cancelled' => 3, 'no_show' => 2, 'status_6' => 4, 'status_14' => 1, 'changed_in_rs_pms' => 1, 'anonymized' => 1],
                'missing_codes' => ['vip_levels' => ['16' => 2], 'rate_codes' => ['DAV CASINO' => 1]]])]);
        $html = $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->getContent();
        foreach (['no_show', 'status_6', 'status_14', 'changed_in_rs_pms', 'vip_levels', 'rate_codes'] as $raw) {
            $this->assertStringNotContainsString(' '.$raw.':', $html, $raw);
        }
        foreach (['cancelled' => 3, 'no_show' => 2, 'checked_out' => 4, 'changed_in_rs_pms' => 1, 'anonymized' => 1] as $reason => $n) {
            $this->assertStringContainsString(e(__('pms.fidelio_sync.skipped', ['reason' => __('pms.fidelio_sync.skip_reasons.'.$reason), 'count' => $n])), $html, $reason);
        }
        $this->assertStringContainsString(e(__('pms.fidelio_sync.skipped', ['reason' => __('pms.fidelio_sync.skip_reasons.status', ['code' => 14]), 'count' => 1])), $html);
        $this->assertStringContainsString(e(__('pms.fidelio_sync.missing', ['kind' => __('pms.migration.missing.kinds.vip_levels'), 'codes' => '16'])), $html);
    }

    /**
     * Test bulgusu: "eksik languages: XYZ", "eksik countries: KKTC". Aktarımın eksik kod olarak yazdığı bütün türler (kaynaktan okunur:
     * lookup('tür', …) ve missing_codes['tür']) iki dilde adıyla; kartta iç anahtar görünmez.
     */
    public function test_every_missing_code_kind_has_a_name_in_both_languages(): void
    {
        $src = file_get_contents(app_path('Domain/Migration/FidelioImporter.php'));
        preg_match_all("/lookup\\('([a-z_]+)'|\\['missing_codes'\\]\\['([a-z_]+)'\\]/", $src, $m);
        $kinds = array_values(array_unique(array_filter(array_merge($m[1], $m[2]))));
        $this->assertContains('languages', $kinds);
        $this->assertContains('countries', $kinds);
        foreach ($kinds as $kind) {
            foreach (['tr', 'en'] as $locale) {
                $this->assertTrue(Lang::has('pms.migration.missing.kinds.'.$kind, $locale, false), $locale.': '.$kind);
            }
        }
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['last_run_at' => now(),
            'details' => json_encode(['missing_codes' => array_fill_keys($kinds, ['XYZ' => 1])])]);
        $html = $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->getContent();
        foreach ($kinds as $kind) {
            $this->assertStringNotContainsString(' '.$kind.':', $html, $kind);
            $this->assertStringContainsString(e(__('pms.fidelio_sync.missing', ['kind' => __('pms.migration.missing.kinds.'.$kind), 'codes' => 'XYZ'])), $html, $kind);
        }
    }

    /**
     * Geçiş provası bulgusu: güncelleme sırasında parti süreci ölünce (sunucu yeniden başladı) kilit bir süre tutulu kalır. Kart
     * *Sürdür*'den sonra "Çalışıyor · sonraki parti 03:22" deyip dakikalarca hiçbir şey yapmıyordu (takılmış gibi). Zamanlayıcı kilidi
     * dolu bulunca kart "sırada, kilit başka işte, en geç … dk'da düşer" der; parti çalışınca satır kalkar.
     */
    public function test_card_says_when_a_due_batch_waits_for_a_busy_lock(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        MigrationSettings::for($this->property)->update(['mode' => 'sync'], null);
        $this->sync->master($this->property, 'auto_on');
        $this->activate('profiles');
        $dead = Cache::lock(FidelioSyncService::lockKey($this->property), FidelioSyncService::STALE_MINUTES * 60);
        $this->assertTrue($dead->get());   // ölen sürecin kilidi
        Artisan::call('pms:fidelio-sync');
        $this->assertSame(0, (int) $this->cursor('profiles')->processed);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-sync-lock-busy', false);   // tek dakika: gürültü yok
        $this->travel(4)->minutes();
        Artisan::call('pms:fidelio-sync');
        $since = now()->subMinutes(4)->format('H:i');
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-lock-busy="profiles"', false)
            ->assertSee(__('pms.fidelio_sync.lock_busy', ['since' => $since, 'minutes' => intdiv(FidelioSyncService::LOCK_SECONDS, 60)]));

        $dead->forceRelease();
        $this->travel(1)->minutes();
        Artisan::call('pms:fidelio-sync');
        $this->assertGreaterThan(0, (int) $this->cursor('profiles')->processed);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-sync-lock-busy', false);
    }

    /**
     * Geçiş provası notu: Fidelio numaraları yüksekten başlayınca (100001–120000) kimlikten tahmin 0'a kadar sayıyordu: "kalan 100.360",
     * "%0,2", "27,9 saatte biter". En düşük no okunmaz (view'da MIN tam tarama olurdu); bilinmiyorsa sayı üst sınırdır ve kart öyle der.
     * Alt sınır biliniyorsa (*Yenileri al* turu: önceki turun başı) tahmin olduğu gibi kalır. İmleç ve sayaçlar değişmez.
     */
    public function test_id_estimate_without_a_known_lowest_id_is_shown_as_an_upper_bound(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->activate('profiles');
        $cursor = ['strategy' => 'id', 'phase' => 'id', 'start_id' => '120000', 'last_id' => '119761', 'processed' => 240, 'estimated_total' => null, 'floor_id' => null,
            'last_run_at' => now(), 'duration_ms_total' => 2000];
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update($cursor);
        $before = (array) $this->cursor('profiles');
        $p = FidelioSyncService::progress($this->cursor('profiles'));
        $this->assertTrue($p['upper_bound']);
        $this->assertSame(119760, $p['remaining']);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()
            ->assertSee('data-sync-remaining-upper', false)
            ->assertSee(e(__('pms.fidelio_sync.remaining_upper', ['count' => '119.760'])), false)
            ->assertSee(e(__('pms.fidelio_sync.eta_from_ids_upper', ['count' => '119.760'])), false)
            ->assertDontSee(e(__('pms.fidelio_sync.eta_from_ids', ['count' => '119.760'])), false)
            ->assertSee(substr(__('pms.fidelio_sync.eta_days_upper', ['days' => 'X']), 0, 8), false);
        $this->assertEquals($before, (array) $this->cursor('profiles'), 'ekran imleci değiştirmez');

        // Alt sınır biliniyor (Yenileri al: önceki turun başı 110000): tahmin, üst sınır değil
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['floor_id' => '110000']);
        $p = FidelioSyncService::progress($this->cursor('profiles'));
        $this->assertFalse($p['upper_bound']);
        $this->assertSame(9760, $p['remaining']);
        $this->actingAs($user)->get(route('setup.fidelio-sync'))->assertOk()->assertDontSee('data-sync-remaining-upper', false)
            ->assertSee(e(__('pms.fidelio_sync.eta_from_ids', ['count' => '9.760'])), false);
    }
}
