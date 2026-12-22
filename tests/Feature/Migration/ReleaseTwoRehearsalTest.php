<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Profiles\Services\ProfileStatistics;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * 2. yayın uçtan uca provası (docs/28): sıfırdan kurulmuş veritabanına Fidelio'dan (FakeFidelioSource, gerçekçi satırlar) profil →
 * rezervasyon → devir bakiyesi → canlı eşitleme → mutabakat. Her adımda kaynakla satır / gece / tutar / bakiye toplamı karşılaştırılır;
 * aynı adım ikinci kez çalışınca hiçbir toplam değişmez. MariaDB'de de koşar (phpunit-mysql).
 */
class ReleaseTwoRehearsalTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private FidelioSyncService $sync;

    private User $user;

    private string $bd;

    /** @var list<string> boş oda numaraları (EMF) */
    private array $rooms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'EMF')->value('id');
        $this->rooms = DB::table('pms_rooms')->where('property_id', $this->property)->where('room_type_id', $type)->whereNull('current_reservation_id')
            ->orderBy('id')->limit(6)->pluck('number')->map(fn ($n) => (string) $n)->all();
        $this->source = new FakeFidelioSource($this->profiles());
        $this->source->reservations = $this->reservations();
        $this->source->postings = $this->postings();
        $this->app->instance(FidelioSource::class, $this->source);
        $this->sync = new class(app(FidelioImporter::class)) extends FidelioSyncService
        {
            protected function preparing(string $entity): bool
            {
                return false;   // 2. yayında açılır
            }
        };
        $this->app->instance(FidelioSyncService::class, $this->sync);
    }

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    /** @return list<array<string, mixed>> */
    private function profiles(): array
    {
        $out = [];
        foreach (['KAYA AYSE', 'DEMIR ALI', 'SMITH JOHN', 'MULLER HANS', 'OZ CAN', 'YILMAZ EMRE', 'PETROV IVAN', 'ROSSI LUCA', 'KARA DENIZ'] as $i => $name) {
            [$last, $first] = explode(' ', $name);
            $out[] = ['PROFILE_ID' => (string) (1001 + $i), 'NAME1' => $last, 'NAME2' => $first, 'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR', 'COUNTRY' => 'TR',
                'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2025-0'.(1 + $i % 9).'-10 10:00:00', 'EMAIL' => strtolower($first).'@example.test'];
        }
        $out[] = ['PROFILE_ID' => '2001', 'NAME1' => 'ACME TUR', 'PROFILE_INTERNALCATEGORY' => '2', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-05-01 09:00:00'];

        return $out;
    }

    /** Bir Fidelio rezervasyonunun gece satırları. */
    private function res(string $id, int $from, int $to, int $calc, string $profile, array $extra = [], array $perNight = []): array
    {
        $out = [];
        for ($n = $from, $i = 0; $n < $to; $n++, $i++) {
            $out[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + $i, 'DETAIL_DATE' => $this->d($n), 'ARRIVALDATE' => $this->d($from),
                'DEPARTUREDATE' => $this->d($to), 'ROOMNUMBER' => '', 'ROOMTYPE' => 'EMF', 'RATEROOMTYPE' => 'EMF', 'NOOFROOMS' => 1, 'NOOFADULTS' => 2,
                'CHILDREN' => 0, 'RATECODE' => '27AGY/A', 'MARKETCODE' => 'AGI', 'SOURCECODE' => 'DIR', 'CURRENCY' => 'TRL', 'EXCHANGERATE' => '1',
                'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => $profile, 'AGENTNAME_ID' => '2001', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => $calc,
                'CHANNELCODE' => ' No Channel Code', 'GUARANTEECODE' => 'Not selected', 'BASECURRENCY' => 'TRL'], $extra, $perNight[$i] ?? []);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function reservations(): array
    {
        [$r1, $r2, $r3, $r4] = $this->rooms;

        return array_merge(
            $this->res('5001', -6, -2, 6, '1001'),                                                                        // geçmiş (çıkmış): aktarılmaz
            $this->res('5002', -1, 2, 3, '1002', ['ROOMNUMBER' => $r1, 'CHILDREN' => 3, 'CA1' => 1, 'CA2' => 1]),        // içeride, TL, 1 kategorisiz çocuk
            $this->res('5003', -2, 3, 3, '1003', ['ROOMNUMBER' => $r2, 'CURRENCY' => 'EUR', 'EXCHANGERATE' => '38.5', 'RATECODE' => '27BOOKING',
                'MARKETCODE' => 'IND', 'FOREIGNRATECODEAMOUNT' => '120', 'RATECODEAMOUNT' => '4620']),                     // içeride, EUR
            $this->res('5004', 3, 5, 0, '1004', ['CURRENCY' => 'EUP', 'EXCHANGERATE' => '38.75', 'FOREIGNRATECODEAMOUNT' => '200', 'RATECODEAMOUNT' => '7750',
                'CA3' => 1, 'CHILDREN' => 1]),                                                                            // gelecek, EUP
            $this->res('5005', 4, 6, 12, '1005', ['RESERVATIONSTATUS' => 3]),                                              // iptal (hiç aktarılmamış): aktarılmaz
            $this->res('5006', -1, 1, 13, '1006'),                                                                         // no-show: aktarılmaz
            // paylaşımlı oda: Fidelio SHARENUMBER'ı gece başına verir (oda-gecesi kimliği); 5008 bir gün sonra geldi
            $this->res('5007', -1, 3, 3, '1007', ['ROOMNUMBER' => $r3], $this->nightly([771, 772, 773, 774])),
            $this->res('5008', 0, 3, 3, '1008', ['ROOMNUMBER' => $r3, 'RATECODEAMOUNT' => '0'], $this->nightly([772, 773, 774])),
            $this->res('5009', 6, 9, 0, '1009', ['NOOFROOMS' => 2], [[], ['RATECODE' => '27IND/A', 'MARKETCODE' => 'IND', 'RATECODEAMOUNT' => '4800']]),   // çok odalı
            $this->res('5010', 2, 4, 0, '1001', ['RATECODE' => 'DAV CASINO', 'SOURCECODE' => 'CAS', 'MARKETCODE' => 'CAS', 'CURRENCY' => 'USP',
                'EXCHANGERATE' => '34.1', 'FOREIGNRATECODEAMOUNT' => '180']),                                              // eksik kodlu
            $this->res('5011', 0, 2, 0, '1005', ['ROOMNUMBER' => $r4]),                                                     // bugün gelecek
        );
    }

    /** @return list<array<string, mixed>> folyo hareketleri (devir bakiyesi kaynağı) */
    private function postings(): array
    {
        $p = fn (int $id, string $res, int $window, string $dc, int $cdt, string $amount, array $extra = []) => array_merge(['POSTING_ID' => $id, 'POSTING_RES_ID' => $res,
            'POSTING_WINDOW_ID' => $window, 'POSTING_DC_NUMBER' => $dc, 'CDT' => $cdt, 'POSTING_SUMUPAMOUNT' => $amount, 'POSTING_LEDGERSTATUS' => 0,
            'POSTING_DATE' => $this->d(-1), 'BASECURRENCY' => 'TRL', 'POSTING_CURRENCY' => 'TRL', 'ROOMNUMBER' => ''], $extra);

        return [
            $p(1, '5002', 71, '100', 1, '4500'), $p(2, '5002', 71, '210', 1, '850.50'),                                    // oda + bar
            $p(3, '5002', 71, '955', 5, '2000', ['POSTING_CURRENCY' => 'EUP']),                                             // EUP ödeme
            $p(4, '5002', 71, '210', 1, '-150'),                                                                            // düzeltme (eksi harcama)
            $p(5, '5002', 72, '310', 1, '250'),                                                                             // vergi hariç kod, ikinci pencere
            $p(6, '5003', 81, '100', 1, '9240'), $p(7, '5003', 81, '956', 5, '3410', ['POSTING_CURRENCY' => 'USP']),        // USP ödeme
            $p(8, '5007', 91, '100', 1, '4500'), $p(9, '5008', 92, '210', 1, '300'),
            $p(10, '5002', 71, '210', 1, '99', ['POSTING_LEDGERSTATUS' => 1]),                                              // kapanmış defter: sayılmaz
        ];
    }

    private function runUntilDone(string $entity): void
    {
        $this->sync->cursors($this->property);
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)
            ->update(['status' => 'active', 'batch_size' => 4, 'start_batch' => 4, 'adaptive' => false]);
        for ($i = 0; $i < 40; $i++) {
            $c = $this->sync->runBatch($this->property, $entity);
            $this->assertSame(0, (int) $c->failures_in_row, (string) $c->last_error);
            if ($c->status === 'done') {
                return;
            }
        }
        $this->fail($entity.' bitmedi');
    }

    /** Kaynağın beklenen toplamları (aktarılabilir rezervasyonlar, oda sayısıyla çarpılmış). */
    private function expected(): array
    {
        $by = collect($this->source->reservations)->groupBy('RESERVATION_ID');
        $out = ['reservations' => 0, 'nights' => 0, 'amount' => []];
        foreach ($by as $id => $rows) {
            $h = $rows[0];
            if (! in_array((int) $h['CALCULATEDSTATUS'], [0, 1, 2, 3, 4, 7, 8], true) || $h['RATECODE'] === 'DAV CASINO') {
                continue;
            }
            $rooms = (int) $h['NOOFROOMS'];
            $out['reservations'] += $rooms;
            $out['nights'] += $rooms * count($rows);
            $currency = ['TRL' => 'TRY'][$h['CURRENCY']] ?? $h['CURRENCY'];
            foreach ($rows as $r) {
                $amount = $currency === 'TRY' ? (float) $r['RATECODEAMOUNT'] : (float) $r['FOREIGNRATECODEAMOUNT'];
                $out['amount'][$currency] = round(($out['amount'][$currency] ?? 0) + $rooms * $amount, 2);
            }
        }
        ksort($out['amount']);

        return $out;
    }

    private function actual(): array
    {
        $res = DB::table('pms_reservations')->where('property_id', $this->property)->where('legacy_system', 'fidelio');
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $this->property)->where('r.legacy_system', 'fidelio');
        $amount = (clone $nights)->selectRaw('n.currency_code AS c, SUM(n.amount) AS a')->groupBy('n.currency_code')->pluck('a', 'c')
            ->map(fn ($v) => round((float) $v, 2))->sortKeys()->all();

        return ['reservations' => (clone $res)->count(), 'nights' => (clone $nights)->count(), 'amount' => $amount];
    }

    private function snapshot(): array
    {
        return [
            'profiles' => DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(),
            'res' => $this->actual(),
            'statuses' => DB::table('pms_reservations')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->pluck('status', 'legacy_id')->all(),
            'postings' => DB::table('pms_postings')->where('property_id', $this->property)->count(),
            'balance' => round((float) DB::table('pms_folios as f')->join('pms_reservations as r', 'r.id', '=', 'f.reservation_id')
                ->where('r.legacy_system', 'fidelio')->sum('f.balance'), 2),
            'folios' => DB::table('pms_folios')->count(),
            'raw' => DB::table('pms_legacy_raw_records')->count(),
            'missing' => DB::table('pms_legacy_missing_codes')->sum('occurrences') > 0 ? DB::table('pms_legacy_missing_codes')->count() : 0,
        ];
    }

    /** Bulgu: Fidelio SHARENUMBER RS PMS'te kurulan paylaşım grubuyla (en küçük rezervasyon id'si) çakışmaz. */
    public function test_fidelio_share_number_does_not_join_a_share_group_made_in_rs_pms(): void
    {
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'EMF')->value('id');
        $a = Reservation::query()->findOrFail($this->reservation($type, $this->rateCodeId(), $this->d(10), 2));
        $b = Reservation::query()->findOrFail($this->reservation($type, $this->rateCodeId(), $this->d(10), 2));
        app(ReservationService::class)->share($a, $b, $this->user->id);
        $group = (int) $a->fresh()->share_group_id;
        $this->runUntilDone('profiles');
        $this->source->reservations = array_merge($this->res('6001', 10, 12, 0, '1001', ['SHARENUMBER' => (string) $group]),
            $this->res('6002', 10, 12, 0, '1002', ['SHARENUMBER' => (string) $group]));
        $this->runUntilDone('reservations');
        $this->assertSame(2, DB::table('pms_reservations')->where('share_group_id', $group)->count(), 'RS PMS grubu iki kişi kalır');
        $this->assertSame(2, DB::table('pms_reservations')->where('share_group_id', FidelioImporter::SHARE_OFFSET + $group)->count());
    }

    /**
     * Geçmiş (kesimden önce ayrılmış), çıkmış, no-show ve alınmayan iptal rezervasyonların ham kaydı gece satırlarıyla yazılır; rezervasyon,
     * gece, müsaitlik ve istatistiğe girmez. Parti en yeniden en eskiye ilerler; ikinci tur ham kayıt sayısını değiştirmez. Anonim
     * misafirin geçmişi yazılmaz; sonradan anonimleştirilen misafirin geçmiş ham kayıtları silinir.
     */
    public function test_past_cancelled_and_no_show_reservations_keep_only_their_raw_record_back_to_the_oldest(): void
    {
        $this->runUntilDone('profiles');
        // Yalnız geçmiş kaydı olan iki misafir: 1101 aktarımdan önce, 1102 sonra anonimleştirilir
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [
            ['PROFILE_ID' => '1101', 'NAME1' => 'GIZLI', 'NAME2' => 'BIR', 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2023-01-01 10:00:00'],
            ['PROFILE_ID' => '1102', 'NAME1' => 'ESKI', 'NAME2' => 'MISAFIR', 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2023-01-01 10:00:00'],
        ], 'test');
        $anonymous = Profile::query()->where('legacy_id', '1101')->firstOrFail();
        app(ProfileAnonymizer::class)->anonymize($anonymous, null);
        $past = [];
        for ($i = 0; $i < 24; $i++) {   // 2 yıl geriye, ayda bir; durumlar sırayla çıkmış / no-show / iptal / çıkmış (9)
            $id = (string) (4000 - $i * 10);
            $from = -30 * ($i + 1);
            [$calc, $extra] = [[6, []], [13, []], [12, ['RESERVATIONSTATUS' => 3]], [9, []]][$i % 4];
            $profile = $i === 5 ? '1101' : ($i % 6 === 0 ? '1102' : (string) (1001 + $i % 8));
            $past[$id] = ['nights' => 2 + $i % 3, 'profile' => $profile];
            $this->source->reservations = array_merge($this->source->reservations, $this->res($id, $from, $from + 2 + $i % 3, $calc, $profile, $extra));
        }
        $before = $this->snapshot();

        $this->runUntilDone('reservations');
        $raw = fn () => DB::table('pms_legacy_raw_records')->where('entity', 'reservations')->pluck('legacy_id')->map(fn ($v) => (string) $v)->all();
        $stored = array_values(array_intersect($raw(), array_map('strval', array_keys($past))));
        $this->assertCount(23, $stored, 'anonim misafirinki hariç bütün geçmiş kayıtlar');
        $this->assertNotContains('3950', $stored, 'anonim misafirin geçmişi yazılmaz');
        $this->assertContains('3770', $stored, 'en eski kayda kadar indi');
        foreach (['3990', '3980', '3970', '5001', '5005', '5006'] as $id) {   // no-show, iptal, çıkmış (rehearsal satırları da)
            $this->assertContains($id, $raw(), $id);
        }
        $r = LegacyRawRecords::get($this->property, 'reservations', '3770');
        $this->assertCount($past['3770']['nights'], $r['rows'], 'gece satırları');
        $this->assertSame('9', $r['common']['CALCULATEDSTATUS']);
        // Rezervasyon listesine, gecelere, müsaitliğe girmez
        $this->assertSame(0, DB::table('pms_reservations')->whereIn('legacy_id', array_merge(array_keys($past), ['5001', '5005', '5006']))->count());
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('stay_date', '<', $this->d(-2))->count());
        $this->assertSame($before['profiles'], $this->snapshot()['profiles'], 'geçmiş kayıt profil getirmedi');
        $this->assertSame($this->expected(), $this->actual(), 'geçmiş kayıtlar toplamlara girmedi');

        // İkinci tur: ham kayıt sayısı değişmez
        $count = DB::table('pms_legacy_raw_records')->count();
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
        $this->assertSame($count, DB::table('pms_legacy_raw_records')->count());
        $this->assertNotContains('3950', $raw());

        // Sonradan anonimleştirilen misafir: RS PMS'te rezervasyonu olmayan geçmiş ham kayıtları da silinir
        $guest = Profile::query()->where('legacy_id', '1102')->firstOrFail();
        $his = array_keys(array_filter($past, fn ($p) => $p['profile'] === $guest->legacy_id));
        app(ProfileAnonymizer::class)->anonymize($guest, null);
        $this->assertSame([], array_values(array_intersect($raw(), array_map('strval', $his))));
        $this->assertContains('3980', $raw(), 'başka misafirin kaydı kalır');
    }

    /**
     * Fidelio geçmiş konaklamaları (pms_legacy_stays): ham kayıtla aynı partide yazılır; RS PMS rezervasyonu olmaz (doluluk / istatistik görmez),
     * profil kartında RS PMS konaklamalarıyla tek listede "Fidelio" etiketiyle, en yeni önce, sayfalı. Ek misafire de yazılır; RS PMS'te olan
     * kayıt kazanır; birleştirmede taşınır, anonimleştirmede silinir; ham kayıtlardan Fidelio'ya gitmeden yeniden kurulur.
     */
    public function test_fidelio_past_stays_show_on_the_profile_card_without_entering_rs_pms(): void
    {
        $this->runUntilDone('profiles');
        [$room] = $this->rooms;
        $sets = [$this->reservations(),
            $this->res('6001', -40, -37, 6, '1001', ['ROOMNUMBER' => $room, 'CURRENCY' => 'EUR', 'EXCHANGERATE' => '38', 'FOREIGNRATECODEAMOUNT' => '100', 'RATECODEAMOUNT' => '3800'],
                [['FOREIGNRATEMANUAL' => '90']]),                                                                    // EUR, ilk gece elle tutar
            $this->res('6002', -20, -18, 13, '1001'),                                                               // no-show
            $this->res('6003', -10, -8, 12, '1001', ['RESERVATIONSTATUS' => 3])];                                  // iptal
        for ($i = 0; $i < 22; $i++) {   // sayfalama: 1002'nin 22 geçmiş konaklaması
            $sets[] = $this->res((string) (6100 + $i), -100 - 3 * $i, -99 - 3 * $i, 6, '1002');
        }
        $this->source->reservations = array_merge(...$sets);
        $this->source->guests = [['RESERVATION_ID' => '6001', 'MULTIGUEST_PROFILE_ID' => '1003']];   // ek misafir (RS PMS'te rezervasyonu yok)
        $statsBefore = fn () => [ProfileStatistics::for($this->profileId('1001')), DB::table('pms_reservations')->count(), DB::table('pms_reservation_nights')->count()];
        $this->runUntilDone('reservations');

        $stay = fn (string $legacy, string $profile = '1001') => DB::table('pms_legacy_stays')->where('legacy_id', $legacy)->where('profile_legacy_id', $profile)->first();
        $s = $stay('6001');
        $this->assertSame(['checked_out', 3, 'EUR', 290.0, (string) $room, '27AGY/A', 2, 'guest', $this->profileId('1001')],
            [$s->status, (int) $s->nights, $s->currency_code, (float) $s->amount, (string) $s->room_number, $s->rate_code, (int) $s->adults, $s->role, (int) $s->profile_id]);
        $this->assertSame(['no_show', 'cancelled', 'checked_out'], [$stay('6002')->status, $stay('6003')->status, $stay('5001')->status]);
        $this->assertSame(18000.0, (float) $stay('5001')->amount, '4 gece × 4500 TL');
        $this->assertSame('TRY', $stay('5001')->currency_code);
        $this->assertSame('2001', $stay('5001')->agent_legacy_id);
        $this->assertSame(['accompanying', $this->profileId('1003')], [$stay('6001', '1003')->role, (int) $stay('6001', '1003')->profile_id]);
        $this->assertNull($stay('5002'), 'RS PMS rezervasyonu: geçmiş satırı yok');
        // RS PMS'e girmez: rezervasyon / gece yok, profil istatistiği geçmiş satırlarından toplanmaz
        $this->assertSame(0, DB::table('pms_reservations')->where('legacy_id', 'like', '6%')->count());
        $with = $statsBefore();
        DB::table('pms_legacy_stays')->update(['updated_at' => now()]);
        $saved = DB::table('pms_legacy_stays')->get()->map(fn ($r) => (array) $r)->all();
        DB::table('pms_legacy_stays')->delete();
        $this->assertSame($with, $statsBefore(), 'istatistik, doluluk ve geceler geçmiş satırından bağımsız');
        DB::table('pms_legacy_stays')->insert($saved);

        // Profil kartı: Fidelio satırları en yeni önce; iptal / no-show sayılmaz (gece —)
        $guest = Profile::query()->findOrFail($this->profileId('1001'));
        $page = $this->actingAs($this->user)->get(route('profiles.summary', $guest))->assertOk();
        $html = $page->getContent();
        preg_match_all('/data-history-source="(\w+)"\s*(?:data-history-legacy="(\d+)")?/', $html, $m);
        $this->assertSame(['fidelio', 'fidelio', 'fidelio', 'fidelio'], $m[1]);
        $this->assertSame(['5001', '6003', '6002', '6001'], $m[2]);
        $this->assertStringContainsString('data-history-total>4<', $html);
        $page->assertSee(route('profiles.fidelio-stay', [$guest, '6001']), false)->assertSee('290,00 EUR')->assertSee(__('pms.prof.legacy_stay_source'));
        // Fidelio kaydı: yalnız listedeki satır
        $this->actingAs($this->user)->get(route('profiles.fidelio-stay', [$guest, '6001']))->assertOk()->assertSee('FOREIGNRATEMANUAL');
        $this->actingAs($this->user)->get(route('profiles.fidelio-stay', [$guest, '6100']))->assertNotFound();
        // Ek misafirin kartında da görünür, RS PMS konaklamasıyla (5003, içeride) tek listede; acentenin kartında misafir satırları (ek misafir satırı ikinci kez sayılmaz)
        preg_match_all('/data-history-source="(\w+)"/', $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1003')))->getContent(), $m);
        $this->assertSame(['rs', 'fidelio'], $m[1]);
        $agent = $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('2001')))->getContent();
        $this->assertSame(1, substr_count($agent, 'data-history-legacy="6001"'));
        // Sayfalama: 22 Fidelio + RS PMS satırları; 2. sayfa daha eski
        $p1 = $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1002')))->getContent();
        $this->assertSame(20, substr_count($p1, 'data-history-source='));
        $this->assertStringContainsString('data-detail-link', $p1);
        $p2 = $this->actingAs($this->user)->get(route('profiles.summary', [$this->profileId('1002'), 'hpage' => 2]))->getContent();
        $this->assertStringContainsString('data-history-legacy="6121"', $p2, 'en eski son sayfada');
        $this->assertStringNotContainsString('data-history-legacy="6100"', $p2);

        // RS PMS kazanır: içeride aktarılmış 5002 sonradan geçmiş olarak okunursa geçmiş satırı yazılmaz
        foreach ($this->source->reservations as &$row) {
            if ($row['RESERVATION_ID'] === '5002') {
                $row['CALCULATEDSTATUS'] = 6;
            }
        }
        unset($row);
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
        $this->assertNull($stay('5002'));
        $this->assertSame(29, DB::table('pms_legacy_stays')->count(), 'ikinci tur satır sayısını değiştirmez (5001, 5005, 5006, 6001 ×2, 6002, 6003, 22 × 1002)');

        // Ham kayıtlardan yeniden kurulur (Fidelio okunmaz)
        $reads = count($this->source->statsReads);
        DB::table('pms_legacy_stays')->delete();
        $this->artisan('pms:legacy-stays')->assertSuccessful();
        $this->assertSame(28, DB::table('pms_legacy_stays')->count(), 'ek misafir satırı ham kayıtta yok (yeniden kurulmaz), gerisi aynı');
        $this->assertSame(290.0, (float) $stay('6001')->amount);
        $this->assertSame($reads, count($this->source->statsReads));

        // Birleştirme: 1001, 1006'ya (yalnız no-show geçmişi var) birleşir, satırları taşınır; geçmiş kayıt hiçbir yoldan silinmez
        $keep = Profile::query()->findOrFail($this->profileId('1006'));
        app(ProfileMergeService::class)->merge($keep, $guest, null);
        $this->assertSame(5, DB::table('pms_legacy_stays')->where('profile_id', $keep->id)->count(), '4 taşınan + kendi no-show satırı');
        $this->assertStringContainsString('data-history-legacy="6001"', $this->actingAs($this->user)->get(route('profiles.summary', $keep))->getContent());
        $this->artisan('pms:legacy-stays')->assertSuccessful();
        $this->assertSame(28, DB::table('pms_legacy_stays')->count(), 'birleştirme ve yeniden kurma satır kaybettirmez');
        $this->assertSame(5, DB::table('pms_legacy_stays')->where('profile_id', $keep->id)->count());
    }

    /**
     * Geçmiş konaklama incelemesi (Yazılımcı 3): durum aktarımla aynı kuraldan (metin / RESERVATIONSTATUS); Fidelio'da misafiri değişen
     * rezervasyonun eski misafir satırı kalkar; çok odalıda oda sayısı ve bütün odaların tutarı; Fidelio'da birleşmiş profil, RS PMS'te
     * açılmış acentaya birleşen Fidelio acentası, asıl + ek misafir birleşmesi; ham kaydı silinmiş satırda "Fidelio kaydı" bağlantısı yok.
     */
    public function test_fidelio_past_stays_review_fixes(): void
    {
        $this->runUntilDone('profiles');
        $this->only(
            $this->res('6401', -30, -28, 5, '1001', ['RESERVATIONSTATUS' => 3, 'CALCULATEDSTATUSTEXT' => 'CANCELLED']),   // çıkmış kodu, iptal
            $this->res('6402', -27, -25, 6, '1001', ['CALCULATEDSTATUSTEXT' => 'NO SHOW']),                                 // çıkmış kodu, no-show
            $this->res('6403', -24, -22, 1, '1001', ['RESERVATIONSTATUS' => 3]),                                            // kesimden önce, iptal
            $this->res('6404', 5, 7, 0, '1001', ['RESERVATIONSTATUS' => 3]),                                                // kesimden sonra, iptal
            $this->res('6301', -20, -18, 6, '1001'),                                                                         // misafiri sonra değişecek
            $this->res('6501', -15, -13, 6, '1006', ['NOOFROOMS' => 3]),                                                     // çok odalı
            $this->res('6601', -12, -10, 6, '1008'),                                                                         // Fidelio'da birleşecek
            $this->res('6701', -9, -7, 6, '1004'),                                                                           // ek misafiri 1003
            $this->res('6801', -6, -4, 6, '1006'),                                                                           // ek misafiri 1009
            $this->res('6901', 10, 12, 0, '1004'),                                                                           // RS PMS konaklaması (istek / not)
        );
        $this->source->guests = [['RESERVATION_ID' => '6701', 'MULTIGUEST_PROFILE_ID' => '1003'], ['RESERVATION_ID' => '6801', 'MULTIGUEST_PROFILE_ID' => '1009']];
        $this->runUntilDone('reservations');
        $status = fn (string $legacy) => DB::table('pms_legacy_stays')->where('legacy_id', $legacy)->where('role', 'guest')->value('status');
        // 1) Durum: aktarımın kuralı (FidelioImporter::statusCalc)
        $this->assertSame(['cancelled', 'no_show', 'cancelled', 'cancelled'], [$status('6401'), $status('6402'), $status('6403'), $status('6404')]);
        // Çok odalı: 3 oda, tutar bütün odalar (2 gece × 4500 × 3)
        $multi = DB::table('pms_legacy_stays')->where('legacy_id', '6501')->first();
        $this->assertSame([3, 27000.0], [(int) $multi->rooms, (float) $multi->amount]);
        $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1006')))->assertOk()->assertSee(__('pms.prof.legacy_stay_rooms', ['n' => 3]));

        // 2) Fidelio'da 6301'in misafiri 1001 → 1002: eski misafirin satırı silinmez ama "replaced" olur (kartında görünmez), acenta kartında bir kez
        foreach ($this->source->reservations as &$row) {
            if ($row['RESERVATION_ID'] === '6301') {
                $row['PROFILE_ID'] = '1002';
            }
        }
        unset($row);
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
        $this->assertSame(['1002'], DB::table('pms_legacy_stays')->where('legacy_id', '6301')->where('role', 'guest')->pluck('profile_legacy_id')->all());
        $this->assertSame('replaced', DB::table('pms_legacy_stays')->where('legacy_id', '6301')->where('profile_legacy_id', '1001')->value('role'));
        $this->assertStringNotContainsString('data-history-legacy="6301"', $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1001')))->getContent());
        $old = Profile::query()->findOrFail($this->profileId('1001'));
        $this->actingAs($this->user)->get(route('profiles.fidelio-stay', [$old, '6301']))->assertNotFound();
        $this->assertSame(1, substr_count($this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('2001')))->getContent(), 'data-history-legacy="6301"'));
        $this->artisan('pms:legacy-stays')->assertSuccessful();
        $this->assertSame(['1002'], DB::table('pms_legacy_stays')->where('legacy_id', '6301')->where('role', 'guest')->pluck('profile_legacy_id')->all(), 'yeniden kurma da tek misafir');

        // 3) Fidelio'da birleşmiş profil (aktarım merged_into_id yazar, satırı taşımaz): kalan profilin kartında
        DB::table('pms_profiles')->where('id', $this->profileId('1008'))->update(['merged_into_id' => $this->profileId('1007'), 'status' => 'merged']);
        $this->assertStringContainsString('data-history-legacy="6601"', $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1007')))->getContent());

        // 4) RS PMS'te açılmış acentaya Fidelio acentası birleşir: geçmiş kaybolmaz
        $agent = Profile::query()->create(['property_id' => $this->property, 'type' => 'travel_agent', 'last_name' => 'YENI ACENTA', 'display_name' => 'YENI ACENTA', 'status' => 'active']);
        app(ProfileMergeService::class)->merge($agent, Profile::query()->findOrFail($this->profileId('2001')), null);
        $this->assertStringContainsString('data-history-legacy="6301"', $this->actingAs($this->user)->get(route('profiles.summary', $agent))->getContent());

        // 5) Asıl misafir (1004) ile ek misafiri (1003) birleşir: iki satır da kalır (silinmez), kartta bir satır (misafir satırı)
        $keep = Profile::query()->findOrFail($this->profileId('1004'));
        app(ProfileMergeService::class)->merge($keep, Profile::query()->findOrFail($this->profileId('1003')), null);
        $this->assertSame(['accompanying', 'guest'], DB::table('pms_legacy_stays')->where('legacy_id', '6701')->where('profile_id', $keep->id)->orderBy('role')->pluck('role')->all());
        $this->assertSame(1, substr_count($this->actingAs($this->user)->get(route('profiles.summary', $keep))->getContent(), 'data-history-legacy="6701"'));

        // 7) Ham kaydı olmayan satır (ör. önceki sürümde silinmiş): satır görünür, "Fidelio kaydı" bağlantısı yok
        DB::table('pms_legacy_raw_records')->where('entity', 'reservations')->where('legacy_id', '6801')->delete();
        $this->assertNull(LegacyRawRecords::get($this->property, 'reservations', '6801'));
        $card = $this->actingAs($this->user)->get(route('profiles.summary', $this->profileId('1009')))->getContent();
        $this->assertStringContainsString('data-history-legacy="6801"', $card);
        $this->assertStringNotContainsString(route('profiles.fidelio-stay', [$this->profileId('1009'), '6801']), $card);
        $this->artisan('pms:legacy-stays')->assertSuccessful();
        $this->assertSame(['1006', '1009'], DB::table('pms_legacy_stays')->where('legacy_id', '6801')->orderBy('profile_legacy_id')->pluck('profile_legacy_id')->all(), 'yeniden kurma satır silmez');

        // 8) RS PMS konaklamasının trace / misafir isteği, özel isteği ve notları geçmiş listesinde
        $res = (int) DB::table('pms_reservations')->where('legacy_id', '6901')->value('id');
        $this->assertGreaterThan(0, $res);
        DB::table('pms_traces')->insert(['property_id' => $this->property, 'traceable_type' => Reservation::class, 'traceable_id' => $res, 'department' => 'housekeeping',
            'trace_date' => $this->bd, 'message' => 'Sert yastık istedi', 'created_at' => now(), 'updated_at' => now()]);
        $sr = DB::table('pms_special_requests')->insertGetId(['property_id' => $this->property, 'code' => 'QUIET', 'name' => 'Sessiz oda', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_reservation_special_requests')->insert(['reservation_id' => $res, 'special_request_id' => $sr, 'note' => 'asansörden uzak', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_notes')->insert(['property_id' => $this->property, 'notable_type' => Reservation::class, 'notable_id' => $res, 'note' => 'Glutensiz kahvaltı',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_reservations')->where('id', $res)->update(['guest_comments' => 'Geç çıkış sordu']);
        $page = $this->actingAs($this->user)->get(route('profiles.summary', $keep))->assertOk();
        $page->assertSee('data-history-extras="'.$res.'"', false)->assertSee(__('pms.prof.history_traces'))->assertSee('Sert yastık istedi')
            ->assertSee(__('pms.prof.history_requests'))->assertSee('Sessiz oda (asansörden uzak)')->assertSee(__('pms.prof.history_notes'))
            ->assertSee('Geç çıkış sordu')->assertSee('Glutensiz kahvaltı');
        app()->setLocale('en');
        $this->actingAs($this->user)->get(route('profiles.summary', $keep))->assertSee('Traces / requests')->assertSee('Special requests');
        app()->setLocale('tr');
    }

    private function profileId(string $legacy): int
    {
        return (int) DB::table('pms_profiles')->where('legacy_id', $legacy)->value('id');
    }

    /** Yalnız yeni rezervasyonlar: rehearsal satırları olmadan. */
    private function only(array ...$sets): void
    {
        $this->source->reservations = array_merge(...$sets);
    }

    private function liveRun(array ...$sets): array
    {
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $this->source->live = array_merge(...$sets);
        $this->source->reservations = array_merge($this->source->reservations, $this->source->live);

        return app(LiveSyncService::class)->run($this->property, $this->user->id);
    }

    private function state(string ...$ids): array
    {
        return DB::table('pms_reservations as r')->leftJoin('pms_rooms as m', 'm.id', '=', 'r.room_id')->whereIn('r.legacy_id', $ids)->orderBy('r.legacy_id')
            ->get(['r.legacy_id', 'r.status', 'm.number', 'r.share_group_id'])->map(fn ($r) => $r->legacy_id.':'.$r->status.':'.($r->number ?? '-'))->all();
    }

    private function failures(): array
    {
        return DB::table('pms_migration_changes')->whereIn('result', ['failed', 'waiting'])->orderBy('id')->get(['legacy_id', 'field', 'note'])
            ->map(fn ($c) => $c->legacy_id.' '.$c->field.' '.MigrationNote::render((string) $c->note))->all();
    }

    /**
     * SHARENUMBER boşken aynı oda / aynı gece iki etkin rezervasyon (canlı veri: gerçek ortak odaların hepsi işaretli; işaretsizlerin hepsi
     * günübirlik). Parti aktarımı ikisini de yazar; canlı eşitleme günübirliği oda dolu saymaz, gerçek çakışmada kaydı düşürmez: oda
     * boşalana dek "oda dolu" diye bekletir, boşalınca aktarır.
     */
    public function test_same_room_same_night_without_share_number_and_day_use(): void
    {
        $this->runUntilDone('profiles');
        [$room, $room2, $room3, $room4, $room5] = $this->rooms;
        // A: parti aktarımı, iki içerideki, aynı oda, SHARENUMBER yok: ikisi de yazılır, hata yok (bugünkü davranış; uyarı yok)
        $this->only($this->res('7001', -1, 2, 3, '1001', ['ROOMNUMBER' => $room]), $this->res('7002', -1, 2, 3, '1002', ['ROOMNUMBER' => $room]));
        $this->runUntilDone('reservations');
        $this->assertSame(["7001:in_house:{$room}", "7002:in_house:{$room}"], $this->state('7001', '7002'));
        $this->assertSame(0, DB::table('pms_legacy_import_errors')->count());
        // ... ama sessiz değil: partinin sonucunda uyarı + sayı, mutabakatta liste (oda, geceler, iki onay numarası); engel yok
        $stats = app(FidelioImporter::class)->importFrom('reservations', $this->property, array_merge($this->res('7001', -1, 2, 3, '1001', ['ROOMNUMBER' => $room]),
            $this->res('7002', -1, 2, 3, '1002', ['ROOMNUMBER' => $room])), 'test:double');
        $conf = fn (string $legacy) => (string) DB::table('pms_reservations')->where('legacy_id', $legacy)->value('confirmation_number');
        $this->assertSame([1, [['room' => (string) $room, 'from' => $this->bd, 'to' => $this->d(1), 'nights' => 2, 'a' => $conf('7001'), 'b' => $conf('7002')]]],
            [$stats['double_booked'], $stats['double_booked_list']]);
        $double = fn () => array_values(array_filter(app(ReconciliationService::class)->run($this->property, $this->bd)['lines'], fn ($l) => $l['section'] === 'double'));
        $this->assertSame([(string) $room], array_column($double(), 'ref'));
        $this->assertStringContainsString($conf('7001').' ', $double()[0]['detail']);
        $this->assertStringContainsString($conf('7002'), $double()[0]['detail']);
        $this->actingAs($this->user)->get(route('migration.reconciliation', ['date' => $this->bd]))->assertOk()->assertSee('data-recon-section="double"', false);

        // B: canlı eşitleme, dolu odaya yeni içerideki: yazılmaz, "oda dolu" (her turda yeniden denenir); oda boşalınca aktarılır
        $b1 = $this->res('7003', -1, 2, 3, '1003', ['ROOMNUMBER' => $room2]);
        $b2 = $this->res('7004', 0, 2, 3, '1004', ['ROOMNUMBER' => $room2]);
        $this->liveRun($b1);
        $this->liveRun($b1, $b2);
        $this->assertSame(["7003:in_house:{$room2}"], $this->state('7003', '7004'));
        $this->assertStringContainsString('7004 status Room occupied', implode('|', $this->failures()));
        // Oda dolu: hata değil "oda bekliyor"; her turda yeniden denenir, hata sayacı şişmez, kayıt başına tek satır (×n)
        $again = $this->liveRun($b1, $b2);
        $this->assertSame([0, 1], [$again['failed'], $again['waiting']]);
        $wait = DB::table('pms_migration_changes')->where('legacy_id', '7004')->where('result', 'waiting')->get();
        $this->assertSame([1, 2], [$wait->count(), (int) $wait->first()->repeat_count]);
        $this->assertSame(0, DB::table('pms_migration_changes')->where('legacy_id', '7004')->where('result', 'failed')->count());
        $this->actingAs($this->user)->get(route('setup.migration'))->assertOk()->assertSee(__('pms.migration.counter_waiting', ['count' => 1]));
        $this->liveRun($this->res('7003', -1, 0, 6, '1003', ['ROOMNUMBER' => $room2]), $b2);   // 7003 çıktı
        $this->assertSame(["7003:checked_out:{$room2}", "7004:in_house:{$room2}"], $this->state('7003', '7004'), 'kayıt kaybolmaz');

        // C: günübirlik içeride; aynı gün aynı odaya konaklayan beklenenden giriş (oda 3) ya da yeni içerideki (oda 5) olarak gelir
        $day = fn (string $id, string $p, int $calc = 8, ?string $r = null) => $this->res($id, 0, 1, $calc, $p, ['ROOMNUMBER' => $r ?? $room3, 'DEPARTUREDATE' => $this->d(0)]);
        $this->liveRun($day('7005', '1005'), $this->res('7011', 0, 2, 0, '1007', ['ROOMNUMBER' => $room3]), $day('7013', '1002', 8, $room5));
        $stats = $this->liveRun($day('7005', '1005'), $this->res('7011', 0, 2, 3, '1007', ['ROOMNUMBER' => $room3]), $day('7013', '1002', 8, $room5),
            $this->res('7006', 0, 2, 3, '1006', ['ROOMNUMBER' => $room5]));
        $this->assertSame(0, $stats['failed'], json_encode($this->failures()));
        $this->assertSame(["7005:in_house:{$room3}", "7006:in_house:{$room5}", "7011:in_house:{$room3}", "7013:in_house:{$room5}"], $this->state('7005', '7006', '7011', '7013'));
        $this->assertSame([(string) $room], array_column($double(), 'ref'), 'günübirlik + konaklayan uyarı değil');

        // D: aynı odada üç günübirlik (ayrı turlarda), sonra konaklayanın odasına günübirlik girişi
        $this->liveRun($day('7008', '1008', 8, $room4));
        $this->liveRun($day('7008', '1008', 8, $room4), $day('7009', '1009', 8, $room4), $day('7012', '1004', 7, $room3));
        $stats = $this->liveRun($day('7008', '1008', 8, $room4), $day('7009', '1009', 8, $room4), $day('7010', '1001', 8, $room4), $day('7012', '1004', 8, $room3));
        $this->assertSame(0, $stats['failed'], json_encode($this->failures()));
        $this->assertSame(["7008:in_house:{$room4}", "7009:in_house:{$room4}", "7010:in_house:{$room4}", "7012:in_house:{$room3}"], $this->state('7008', '7009', '7010', '7012'));

        // Çıkış: odada içeride başka misafir varken oda dolu kalır, şimdiki misafir ona geçer; son çıkan boşaltır. İki sıra:
        // oda 3: önce günübirlikler (7005, 7012), sonra konaklayan (7011); oda 5: önce konaklayan (7006), sonra günübirlik (7013)
        $roomRow = fn (string $n) => DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $n)->first(['fo_status', 'current_reservation_id']);
        $resId = fn (string $legacy) => (int) DB::table('pms_reservations')->where('legacy_id', $legacy)->value('id');
        $out = fn (string $id, string $p, ?string $r, int $from = 0, int $to = 1, array $extra = []) => $this->res($id, $from, $to, 6, $p, ['ROOMNUMBER' => $r] + $extra);
        $stay3 = $this->res('7011', 0, 2, 3, '1007', ['ROOMNUMBER' => $room3]);
        $stay5 = $this->res('7006', 0, 2, 3, '1006', ['ROOMNUMBER' => $room5]);
        $dayOut = fn (string $id, string $p, string $r) => $out($id, $p, $r, 0, 1, ['DEPARTUREDATE' => $this->d(0)]);
        $this->liveRun($dayOut('7005', '1005', $room3), $dayOut('7012', '1004', $room3), $stay3, $day('7013', '1002', 8, $room5), $out('7006', '1006', $room5, 0, 2));
        $this->assertSame(['occupied', $resId('7011')], [$roomRow($room3)->fo_status, (int) $roomRow($room3)->current_reservation_id], 'günübirlikler çıktı, konaklayan içeride');
        $this->assertSame(['occupied', $resId('7013')], [$roomRow($room5)->fo_status, (int) $roomRow($room5)->current_reservation_id], 'konaklayan çıktı, günübirlik içeride');
        $this->liveRun($out('7011', '1007', $room3, 0, 2), $dayOut('7013', '1002', $room5));
        $this->assertSame(['vacant', null], [$roomRow($room3)->fo_status, $roomRow($room3)->current_reservation_id], 'son çıkan boşaltır');
        $this->assertSame(['vacant', null], [$roomRow($room5)->fo_status, $roomRow($room5)->current_reservation_id]);

        // İstisna yalnız eşitlemede: ekrandan (ve ekranla aynı servisi kullanan blok girişinden) günübirlik içerideyken odaya giriş yapılamaz
        $this->liveRun($day('7014', '1008', 8, $room3));
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'EMF')->value('id');
        $walk = Reservation::query()->findOrFail($this->reservation($type, $this->rateCodeId(), $this->bd, 1));
        DB::table('pms_reservations')->where('id', $walk->id)->update(['room_id' => DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $room3)->value('id')]);
        try {
            app(ReservationService::class)->checkIn($walk->fresh(), $this->user->id);
            $this->fail('ekrandan dolu odaya giriş yapılmamalı');
        } catch (ReservationException $e) {
            $this->assertStringContainsString((string) $room3, $e->getMessage());
        }
        $this->assertSame('confirmed', $walk->fresh()->status);
        // Ekran isteği (HTTP) ve günübirlik bir rezervasyonla da aynı: istisna yalnız SyncContext içinde (kiosk / API girişi yok; hepsi bu servisten)
        DB::table('pms_reservations')->where('id', $walk->id)->update(['is_day_use' => true]);
        $this->actingAs($this->user)->post(route('reservations.check-in', $walk->id))->assertSessionHas('error');
        $this->assertSame('confirmed', $walk->fresh()->status);
        $this->assertFalse(SyncContext::syncing());

        // Uyarı yalnız konaklayan + konaklayan, gelecek / içeride: günübirlik + konaklayan (oda 3, 5), paylaşım grubu (oda 4), çıkmış (oda 2) yok
        $this->assertSame([(string) $room], array_column($double(), 'ref'));
    }

    /** Gece başına SHARENUMBER (canlı veri: oda-gecesi kimliği). */
    private function nightly(array $numbers): array
    {
        return array_map(fn ($n) => ['SHARENUMBER' => (string) $n], $numbers);
    }

    private function group(string $id): ?int
    {
        $g = DB::table('pms_reservations')->where('legacy_id', $id)->value('share_group_id');

        return $g === null ? null : (int) $g;
    }

    private function reimport(array ...$sets): void
    {
        $this->source->reservations = array_merge(...$sets);
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
    }

    /**
     * SHARENUMBER gece başınadır: rezervasyonun bütün gecelerindeki numaralardan biri ortaksa aynı grup (geliş günleri farklı da olsa);
     * sonraki partide gelen ilk gelenin grubuna katılır, zincirde gruplar birleşir; RS PMS'te elle kurulan / çözülen paylaşım ezilmez;
     * canlı eşitlemede ortağın odası dolu sayılmaz.
     */
    public function test_share_numbers_are_per_night_join_across_batches_merge_chains_and_keep_manual_changes(): void
    {
        $this->runUntilDone('profiles');
        [$r1, $r2, $r3] = $this->rooms;
        $a = $this->res('7101', -1, 2, 3, '1001', ['ROOMNUMBER' => $r1], $this->nightly([501, 502, 503]));
        $b = $this->res('7102', 0, 2, 3, '1002', ['ROOMNUMBER' => $r1], $this->nightly([502, 503]));   // bir gün sonra geldi
        $c = $this->res('7103', 2, 4, 0, '1003', ['ROOMNUMBER' => $r2], $this->nightly([601, 602]));
        $d = $this->res('7104', 4, 6, 0, '1004', ['ROOMNUMBER' => $r2], $this->nightly([603, 604]));
        $e = $this->res('7105', 3, 5, 0, '1005', ['ROOMNUMBER' => $r2], $this->nightly([602, 603]));   // C ile D'yi bağlar
        $f = $this->res('7106', 2, 4, 0, '1006');                                                       // numarasız

        $this->reimport($a, $c, $d, $f);
        $this->assertSame(FidelioImporter::SHARE_OFFSET + 501, $this->group('7101'));
        $this->assertNotSame($this->group('7103'), $this->group('7104'));
        $this->reimport($a, $b, $c, $d, $e, $f);
        $this->assertSame($this->group('7101'), $this->group('7102'), 'sonra gelen ilk gelenin grubuna katılır');
        $this->assertSame([FidelioImporter::SHARE_OFFSET + 601], array_values(array_unique([$this->group('7103'), $this->group('7104'), $this->group('7105')])), 'zincir birleşir');
        $this->assertNull($this->group('7106'));

        // RS PMS'te elle: F C'nin grubuna katılır, E paylaşımdan çıkarılır; yeniden aktarım ikisini de ezmez
        $res = app(ReservationService::class);
        $res->share(Reservation::query()->where('legacy_id', '7106')->firstOrFail(), Reservation::query()->where('legacy_id', '7103')->firstOrFail(), $this->user->id);
        $res->unshare(Reservation::query()->where('legacy_id', '7105')->firstOrFail(), $this->user->id);
        $this->reimport($a, $b, $c, $d, $e, $f);
        $this->assertNull($this->group('7105'), 'elle çözülen paylaşım kalır');
        $this->assertSame($this->group('7103'), $this->group('7106'), 'elle kurulan paylaşım kalır');

        // Canlı eşitleme: ortak numaralı yeni içerideki, ortağının odasına "oda dolu" almadan girer
        $g = $this->res('7107', -1, 2, 3, '1007', ['ROOMNUMBER' => $r3], $this->nightly([701, 702, 703]));
        $this->reimport($a, $b, $c, $d, $e, $f, $g);
        $stats = $this->liveRun($g, $this->res('7108', 0, 2, 3, '1008', ['ROOMNUMBER' => $r3], $this->nightly([702, 703])));
        $this->assertSame(0, $stats['failed'], json_encode($this->failures()));
        $this->assertSame($this->group('7107'), $this->group('7108'));
        $this->assertSame(["7107:in_house:{$r3}", "7108:in_house:{$r3}"], $this->state('7107', '7108'));

        // Elle iptal edilmiş (aktarımın dokunmadığı) kayıt eşleme yazmaz, grup birleştirmez: D'nin yeni numarası 7101'inkine bağlansa da
        $dId = (int) DB::table('pms_reservations')->where('legacy_id', '7104')->value('id');
        DB::table('pms_reservations')->where('id', $dId)->update(['status' => 'cancelled']);
        DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $dId, 'from_status' => 'confirmed', 'to_status' => 'cancelled', 'source' => 'manual',
            'business_date' => $this->bd, 'user_id' => $this->user->id, 'created_at' => now()]);
        $groupsBefore = [$this->group('7101'), $this->group('7103')];
        $this->reimport($a, $b, $c, $this->res('7104', 4, 6, 0, '1004', ['ROOMNUMBER' => $r2], $this->nightly([603, 501])), $e, $f, $g);
        $this->assertSame($groupsBefore, [$this->group('7101'), $this->group('7103')], 'atlanan kayıt grupları birleştirmedi');
    }

    /** Paylaşım yalnız bazı gecelerdeyse (biri erken çıkar / geç gelir) müsaitlik gece gece doğru: ortak gecede tek oda, kalanında kendi odası. */
    public function test_partial_share_counts_one_room_only_on_shared_nights(): void
    {
        $this->runUntilDone('profiles');
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'EMF')->value('id');
        $sold = fn () => array_map(fn ($d) => (int) DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', $d)->value('sold_definite'),
            [$this->d(10), $this->d(11), $this->d(12), $this->d(13)]);
        [, , , $r4] = $this->rooms;
        $this->reimport([]);
        $base = $sold();
        // Kısa olan (B, iki gece) önce aktarılır (küçük id), uzun olan (A, üç gece) sonra; ikisi de 1. ve 2. gecede ortak
        $b = $this->res('7202', 10, 12, 0, '1002', ['ROOMNUMBER' => $r4], $this->nightly([801, 802]));
        $a = $this->res('7201', 10, 13, 0, '1001', ['ROOMNUMBER' => $r4], $this->nightly([801, 802, 803]));
        $this->reimport($b);
        $this->reimport($b, $a);
        $this->assertSame($this->group('7201'), $this->group('7202'));
        $this->assertSame([$base[0] + 1, $base[1] + 1, $base[2] + 1, $base[3]], $sold(), 'ortak gecede tek oda, A\'nın son gecesinde de bir oda');
        // B erken çıkar (tek gece): 2. gece de yalnız A
        $this->reimport($this->res('7202', 10, 11, 0, '1002', ['ROOMNUMBER' => $r4], $this->nightly([801])), $a);
        $this->assertSame([$base[0] + 1, $base[1] + 1, $base[2] + 1, $base[3]], $sold());
    }

    /**
     * Yerel birimi tutmayan rezervasyonun devri aktarılmaz; atlanan tutar para birimine göre ayrı toplamda ve sayısıyla raporlanır
     * (sonuç, panel, komut, mutabakat). "Fidelio = aktarılan" eşitliği atlananı gizlemez (Yazılımcı 1 incelemesi, bulgu 1).
     */
    public function test_skipped_opening_balance_is_reported_by_currency_and_in_reconciliation(): void
    {
        $this->runUntilDone('profiles');
        $this->runUntilDone('reservations');
        $p = fn (int $id, string $res, string $amount, string $base) => ['POSTING_ID' => $id, 'POSTING_RES_ID' => $res, 'POSTING_WINDOW_ID' => 1, 'POSTING_DC_NUMBER' => '100',
            'CDT' => 1, 'POSTING_SUMUPAMOUNT' => $amount, 'POSTING_LEDGERSTATUS' => 0, 'POSTING_DATE' => $this->d(-1), 'BASECURRENCY' => $base];
        $this->source->postings = [$p(1, '5002', '300', 'TRL'), $p(2, '5003', '500', 'XYZ'), $p(3, '5003', '40', 'TRL')];
        $b = $this->sync->balances($this->property, $this->user->id);
        $this->assertSame([300.0, 300.0, 1, ['TRY' => 40.0, 'XYZ' => 500.0]],
            [(float) $b['fidelio_balance'], (float) $b['imported_balance'], $b['skipped_reservations'], $b['fidelio_balance_skipped']]);

        $this->actingAs($this->user)->get('/settings/fidelio-import')->assertOk()
            ->assertSee('data-balances-skipped="1"', false)->assertSee('TRY 40,00, XYZ 500,00');

        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        $rec = app(ReconciliationService::class)->run($this->property, $this->bd);
        $lines = array_values(array_filter($rec['lines'], fn ($l) => $l['section'] === 'balances' && $l['kind'] === 'diff'));
        $this->assertCount(1, $lines, json_encode($lines, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('#5003', $lines[0]['ref']);
        // Karışık birimli rezervasyon: yerel birimli satır otelin koduyla (TRL → TRY), panelle aynı (Yazılımcı 3 bulgu 3)
        $this->assertStringContainsString('TRY 40,00, XYZ 500,00', $lines[0]['detail']);
        $this->assertStringContainsString(__('pms.recon.balance_skipped', ['amounts' => 'TRY 40,00, XYZ 500,00']), $lines[0]['detail']);

        // RS PMS'te elle girilmiş bakiye: satır kapanmaz, "kontrol edin" der, RS PMS bakiyesini yazar (Yazılımcı 3 bulgu 1)
        DB::table('pms_folios')->where('reservation_id', DB::table('pms_reservations')->where('legacy_id', '5003')->value('id'))->update(['balance' => 25]);
        $balanceLines = fn () => array_values(array_filter(app(ReconciliationService::class)->run($this->property, $this->bd)['lines'],
            fn ($l) => $l['section'] === 'balances' && $l['kind'] === 'diff'));
        $lines = $balanceLines();
        $this->assertCount(1, $lines);
        $this->assertSame(__('pms.recon.balance_skipped_entered', ['amounts' => 'TRY 40,00, XYZ 500,00', 'rs' => '25,00']), $lines[0]['detail']);

        // Önceki aktarımda devri yazılmış rezervasyon sonra birim uyuşmazlığına düşerse ayrı sayılır (Yazılımcı 3 bulgu 4)
        $this->source->postings = [$p(1, '5002', '300', 'XYZ'), $p(2, '5003', '500', 'XYZ'), $p(3, '5003', '40', 'TRL')];
        $b = $this->sync->balances($this->property, $this->user->id);
        $this->assertSame([2, 1, ['TRY' => 40.0, 'XYZ' => 800.0]], [$b['skipped_reservations'], $b['skipped_posted_before'], $b['fidelio_balance_skipped']]);
        $this->actingAs($this->user)->get('/settings/fidelio-import')->assertOk()->assertSee(__('pms.fidelio_sync.balances_skipped_posted', ['n' => 1]));
        $this->assertStringContainsString('300,00', collect($balanceLines())->firstWhere(fn ($l) => str_contains($l['ref'], '#5002'))['detail'] ?? '');

        // Günün hareketleri: yerel birimi tutmayan tek satır karşılaştırmayı durdurmaz; birimiyle ayrı fark satırı, kalan karşılaştırılır
        $this->source->postings = [array_merge($p(11, '5002', '30', 'TRL'), ['POSTING_DATE' => $this->bd, 'ROOMNUMBER' => '771']),
            array_merge($p(12, '5003', '70', 'XYZ'), ['POSTING_DATE' => $this->bd, 'ROOMNUMBER' => '772'])];
        $rec = app(ReconciliationService::class)->run($this->property, $this->bd);
        $revenue = array_values(array_filter($rec['lines'], fn ($l) => $l['section'] === 'revenue'));
        $this->assertSame(['diff', 'info'], array_column($revenue, 'kind'), json_encode($revenue, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['772', __('pms.recon.posting_skipped', ['dc' => '100', 'amount' => 'XYZ 70,00'])], [$revenue[0]['ref'], $revenue[0]['detail']]);
        $this->assertStringContainsString('30,00', $revenue[1]['detail']);   // kalan (TL) satır karşılaştırıldı
    }

    private function rateCodeId(): int
    {
        return (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', '27AGY/A')->value('id');
    }

    public function test_release_two_rehearsal_from_profiles_to_reconciliation_twice(): void
    {
        $this->assertCount(6, $this->rooms);
        MigrationSettings::for($this->property)->update(['mode' => 'shadow'], null);

        // 1. Profiller
        $this->runUntilDone('profiles');
        $this->assertSame(count($this->source->profiles ?? $this->profiles()), DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count());

        // 2. Rezervasyonlar
        $this->runUntilDone('reservations');
        $exp = $this->expected();
        $this->assertSame($exp, $this->actual(), 'rezervasyon / gece / tutar kaynakla aynı değil');
        $statuses = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->orderBy('legacy_id')->pluck('status', 'legacy_id')->all();
        $this->assertSame(['5002' => 'in_house', '5003' => 'in_house', '5004' => 'confirmed', '5007' => 'in_house', '5008' => 'in_house',
            '5009' => 'confirmed', '5009-2' => 'confirmed', '5011' => 'confirmed'], $statuses);
        $kids = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.legacy_id', '5002')
            ->first(['n.children', 'n.child_band_1', 'n.child_band_2', 'n.child_band_3', 'n.child_other']);
        $this->assertSame([3, 1, 1, 0], [(int) $kids->children, (int) $kids->child_band_1, (int) $kids->child_band_2, (int) $kids->child_band_3]);
        $share = DB::table('pms_reservations')->whereIn('legacy_id', ['5007', '5008'])->pluck('share_group_id')->unique()->values()->all();
        $this->assertSame([FidelioImporter::SHARE_OFFSET + 771], array_map('intval', $share), 'paylaşımlı oda tek grupta, Fidelio aralığında');
        $this->assertSame(['5010'], DB::table('pms_legacy_import_errors')->distinct()->pluck('legacy_id')->all(), 'yalnız eksik kodlu rezervasyon hatalı');
        // Bulgu: eksik kod hatası kodu göstermeli (önceden SafeError tırnak içini "'…'" diye maskeliyordu)
        $error = MigrationNote::render((string) DB::table('pms_legacy_import_errors')->where('legacy_id', '5010')->value('error'));
        $this->assertStringContainsString('DAV CASINO', $error);
        $this->assertStringContainsString('CAS', $error);
        $this->assertEqualsCanonicalizing(['rate_codes:DAV CASINO', 'source_codes:CAS'],
            LegacyMissingCodes::pending($this->property)->map(fn ($m) => $m->kind.':'.$m->code)->all());

        // 3. Devir bakiyesi
        $b = $this->sync->balances($this->property, $this->user->id);
        $this->assertSame([], $b['errors'] ?? [], json_encode($b));
        $this->assertSame($b['fidelio_balance'], $b['imported_balance'], json_encode($b));
        // kaynak: 4500 + 850.50 − 2000 − 150 + 250 (5002) + 9240 − 3410 (5003) + 4500 (5007) + 300 (5008); kapanmış defter sayılmaz
        $this->assertSame(14080.5, round((float) $b['fidelio_balance'], 2));
        $first = $this->snapshot();
        $this->assertSame(14080.5, $first['balance'], 'folyo bakiyeleri toplamı');

        // 4. İkinci tur: aynı adımlar, hiçbir toplam değişmez
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->update(['status' => 'paused']);
        $this->sync->control($this->property, 'profiles', 'restart');
        $this->runUntilDone('profiles');
        $this->sync->control($this->property, 'reservations', 'restart');
        $this->runUntilDone('reservations');
        $b2 = $this->sync->balances($this->property, $this->user->id);
        $this->assertSame([0, 14080.5], [(int) $b2['posted'], round((float) $b2['imported_balance'], 2)], json_encode($b2));
        $this->assertSame($first, $this->snapshot(), 'ikinci tur bir toplamı değiştirdi');

        // 5. Canlı eşitleme (paralel dönem): yeni kayıt, uzatma, giriş, çıkış, iptal, oda değişimi
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        [, , , $r4, $r5, $r6] = $this->rooms;
        $live = array_merge(
            $this->res('5002', -1, 3, 3, '1002', ['ROOMNUMBER' => $this->rooms[0], 'CHILDREN' => 3, 'CA1' => 1, 'CA2' => 1]),   // uzatma (+1 gece)
            $this->res('5003', -2, 3, 3, '1003', ['ROOMNUMBER' => $r5, 'CURRENCY' => 'EUR', 'EXCHANGERATE' => '38.5', 'RATECODE' => '27BOOKING',
                'MARKETCODE' => 'IND', 'FOREIGNRATECODEAMOUNT' => '120', 'RATECODEAMOUNT' => '4620']),                         // oda değişimi
            $this->res('5007', -1, 0, 6, '1007', ['ROOMNUMBER' => $this->rooms[2]], $this->nightly([771])),                    // erken çıkış
            $this->res('5008', 0, 3, 3, '1008', ['ROOMNUMBER' => $this->rooms[2], 'RATECODEAMOUNT' => '0'], $this->nightly([772, 773, 774])),   // değişmedi
            $this->res('5011', 0, 2, 3, '1005', ['ROOMNUMBER' => $r4]),                                                          // giriş
            $this->res('5004', 3, 5, 12, '1004', ['RESERVATIONSTATUS' => 3, 'CURRENCY' => 'EUP', 'EXCHANGERATE' => '38.75',
                'FOREIGNRATECODEAMOUNT' => '200', 'RATECODEAMOUNT' => '7750']),                                                   // iptal
            $this->res('5012', 0, 3, 0, '1006', ['ROOMNUMBER' => $r6]),                                                          // yeni kayıt
        );
        $this->source->live = $live;
        $stats = app(LiveSyncService::class)->run($this->property, $this->user->id);
        $this->assertArrayNotHasKey('error', $stats, json_encode($stats));
        $failed = DB::table('pms_migration_changes')->where('result', 'failed')->get(['legacy_id', 'field', 'note'])->all();
        $this->assertSame([], $failed, json_encode($failed));
        $st = fn (string $id) => DB::table('pms_reservations')->where('legacy_id', $id)->first(['status', 'departure_date', 'room_id']);
        $room = fn (string $n) => (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $n)->value('id');
        $this->assertSame($this->d(3), substr((string) $st('5002')->departure_date, 0, 10), 'uzatma');
        $this->assertSame($room($r5), (int) $st('5003')->room_id, 'oda değişimi');
        $this->assertSame('checked_out', $st('5007')->status, 'çıkış');
        $this->assertSame('in_house', $st('5011')->status, 'giriş');
        $this->assertSame('cancelled', $st('5004')->status, 'iptal');
        $this->assertNotNull($st('5012'), 'yeni kayıt');
        $changes = DB::table('pms_migration_changes')->count();
        $before = $this->snapshot();
        $this->assertSame([], array_values(array_filter((array) app(LiveSyncService::class)->run($this->property, $this->user->id), fn ($v, $k) => $k === 'error', ARRAY_FILTER_USE_BOTH)));
        $this->assertSame($changes, DB::table('pms_migration_changes')->count(), 'değişmeyen ikinci eşitleme iz yazdı');
        $this->assertSame($before, $this->snapshot(), 'değişmeyen ikinci eşitleme bir toplamı değiştirdi');

        // 6. Mutabakat: kaynak canlı penceresi = eşitlenen satırlar
        $this->source->reservations = array_merge(
            array_values(array_filter($this->source->reservations, fn ($r) => ! in_array((string) $r['RESERVATION_ID'], ['5002', '5003', '5004', '5007', '5008', '5011'], true))),
            $live);
        $this->source->postings[] = ['POSTING_ID' => 20, 'POSTING_RES_ID' => '5011', 'POSTING_WINDOW_ID' => 111, 'POSTING_DC_NUMBER' => '100', 'CDT' => 1,
            'POSTING_SUMUPAMOUNT' => '0', 'POSTING_LEDGERSTATUS' => 0, 'POSTING_DATE' => $this->bd, 'BASECURRENCY' => 'TRL'];
        $rec = app(ReconciliationService::class)->run($this->property, $this->bd);
        $this->assertNull($rec['error'], (string) $rec['error']);
        $diffs = array_values(array_filter($rec['lines'], fn ($l) => $l['kind'] === 'diff' && in_array($l['section'], ['in_house', 'movements', 'balances'], true)));
        $this->assertSame([], $diffs, json_encode($diffs, JSON_UNESCAPED_UNICODE));
    }
}
