<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Carbon\CarbonImmutable;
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

        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => 'deneme-sifre', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'every_minutes' => 5, 'balance_code' => '879'])
            ->assertRedirect(route('setup.fidelio-sync'));
        $stored = json_decode(DB::table('pms_settings')->where('key', FidelioSyncService::KEY)->value('value'), true);
        $this->assertNotSame('deneme-sifre', $stored['password']);
        $this->assertSame('deneme-sifre', Crypt::decryptString($stored['password']));
        $this->post(route('setup.fidelio-sync.save'), ['dsn' => 'FIDELIO', 'username' => 'proisv', 'password' => '', 'schema' => 'V8LIVE', 'encoding' => 'auto', 'every_minutes' => 5, 'balance_code' => '879']);
        $this->assertSame('deneme-sifre', $this->sync->settings($this->property)['password']);   // boş bırakılınca korunur

        $this->post(route('setup.fidelio-sync.test'))->assertSessionHas('status', __('pms.fidelio_sync.test_ok', ['count' => 5]));
        $this->post(route('setup.fidelio-sync.plan'), ['entity' => 'profiles', 'from' => '2024-01', 'to' => '2024-01'])->assertSessionHas('status');
        $this->post(route('setup.fidelio-sync.run'))->assertSessionHas('status');
        $this->assertSame(2, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());
        $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee('data-sync-chunks', false)->assertDontSee('deneme-sifre')
            ->assertSee(__('pms.fidelio_sync.progress', ['done' => 1, 'all' => 2]));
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

    public function test_reservations_follow_profiles_with_in_house_first_guests_and_late_profiles(): void
    {
        $this->reservationRows();
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $this->sync->plan($this->property, 'reservations', $bd->format('Y-m'), $bd->addMonth()->format('Y-m'), true);
        $this->sync->plan($this->property, 'profiles', '2024-01', '2024-02', true);
        $first = $this->sync->nextChunk($this->property);
        $this->assertSame('profiles', $first->entity);   // önce profiller

        while ($next = $this->sync->nextChunk($this->property)) {
            $c = $this->sync->run($this->property, $next->id);
            $this->assertSame('done', $c->status, (string) $c->error);
        }
        $inHouse = DB::table('pms_fidelio_sync_chunks')->where('entity', 'reservations')->orderBy('sort')->first();
        $this->assertNull($inHouse->period_from);   // ilk dilim içerideki misafirler
        $this->assertSame([1, 1], [(int) $inHouse->read, (int) $inHouse->created]);
        $this->assertEquals(['guests' => 2, 'profiles_fetched' => 1, 'nights' => 3], array_intersect_key(json_decode($inHouse->details, true), array_flip(['guests', 'profiles_fetched', 'nights'])));

        $res = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->get(['legacy_id', 'status', 'profile_id', 'agent_profile_id']);
        $this->assertSame([['9001', 'confirmed'], ['9002', 'in_house']], $res->map(fn ($r) => [$r->legacy_id, $r->status])->all());
        $this->assertSame((int) DB::table('pms_profiles')->where('legacy_id', '2001')->value('id'), (int) $res[0]->profile_id);   // sonradan getirilen profil
        $this->assertSame((int) DB::table('pms_profiles')->where('legacy_id', '1003')->value('id'), (int) $res[0]->agent_profile_id);
        $this->assertSame(['1001', '2002'], DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')
            ->where('g.reservation_id', DB::table('pms_reservations')->where('legacy_id', '9002')->value('id'))->orderBy('p.legacy_id')->pluck('p.legacy_id')->all());
        $this->assertSame(0, DB::table('pms_reservations')->where('legacy_id', '9003')->count());

        // Yeniden aktarım: güncellenir, çift kayıt / çift ek misafir yok
        $this->assertGreaterThan(0, $this->sync->reset($this->property, 'reservations'));
        while ($next = $this->sync->nextChunk($this->property)) {
            $this->sync->run($this->property, $next->id);
        }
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
        $this->sync->plan($this->property, 'profiles', '2024-03', '2024-03', false);
        $c = $this->sync->run($this->property, $this->sync->nextChunk($this->property)->id);
        $this->assertSame('done', $c->status, (string) $c->error);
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
        $this->sync->plan($this->property, 'reservations', $bd->format('Y-m'), $bd->addMonth()->format('Y-m'), false);
        $skipped = $cutoffs = [];
        while ($next = $this->sync->nextChunk($this->property, 'reservations')) {
            $c = $this->sync->run($this->property, $next->id);
            $this->assertSame('done', $c->status, (string) $c->error);
            $details = json_decode((string) $c->details, true) ?: [];
            $skipped += $details['skipped'] ?? [];
            $cutoffs[] = $details['cutoff'] ?? null;
        }
        $this->assertSame(['cancelled' => 1, 'no_show' => 1], $skipped);
        $this->assertSame([$bd->toDateString()], array_values(array_unique($cutoffs)));
        $this->assertSame(0, DB::table('pms_reservations')->whereIn('legacy_id', ['9004', '9005'])->count());
        $comp = DB::table('pms_reservations')->where('legacy_id', '9006')->value('id');
        $this->assertTrue((bool) DB::table('pms_reservation_nights')->where('reservation_id', $comp)->value('is_complimentary'));
        $this->assertSame($bd->subDay()->toDateString(), $this->sync->settings($this->property)['fidelio_closed_date']);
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

    /** @var list<array<string, mixed>> */
    public array $reservations = [];

    /** @var list<array<string, mixed>> */
    public array $guests = [];

    /** @var list<array<string, mixed>> */
    public array $postings = [];

    /** @var list<array<string, mixed>> profil diliminden sonra açılan profiller (yalnız kimlikle bulunur) */
    public array $lateProfiles = [];

    /** @var list<array<string, mixed>> PRO_GIYKIMBIL */
    public array $identities = [];

    public ?string $closed = null;

    /** @param list<array<string, mixed>> $profiles */
    public function __construct(private readonly array $profiles) {}

    public function count(string $entity): int
    {
        return count($this->profiles);
    }

    public function rows(string $entity, ?string $from, ?string $to, ?string $cutoff = null): iterable
    {
        $n = 0;
        $inRange = fn (?string $d) => $from === null && $to === null ? $d === null : ($d !== null && $d >= $from && $d < $to);
        foreach ($entity === 'profiles' ? $this->profiles : $this->reservations as $p) {
            if ($entity === 'profiles') {
                $in = $inRange($p['CREATIONDATE'] ? substr($p['CREATIONDATE'], 0, 10) : null);
            } else {
                $inHouse = in_array((int) $p['CALCULATEDSTATUS'], [2, 3, 4, 8], true);
                $in = $from === null && $to === null ? $inHouse : ($inRange($p['ARRIVALDATE']) && ($p['DEPARTUREDATE'] >= $cutoff || $inHouse));
            }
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

    public function rowsByIds(string $entity, array $ids): iterable
    {
        [$list, $column] = match ($entity) {
            'profiles' => [array_merge($this->profiles, $this->lateProfiles), 'PROFILE_ID'],
            'guests' => [$this->guests, 'RESERVATION_ID'],
            'balances' => [$this->postings, 'POSTING_RES_ID'],
            'identities' => [$this->identities, 'PROFILE_ID'],
        };
        foreach ($list as $row) {
            if (in_array((string) $row[$column], array_map('strval', $ids), true)) {
                yield $row;
            }
        }
    }

    public function closedDate(): ?string
    {
        return $this->closed;
    }
}
