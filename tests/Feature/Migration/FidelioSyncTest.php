<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Ayarlar → Fidelio aktarımı: yarım aylık dilimlerle profil aktarımı (docs/06-fidelio-gecis.md §6.6). Veriler uydurmadır. */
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

    public function test_plan_splits_every_month_in_two_oldest_first(): void
    {
        $this->assertSame(5, $this->sync->plan($this->property, 'profiles', '2024-01', '2024-02', true));
        $chunks = DB::table('pms_fidelio_sync_chunks')->orderBy('sort')->get(['period_from', 'period_to']);
        $this->assertSame([['2024-01-01', '2024-01-16'], ['2024-01-16', '2024-02-01'], ['2024-02-01', '2024-02-16'], ['2024-02-16', '2024-03-01'], [null, null]],
            $chunks->map(fn ($c) => [$c->period_from, $c->period_to])->all());
    }

    public function test_chunks_import_in_order_without_duplicates(): void
    {
        $this->sync->plan($this->property, 'profiles', '2024-01', '2024-02', true);
        $results = [];
        while ($next = $this->sync->nextChunk($this->property, 'profiles')) {
            $c = $this->sync->run($this->property, $next->id);
            $results[] = [$c->status, (int) $c->read, (int) $c->created];
        }
        $this->assertSame([['done', 2, 2], ['done', 1, 1], ['done', 0, 0], ['done', 1, 1], ['done', 1, 1]], $results);
        $this->assertSame(['DEMIR, ALI', 'KAYA, AYSE', 'ACME TUR', 'SMITH, JOHN', 'MULLER, HANS'],
            DB::table('pms_profiles')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->pluck('display_name')->all());
        $this->assertSame('travel_agent', DB::table('pms_profiles')->where('legacy_id', '1003')->value('type'));
        $this->assertSame('2024-01-03 10:00:00', (string) DB::table('pms_profiles')->where('legacy_id', '1001')->value('created_at'));
        // Daha önceki dilimde aktarılan profile bağlantı (birleştirme hedefi)
        $this->assertSame(DB::table('pms_profiles')->where('legacy_id', '1001')->value('id'), DB::table('pms_profiles')->where('legacy_id', '1004')->value('merged_into_id'));

        // Plan yeniden kurulunca tamamlananlar korunur; dilim yeniden aktarılınca güncellenir
        $this->assertSame(0, $this->sync->plan($this->property, 'profiles', '2024-01', '2024-02', true));
        $again = $this->sync->run($this->property, (int) DB::table('pms_fidelio_sync_chunks')->where('sort', 1)->value('id'));
        $this->assertSame([2, 0, 2], [(int) $again->read, (int) $again->created, (int) $again->updated]);
        $this->assertSame(5, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());
    }

    public function test_failed_chunk_rolls_back_and_auto_run_stops_after_three_attempts(): void
    {
        $this->sync->plan($this->property, 'profiles', '2024-01', '2024-01', false);
        $this->sync->save($this->property, ['auto' => true, 'every_minutes' => 1], null);
        $this->source->failAfter = 1;   // ilk satırdan sonra bağlantı kopar

        for ($i = 1; $i <= 4; $i++) {
            $this->travel($i * 2)->minutes();
            $c = $this->sync->runDue($this->property);
            $i <= 3 ? $this->assertSame(['failed', $i], [$c->status, (int) $c->attempts]) : $this->assertNull($c);
        }
        $this->assertSame(0, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());   // dilim geri alındı
        $this->assertStringContainsString('bağlantı koptu', DB::table('pms_fidelio_sync_chunks')->where('sort', 1)->value('error'));

        // Elle tekrar dene düzelince devam eder
        $this->source->failAfter = null;
        $this->assertSame('done', $this->sync->run($this->property, (int) DB::table('pms_fidelio_sync_chunks')->where('sort', 1)->value('id'))->status);
        $this->travel(5)->minutes();
        $this->assertSame([2, '2024-01-16'], [(int) $this->sync->runDue($this->property)->sort, DB::table('pms_fidelio_sync_chunks')->where('sort', 2)->value('period_from')]);
        $this->assertNull($this->sync->runDue($this->property));   // aralık dolmadı
    }

    public function test_settings_screen_saves_encrypted_password_plans_and_runs(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);

        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => 'deneme-sifre', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'every_minutes' => 5])
            ->assertRedirect(route('setup.fidelio-sync'));
        $stored = json_decode(DB::table('pms_settings')->where('key', FidelioSyncService::KEY)->value('value'), true);
        $this->assertNotSame('deneme-sifre', $stored['password']);
        $this->assertSame('deneme-sifre', Crypt::decryptString($stored['password']));
        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => '', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'every_minutes' => 5]);
        $this->assertSame('deneme-sifre', $this->sync->settings($this->property)['password']);   // boş bırakılınca korunur

        $this->post(route('setup.fidelio-sync.test'))->assertSessionHas('status', __('pms.fidelio_sync.test_ok', ['count' => 5]));
        $this->post(route('setup.fidelio-sync.plan'), ['from' => '2024-01', 'to' => '2024-01'])->assertSessionHas('status');
        $this->post(route('setup.fidelio-sync.run'))->assertSessionHas('status');
        $this->assertSame(2, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());
        $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-chunks', false)->assertDontSee('deneme-sifre')
            ->assertSee(__('pms.fidelio_sync.progress', ['done' => 1, 'all' => 2]));
    }

    public function test_odbc_source_reports_missing_driver_or_dsn(): void
    {
        $this->app->forgetInstance(FidelioSource::class);
        unset($this->app[FidelioSource::class]);
        $this->expectException(\RuntimeException::class);
        $this->sync->source($this->property)->count('profiles');
    }

    public function test_command_runs_next_slice(): void
    {
        $this->sync->plan($this->property, 'profiles', '2024-01', '2024-01', false);
        $this->artisan('pms:fidelio-sync')->assertSuccessful();   // otomatik kapalı: bir şey yapmaz
        $this->assertSame(0, DB::table('pms_fidelio_sync_chunks')->where('status', 'done')->count());
        $this->artisan('pms:fidelio-sync --next')->assertSuccessful();
        $this->assertSame(1, DB::table('pms_fidelio_sync_chunks')->where('status', 'done')->count());
    }
}

class FakeFidelioSource implements FidelioSource
{
    public ?int $failAfter = null;

    /** @param list<array<string, mixed>> $profiles */
    public function __construct(private readonly array $profiles) {}

    public function count(string $entity, ?string $from = null, ?string $to = null): int
    {
        return count($this->profiles);
    }

    public function rows(string $entity, ?string $from, ?string $to): iterable
    {
        $n = 0;
        foreach ($this->profiles as $p) {
            $d = $p['CREATIONDATE'] ? substr($p['CREATIONDATE'], 0, 10) : null;
            $in = $from === null && $to === null ? $d === null : ($d !== null && $d >= $from && $d < $to);
            if (! $in) {
                continue;
            }
            if ($this->failAfter !== null && $n >= $this->failAfter) {
                throw new \RuntimeException('ORA-03113: bağlantı koptu');
            }
            $n++;
            yield $p;
        }
    }
}
