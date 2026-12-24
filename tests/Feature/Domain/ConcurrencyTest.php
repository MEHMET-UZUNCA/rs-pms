<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\ManualNoShow;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Pos\Simphony\ChargeRequest;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Eşzamanlılık (HATA-53, 64, 65, 66, 67). Yalnız MariaDB / MySQL'de çalışır (SQLite tek yazar, yarış olmaz): ayrı süreçler (pcntl_fork)
 * aynı anda aynı işi yapar. Veriler gerçekten kaydedildiği için test kendi şemasını kurar ve sonunda temizler (RefreshDatabase işlemi diğer
 * süreçlerden görünmez).
 */
class ConcurrencyTest extends TestCase
{
    private int $property;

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
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::reconnect();
            Artisan::call('migrate:fresh', ['--force' => true]);   // sonraki testler boş şemayla başlar
        }
        parent::tearDown();
    }

    /**
     * $jobs her biri ayrı süreçte, aynı anda başlar. Sonuç: 'ok' | 'refused' (beklenen iş kuralı istisnası) | 'error …'.
     *
     * @param  list<callable(): void>  $jobs
     * @return list<string>
     */
    private function race(array $jobs): array
    {
        $dir = sys_get_temp_dir().'/rs-race-'.getmypid().'-'.uniqid();
        @mkdir($dir);
        DB::disconnect();   // çocuklar kendi bağlantısını açar; ebeveynin soketi paylaşılmaz
        $start = microtime(true) + 1.0;
        $children = [];
        foreach ($jobs as $i => $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $result = 'error';
                try {
                    DB::reconnect();
                    usleep(max(0, (int) (($start - microtime(true)) * 1e6)));
                    $job();
                    $result = 'ok';
                } catch (ReservationException|PostingException|HousekeepingException) {
                    $result = 'refused';
                } catch (\Throwable $e) {
                    $result = 'error '.get_class($e).': '.$e->getMessage();
                }
                file_put_contents("$dir/$i", $result);
                posix_kill(getmypid(), SIGKILL);   // PHPUnit kapanış işleyicileri çalışmasın
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
        $results = array_map(fn ($i) => (string) @file_get_contents("$dir/$i"), array_keys($jobs));
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);

        return $results;
    }

    private function tally(array $results, string $what): int
    {
        return count(array_filter($results, fn ($r) => $r === $what));
    }

    public function test_parallel_bookings_for_last_room_only_one_saves(): void
    {
        $p = $this->property;
        $type = DB::table('pms_room_types')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'beds' => 2]);
        DB::table('pms_rooms')->insert(['property_id' => $p, 'room_type_id' => $type, 'number' => 'RACE1']);
        $rate = DB::table('pms_rate_codes')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'currency_code' => 'TRY',
            'room_transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '100')->value('id')]);
        $resType = DB::table('pms_reservation_types')->where('property_id', $p)->where('deducts_inventory', true)->value('id');
        $segment = DB::table('pms_market_segments')->where('property_id', $p)->value('id');
        $source = DB::table('pms_source_codes')->where('property_id', $p)->value('id');
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'display_name' => 'Yarış, Misafir', 'nationality_code' => 'TR']);
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($p, CarbonImmutable::parse('2027-02-06'), CarbonImmutable::parse('2027-02-06'));
        $this->assertSame(1, (int) DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', '2027-02-06')->value('available'));

        $book = fn () => app(ReservationService::class)->create(['property_id' => $p, 'profile_id' => $profile, 'room_type_id' => $type, 'rate_code_id' => $rate,
            'arrival_date' => '2027-02-06', 'departure_date' => '2027-02-07', 'adults' => 2, 'reservation_type_id' => $resType,
            'market_segment_id' => $segment, 'source_code_id' => $source, 'manual_amount' => 100]);
        $results = $this->race(array_fill(0, 6, $book));

        $this->assertSame([1, 5], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
        $row = DB::table('pms_inventory_daily')->where('room_type_id', $type)->where('date', '2027-02-06')->first();
        $real = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('n.room_type_id', $type)->where('n.stay_date', '2027-02-06')->whereIn('r.status', ['confirmed', 'in_house'])->count();
        $this->assertSame([1, 1, 0], [$real, (int) $row->sold_definite, (int) $row->available]);
    }

    public function test_parallel_invoices_for_same_folio_make_one_invoice(): void
    {
        $this->seed(DemoDataSeeder::class);
        $folio = Folio::query()->whereHas('reservation.profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->where('window', 1)->firstOrFail();
        $this->assertGreaterThan(0, app(InvoiceService::class)->pending($folio)->count());

        $issue = fn () => app(InvoiceService::class)->issue(Folio::query()->findOrFail($folio->id), ['name' => 'Yılmaz Ahmet'], null, true);
        $results = $this->race([$issue, $issue, $issue]);

        $this->assertSame([1, 2], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
        $this->assertSame(1, DB::table('pms_invoices')->where('folio_id', $folio->id)->count());
        $this->assertSame(0, DB::table('pms_postings')->where('folio_id', $folio->id)->whereNotNull('invoice_id')
            ->where('invoice_id', '<>', DB::table('pms_invoices')->where('folio_id', $folio->id)->value('id'))->count());
    }

    public function test_parallel_first_postings_open_one_shift_and_close_waits_for_payments(): void
    {
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'YARIS', 'name' => 'Yarış', 'email' => 'yaris@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $p = $this->property;
        app(CashierService::class)->cashier($p, $user);

        // HATA-66: dört eşzamanlı ilk kayıt → tek açık vardiya
        $open = fn () => app(CashierService::class)->shiftFor($p, User::query()->findOrFail($user->id));
        $results = $this->race(array_fill(0, 4, $open));
        $this->assertSame(4, $this->tally($results, 'ok'), implode(' | ', $results));
        $this->assertSame(1, DB::table('pms_cashier_shifts')->where('status', 'open')->count());

        // HATA-65: kapanışla aynı anda gelen ödemeler ya kapanış toplamına girer ya reddedilir; kapalı vardiyada sayılmamış ödeme kalmaz
        $shift = DB::table('pms_cashier_shifts')->where('status', 'open')->sole();
        $folio = Folio::query()->whereHas('reservation.profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->where('window', 1)->firstOrFail();
        $cash = (int) DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '900')->value('id');
        $pay = fn () => app(PostingService::class)->payment(Folio::query()->findOrFail($folio->id), TransactionCode::query()->findOrFail($cash), 100, null,
            ['cashier_shift_id' => $shift->id, 'posted_by' => $user->id]);
        $close = function () use ($shift, $user) {
            usleep(20000);
            app(CashierService::class)->close(DB::table('pms_cashier_shifts')->find($shift->id), [], null, $user->id);
        };
        $results = $this->race([$pay, $pay, $close, $pay, $pay]);

        $this->assertSame('ok', $results[2], implode(' | ', $results));
        $paid = -(float) DB::table('pms_postings')->where('cashier_shift_id', $shift->id)->where('transaction_code_id', $cash)->sum('amount');
        $counted = (float) DB::table('pms_cashier_shift_totals')->where('shift_id', $shift->id)->where('transaction_code_id', $cash)->value('system_amount');
        $this->assertSame($paid, $counted, implode(' | ', $results));
        $this->assertSame(4, $this->tally($results, 'ok') - 1 + $this->tally($results, 'refused'), implode(' | ', $results));
    }

    public function test_parallel_check_in_of_same_reservation(): void
    {
        $p = $this->property;
        $type = DB::table('pms_room_types')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'beds' => 2]);
        $room = DB::table('pms_rooms')->insertGetId(['property_id' => $p, 'room_type_id' => $type, 'number' => 'RACE1', 'hk_status' => 'inspected']);
        $rate = DB::table('pms_rate_codes')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'currency_code' => 'TRY',
            'room_transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '100')->value('id')]);
        $reservation = app(ReservationService::class)->create(['property_id' => $p,
            'profile_id' => DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'display_name' => 'Giriş, Misafir']),
            'room_type_id' => $type, 'rate_code_id' => $rate, 'room_id' => $room, 'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-03', 'adults' => 2,
            'reservation_type_id' => DB::table('pms_reservation_types')->where('property_id', $p)->where('deducts_inventory', true)->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $p)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $p)->value('id'), 'manual_amount' => 100]);

        $checkIn = fn () => app(ReservationService::class)->checkIn(Reservation::query()->findOrFail($reservation->id));
        $results = $this->race([$checkIn, $checkIn, $checkIn]);

        $this->assertSame([1, 2], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
        $this->assertSame(1, DB::table('pms_folios')->where('reservation_id', $reservation->id)->where('window', 1)->count());
        $this->assertSame(1, DB::table('pms_reservation_status_logs')->where('reservation_id', $reservation->id)->where('to_status', 'in_house')->count());
    }

    /** @return array{type: int, rooms: list<int>, book: \Closure(string, string, array=): Reservation} üç odalı tip ve rezervasyon açan yardımcı */
    private function raceRooms(): array
    {
        $p = $this->property;
        $type = DB::table('pms_room_types')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'beds' => 2, 'is_bookable_online' => true]);
        $rooms = array_map(fn ($n) => DB::table('pms_rooms')->insertGetId(['property_id' => $p, 'room_type_id' => $type, 'number' => 'RACE'.$n, 'hk_status' => 'inspected']), [1, 2, 3]);
        $rate = DB::table('pms_rate_codes')->insertGetId(['property_id' => $p, 'code' => 'RACE', 'name' => 'Race', 'currency_code' => 'TRY', 'is_public' => true,
            'room_transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $p)->where('code', '100')->value('id')]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-11-01', 'date_to' => '2027-03-31', 'price_1' => 100, 'price_2' => 100]);
        $id = fn (string $t) => DB::table($t)->where('property_id', $p)->value('id');
        $book = fn (string $from, string $to, array $x = []) => app(ReservationService::class)->create($x + ['property_id' => $p,
            'profile_id' => DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'display_name' => 'Yarış, Misafir']),
            'room_type_id' => $type, 'rate_code_id' => $rate, 'arrival_date' => $from, 'departure_date' => $to, 'adults' => 2,
            'reservation_type_id' => DB::table('pms_reservation_types')->where('property_id', $p)->where('deducts_inventory', true)->value('id'),
            'market_segment_id' => $id('pms_market_segments'), 'source_code_id' => $id('pms_source_codes')]);

        return ['type' => $type, 'rooms' => $rooms, 'book' => $book];
    }

    /** Aynı odaya aynı anda iki atama: biri olur, diğeri reddedilir (denetim ile yazma arasında oda kilitli). */
    /** Suite8 "Share with new reservation": çift tıklama tek kopya ve tek profil açar; ikincisi aynı kayda döner. */
    public function test_double_click_on_share_with_new_makes_one_copy(): void
    {
        $this->seed(DemoDataSeeder::class);
        $user = User::query()->whereExists(fn ($q) => $q->selectRaw('1')->from('pms_user_properties as up')->join('pms_roles as r', 'r.id', '=', 'up.role_id')
            ->whereColumn('up.user_id', 'users.id')->where('r.code', 'admin'))->first();
        if (! $user) {
            $user = User::create(['username' => 'YARIS', 'name' => 'Yarış', 'email' => 'yaris@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        }
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $a = Reservation::query()->where('status', 'confirmed')->where('is_day_use', false)->whereNull('share_group_id')->where('arrival_date', '>=', substr((string) $bd, 0, 10))->firstOrFail();
        $post = function () use ($user, $a) {
            $response = $this->actingAs($user)->withoutVite()->post("/reservations/{$a->id}/share-new",
                ['members' => (string) $a->id, 'adults' => 0, 'last_name' => 'Çifttık', 'first_name' => 'Bir', 'duplicates_confirmed' => 1]);
            if ($response->getStatusCode() !== 302 || ! session('status')) {
                throw new \RuntimeException($response->getStatusCode().' '.json_encode([session('error'), session('errors')?->all()]));
            }
        };
        $results = $this->race([$post, $post, $post]);

        $this->assertSame(3, $this->tally($results, 'ok'), implode(' | ', $results));
        $this->assertSame([2, 1], [DB::table('pms_reservations')->where('share_group_id', $a->id)->count(), DB::table('pms_profiles')->where('last_name', 'Çifttık')->count()]);
    }

    public function test_parallel_assignment_of_the_same_room(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        for ($round = 0; $round < 5; $round++) {
            $from = CarbonImmutable::parse('2027-01-01')->addDays($round * 3);
            $ids = array_map(fn () => $book($from->toDateString(), $from->addDays(2)->toDateString())->id, [1, 2, 3]);
            $results = $this->race(array_map(fn ($id) => fn () => app(ReservationService::class)->assignRoom(Reservation::query()->findOrFail($id), Room::query()->findOrFail($rooms[0])), $ids));
            $this->assertSame([1, 2], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
            $this->assertSame(1, DB::table('pms_reservations')->whereIn('id', $ids)->where('room_id', $rooms[0])->count());
        }
    }

    /** Oda atama ile arıza (OOO) kaydı aynı anda: ikisi birden olamaz. */
    public function test_parallel_assignment_and_outage(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'room_status')->value('id');
        for ($round = 0; $round < 5; $round++) {
            $from = CarbonImmutable::parse('2027-01-01')->addDays($round * 3);
            $id = $book($from->toDateString(), $from->addDays(2)->toDateString())->id;
            $results = $this->race([
                fn () => app(ReservationService::class)->assignRoom(Reservation::query()->findOrFail($id), Room::query()->findOrFail($rooms[0])),
                fn () => app(HousekeepingService::class)->putOutOfOrder($this->property, $rooms[0], 'ooo', $from->toDateString(), $from->addDays(2)->toDateString(), $reason, null, null),
            ]);
            $assigned = DB::table('pms_reservations')->where('id', $id)->where('room_id', $rooms[0])->count();
            $outage = DB::table('pms_room_outages')->where('room_id', $rooms[0])->where('date_from', $from->toDateString())->count();
            $this->assertSame(1, $assigned + $outage, implode(' | ', $results));
            $this->assertSame([1, 1], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
        }
    }

    /** Tek kilit sırası (rezervasyon → oda → oda tipi): tarih + oda taşıma, arıza, kaldırma, paylaşım ve giriş birlikte kilitlenmez (deadlock yok). */
    public function test_mixed_room_operations_do_not_deadlock(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'room_status')->value('id');
        $svc = fn () => app(ReservationService::class);
        $a = $book('2026-12-01', '2026-12-04')->id;
        $b = $book('2026-12-01', '2026-12-04')->id;
        $c = $book('2027-01-10', '2027-01-12')->id;
        $svc()->assignRoom(Reservation::query()->findOrFail($a), Room::query()->findOrFail($rooms[0]));
        $loop = fn (callable $f) => function () use ($f) {
            for ($i = 0; $i < 15; $i++) {
                try {
                    $f($i);
                } catch (ReservationException|HousekeepingException) {
                }
            }
        };
        $results = $this->race([
            $loop(fn ($i) => DB::transaction(function () use ($svc, $a, $rooms, $i) {
                $r = Reservation::query()->findOrFail($a);
                $svc()->lockForWrite($r, [$rooms[$i % 3]]);
                $svc()->changeDates($r, '2026-12-01', $i % 2 ? '2026-12-04' : '2026-12-05');
                $svc()->assignRoom($r->fresh(), Room::query()->findOrFail($rooms[$i % 3]));
            })),
            $loop(function ($i) use ($rooms, $reason) {
                $id = app(HousekeepingService::class)->putOutOfOrder($this->property, $rooms[$i % 3], 'ooo', '2027-02-01', '2027-02-03', $reason, null, null);
                app(HousekeepingService::class)->release($this->property, $id, null);
            }),
            $loop(function ($i) use ($svc, $a, $b) {
                $i % 2 ? $svc()->unshare(Reservation::query()->findOrFail($b)) : $svc()->share(Reservation::query()->findOrFail($b), Reservation::query()->findOrFail($a));
            }),
            $loop(fn ($i) => $svc()->update(Reservation::query()->findOrFail($c), ['room_id' => $rooms[2 - $i % 3], 'departure_date' => $i % 2 ? '2027-01-12' : '2027-01-13', 'arrival_date' => '2027-01-10'])),
        ]);
        $this->assertSame(4, $this->tally($results, 'ok'), implode(' | ', $results));
    }

    /** Aynı web numarasıyla eşzamanlı tekrar istekler: tek rezervasyon, hepsi onun onay numarasını alır (son odada da). */
    public function test_parallel_web_retries_make_one_reservation(): void
    {
        $this->raceRooms();
        ReservationOptions::save($this->property, ['web_reservation_type' => 'GTD', 'web_market' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('code'),
            'web_source' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('code')], null);
        DB::table('pms_room_types')->where('code', 'RACE')->update(['max_adults' => 2, 'max_occupancy' => 2]);
        DB::table('pms_rooms')->whereIn('number', ['RACE2', 'RACE3'])->update(['is_active' => false]);   // tek oda
        Artisan::call('pms:api-client', ['name' => 'Web']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);
        $send = function () use ($m) {
            $res = $this->withHeader('Authorization', 'Bearer '.$m[1])->postJson('/api/v1/reservations', ['external_reference' => 'W-RACE', 'arrival' => '2027-01-10',
                'departure' => '2027-01-12', 'adults' => 2, 'room_type' => 'RACE', 'rate_code' => 'RACE', 'guest' => ['last_name' => 'Weber', 'email' => 'w@example.com']]);
            if (! in_array($res->status(), [200, 201], true)) {
                throw new \RuntimeException($res->status().' '.$res->getContent());
            }
        };
        $results = $this->race([$send, $send, $send, $send]);
        $this->assertSame(4, $this->tally($results, 'ok'), implode(' | ', $results));
        $this->assertSame(1, DB::table('pms_reservations')->where('external_reference', 'WEB:W-RACE')->count());
    }

    /** İş gününü ilerletme (oda → otel satırı) ile rezervasyon değişikliği (oda → kapanış denetimi: otel satırı) birbirini kilitlemez. */
    public function test_audit_advance_and_reservation_change_do_not_deadlock(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        ReservationOptions::save($this->property, ['status_after_audit_occupied' => 'dirty'] + ReservationOptions::get($this->property), null);
        $id = $book('2026-12-01', '2026-12-04')->id;
        app(ReservationService::class)->assignRoom(Reservation::query()->findOrFail($id), Room::query()->findOrFail($rooms[0]));
        DB::table('pms_rooms')->whereIn('id', $rooms)->update(['fo_status' => 'occupied']);
        $run = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'completed', 'trigger' => 'manual',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $audit = new \ReflectionMethod(NightAuditService::class, 'advance');
        $results = $this->race([
            function () use ($audit, $run) {
                for ($i = 0; $i < 40; $i++) {
                    $audit->invoke(app(NightAuditService::class), Property::query()->findOrFail($this->property), '2026-12-01', $run, null);
                    DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-01']);
                }
            },
            function () use ($id) {
                for ($i = 0; $i < 40; $i++) {
                    try {
                        app(ReservationService::class)->changeDates(Reservation::query()->findOrFail($id), '2026-12-01', $i % 2 ? '2026-12-04' : '2026-12-05');
                    } catch (ReservationException) {   // iş günü o an 02.12
                    }
                }
            },
        ]);
        $this->assertSame(['ok', 'ok'], $results, implode(' | ', $results));
    }

    /** @param  callable(int): void  $job  $times kez çalışır; iş kuralı reddi sayılmaz, kilitlenme (deadlock) hatadır */
    private function repeat(callable $job, int $times = 25): \Closure
    {
        return function () use ($job, $times) {
            for ($i = 0; $i < $times; $i++) {
                try {
                    $job($i);
                } catch (ReservationException|PostingException|HousekeepingException) {
                }
            }
        };
    }

    /** Gece fiyatı (rezervasyon → geceler) ile tarih değişikliği aynı sırada kilitler. */
    public function test_night_price_and_date_change_do_not_deadlock(): void
    {
        $id = $this->raceRooms()['book']('2026-12-05', '2026-12-08')->id;
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id');
        $results = $this->race([
            $this->repeat(fn ($i) => app(NightPriceService::class)->change(Reservation::query()->findOrFail($id), ['2026-12-05' => 200 + $i, '2026-12-06' => 300 + $i], $reason)),
            $this->repeat(fn ($i) => app(ReservationService::class)->changeDates(Reservation::query()->findOrFail($id), '2026-12-05', $i % 2 ? '2026-12-08' : '2026-12-09')),
        ]);
        $this->assertSame(['ok', 'ok'], $results, implode(' | ', $results));
    }

    /** No-show adımı sürerken gelen iptal / girişler kapanışı durdurmaz; her rezervasyon tek sonuç alır. */
    public function test_no_show_step_with_parallel_cancellations(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        DB::table('pms_reservations')->where('property_id', $this->property)->where('arrival_date', '<=', '2026-12-01')->whereIn('status', ['confirmed', 'tentative'])->update(['arrival_date' => '2026-12-20', 'departure_date' => '2026-12-21']);
        DB::table('pms_overbooking_limits')->insert(['property_id' => $this->property, 'room_type_id' => DB::table('pms_rooms')->where('id', $rooms[0])->value('room_type_id'), 'date' => '2026-12-01', 'limit' => 50]);
        $ids = array_map(fn () => $book('2026-12-01', '2026-12-02')->id, range(1, 12));
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $step = new \ReflectionMethod(NightAuditService::class, 'noShows');
        $results = $this->race([
            fn () => file_put_contents(sys_get_temp_dir().'/rs-race-noshow', (string) $step->invoke(app(NightAuditService::class), Property::query()->findOrFail($this->property), '2026-12-01', null)['no_shows']),
            $this->repeat(fn ($i) => app(ReservationService::class)->cancel(Reservation::query()->findOrFail($ids[11 - $i]), $reason), 12),
        ]);
        $this->assertSame(['ok', 'ok'], $results, implode(' | ', $results));
        $status = DB::table('pms_reservations')->whereIn('id', $ids)->pluck('status')->countBy();
        $this->assertSame(12, ($status['no_show'] ?? 0) + ($status['cancelled'] ?? 0));
        $this->assertSame((int) file_get_contents(sys_get_temp_dir().'/rs-race-noshow'), $status['no_show'] ?? 0);
        @unlink(sys_get_temp_dir().'/rs-race-noshow');
    }

    /** Blok kotası (oda tipi → kota) ile üye iptali / geri alma aynı sırada kilitler. */
    public function test_block_grid_and_member_cancel_do_not_deadlock(): void
    {
        ['type' => $type, 'book' => $book] = $this->raceRooms();
        $r = $book('2027-01-10', '2027-01-13');
        $block = Block::query()->create(['property_id' => $this->property, 'profile_id' => $r->profile_id, 'code' => 'RACE', 'name' => 'Race', 'type' => 'group', 'status' => 'definite',
            'start_date' => '2027-01-10', 'end_date' => '2027-01-13', 'rate_code_id' => $r->rate_code_id, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id]);
        foreach (['2027-01-10', '2027-01-11', '2027-01-12'] as $d) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block->id, 'room_type_id' => $type, 'date' => $d, 'allotted' => 2, 'picked_up' => 1, 'released' => 0]);
        }
        DB::table('pms_reservations')->where('id', $r->id)->update(['block_id' => $block->id]);
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $svc = fn () => app(ReservationService::class);
        $results = $this->race([
            $this->repeat(fn ($i) => app(BlockService::class)->saveInventory(Block::query()->findOrFail($block->id), [$type => ['2027-01-10' => 2 + $i % 2, '2027-01-12' => 3 - $i % 2]])),
            $this->repeat(fn ($i) => $i % 2 ? $svc()->reinstate(Reservation::query()->findOrFail($r->id)) : $svc()->cancel(Reservation::query()->findOrFail($r->id), $reason)),
        ]);
        $this->assertSame(['ok', 'ok'], $results, implode(' | ', $results));
    }

    /** Bloğa bağla / bloktan çıkar ile blok kotası düzenleme ve aynı bloğun başka üyesinin iptali aynı sırada kilitler; alınan sayısı doğru kalır. */
    public function test_block_attach_and_detach_do_not_deadlock(): void
    {
        ['type' => $type, 'book' => $book] = $this->raceRooms();
        [$a, $b] = [$book('2027-01-10', '2027-01-12'), $book('2027-01-10', '2027-01-12')];
        $block = Block::query()->create(['property_id' => $this->property, 'profile_id' => $a->profile_id, 'code' => 'BAGLA', 'name' => 'Bagla', 'type' => 'group', 'status' => 'tentative',
            'start_date' => '2027-01-10', 'end_date' => '2027-01-12', 'rate_code_id' => $a->rate_code_id, 'market_segment_id' => $a->market_segment_id, 'source_code_id' => $a->source_code_id]);
        foreach (['2027-01-10', '2027-01-11'] as $d) {
            DB::table('pms_block_inventory')->insert(['block_id' => $block->id, 'room_type_id' => $type, 'date' => $d, 'allotted' => 2, 'picked_up' => 0, 'released' => 0]);
        }
        $svc = fn () => app(BlockService::class);
        // Dış işlem yinelemeyi kapatır: gizli kilitlenme de görünür
        $turn = fn (int $id) => $this->repeat(fn ($i) => DB::transaction(fn () => $i % 2 ? $svc()->detach(Reservation::query()->findOrFail($id), null)
            : $svc()->attach(Reservation::query()->findOrFail($id), $block->id, false, null)));
        $results = $this->race([$turn($a->id), $turn($b->id),
            $this->repeat(fn ($i) => $svc()->saveInventory(Block::query()->findOrFail($block->id), [$type => ['2027-01-10' => 2 + $i % 2]]))]);
        $this->assertSame(['ok', 'ok', 'ok'], $results, implode(' | ', $results));
        $members = Reservation::query()->where('block_id', $block->id)->count();
        $this->assertSame([$members, $members], DB::table('pms_block_inventory')->where('block_id', $block->id)->orderBy('date')->pluck('picked_up')->map(fn ($n) => (int) $n)->all());
    }

    /** Blok kapasitesi kilit altında: 3 odaya aynı anda 2'şer odalı iki kesin blok ya da kota artışı; toplam satılabilir odayı aşamaz. */
    public function test_parallel_definite_blocks_cannot_exceed_capacity(): void
    {
        ['type' => $type, 'book' => $book] = $this->raceRooms();
        $r = $book('2027-02-20', '2027-02-21');
        for ($round = 0; $round < 5; $round++) {
            $from = CarbonImmutable::parse('2027-01-01')->addDays($round * 3);
            $save = fn (string $code) => fn () => app(BlockService::class)->save($this->property, ['profile_id' => $r->profile_id, 'code' => $code.$round, 'name' => $code, 'type' => 'allotment', 'status' => 'definite',
                'start_date' => $from->toDateString(), 'end_date' => $from->addDays(2)->toDateString(), 'rate_code_id' => $r->rate_code_id, 'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id],
                [$type => 2], null, null);
            $results = $this->race([$save('RA'), $save('RB')]);
            $this->assertSame([1, 1], [$this->tally($results, 'ok'), $this->tally($results, 'refused')], implode(' | ', $results));
            $this->assertSame(2, (int) DB::table('pms_block_inventory')->where('room_type_id', $type)->where('date', $from->toDateString())->sum('allotted'));
        }
    }

    /** Folyo kaydı (rezervasyon → folyo) ile çıkış aynı sırada kilitler. Dış işlem yinelemeyi kapatır: gizli kilitlenme de görünür. */
    public function test_posting_and_check_out_do_not_deadlock(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $id = $book('2026-12-01', '2026-12-02')->id;
        app(ReservationService::class)->assignRoom(Reservation::query()->findOrFail($id), Room::query()->findOrFail($rooms[0]));
        app(ReservationService::class)->checkIn(Reservation::query()->findOrFail($id));
        $folio = Folio::query()->where('reservation_id', $id)->where('window', 1)->firstOrFail();
        $code = TransactionCode::query()->where('property_id', $this->property)->where('code', '400')->firstOrFail();
        $first = app(PostingService::class)->charge($folio, $code, 10);
        $post = fn () => DB::transaction(fn () => app(PostingService::class)->charge(Folio::query()->findOrFail($folio->id), $code, 10));
        $results = $this->race([
            $this->repeat($post, 60), $this->repeat($post, 60),
            $this->repeat(fn () => app(ReservationService::class)->checkOut(Reservation::query()->findOrFail($id)), 60),   // bakiye var: kilitleri alır, reddedilir
            $this->repeat(fn ($i) => DB::transaction(fn () => app(PostingService::class)->split(app(PostingService::class)->charge(Folio::query()->findOrFail($folio->id), $code, 10), 'percent', 50)), 20),
        ]);
        $this->assertSame(['ok', 'ok', 'ok', 'ok'], $results, implode(' | ', $results));
        $this->assertSame(1410.0, (float) DB::table('pms_folios')->where('id', $folio->id)->value('balance'));
        $this->assertSame(1410.0, (float) DB::table('pms_postings')->where('folio_id', $first->folio_id)->sum('amount'));
    }

    /** Aynı misafire aynı anda iki Simphony çeki: çek satırı (yabancı anahtar) rezervasyonda paylaşımlı kilit alıp yükseltmemelidir. */
    public function test_parallel_pos_checks_for_one_guest_do_not_deadlock(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $id = $book('2026-12-01', '2026-12-02')->id;
        app(ReservationService::class)->assignRoom(Reservation::query()->findOrFail($id), Room::query()->findOrFail($rooms[0]));
        app(ReservationService::class)->checkIn(Reservation::query()->findOrFail($id));
        DB::table('pms_rooms')->where('id', $rooms[0])->update(['number' => '99901']);
        $interface = DB::table('pms_pos_interfaces')->where('property_id', $this->property)->value('id')
            ?? DB::table('pms_pos_interfaces')->insertGetId(['property_id' => $this->property, 'name' => 'Race', 'created_at' => now(), 'updated_at' => now()]);
        $check = fn (string $w) => $this->repeat(function ($i) use ($w, $interface) {
            $r = new ChargeRequest;
            [$r->kind, $r->guestInput, $r->amount, $r->sales, $r->check, $r->rvc, $r->tender] = ['selected', '99901', 10.0, [1 => 10.0], $w.$i, 17, 1];
            $pos = DB::table('pms_pos_postings')->insertGetId(['property_id' => $this->property, 'interface_id' => $interface, 'rvc_number' => 17, 'check_number' => $w.$i, 'room_number' => '99901',
                'total_amount' => 10, 'business_date' => '2026-12-01', 'status' => 'accepted', 'idempotency_key' => 'race:'.$w.$i, 'created_at' => now()]);
            // dış işlem yinelemeyi kapatır
            DB::transaction(fn () => app(MessageHandler::class)->postFromLog($this->property, $pos, $r, 'race:'.$w.$i));
        }, 40);
        $results = $this->race([$check('A'), $check('B'), $check('C')]);
        $this->assertSame(['ok', 'ok', 'ok'], $results, implode(' | ', $results));
        $this->assertSame(1200.0, (float) DB::table('pms_folios')->where('reservation_id', $id)->where('window', 1)->value('balance'));
    }

    /** Elle no-show ile giriş aynı anda: biri kazanır, öteki iletiyle reddedilir; ücret yalnız no-show kazandıysa ve tek kez yazılır. İki kullanıcı tek ücret. */
    public function test_manual_no_show_and_check_in_at_the_same_moment(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $service = app(ReservationService::class);
        foreach (range(1, 6) as $round) {
            $r = $service->assignRoom($book('2026-12-01', '2026-12-03'), Room::query()->findOrFail($rooms[0]));
            $noShow = fn () => app(ManualNoShow::class)->mark(Reservation::query()->findOrFail($r->id), ['method' => 'percent', 'percent' => 50.0, 'basis' => 'first'], true);
            $checkIn = fn () => app(ReservationService::class)->checkIn(Reservation::query()->findOrFail($r->id));
            $results = $this->race($round % 2 ? [$noShow, $checkIn] : [$noShow, $noShow, $checkIn]);
            $this->assertSame(1, count(array_keys($results, 'ok')), implode(' | ', $results));
            $this->assertSame([], array_values(array_diff($results, ['ok', 'refused'])), implode(' | ', $results));
            $now = $r->fresh();
            $fees = DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'no_show_penalty')->count();
            $this->assertSame($now->status === 'no_show' ? [null, 1, 'percent'] : [$rooms[0], 0, null], [$now->room_id, $fees, $now->no_show_fee_method]);
            if ($now->status === 'in_house') {   // sonraki tur için oda boşalır
                $service->noShow($service->undoCheckIn($now));
            }
            DB::table('pms_rooms')->where('id', $rooms[0])->update(['fo_status' => 'vacant', 'hk_status' => 'inspected']);
        }
    }

    /** Elle no-show gece kapanışı ve oda değişikliğiyle aynı sırada kilitler. */
    public function test_manual_no_show_does_not_deadlock_with_room_and_date_changes(): void
    {
        ['rooms' => $rooms, 'book' => $book] = $this->raceRooms();
        $ids = array_map(fn () => $book('2026-12-01', '2026-12-03')->id, range(1, 3));
        $service = fn () => app(ReservationService::class);
        $results = $this->race([
            $this->repeat(function ($i) use ($ids) {
                $id = $ids[$i % 3];
                $r = Reservation::query()->findOrFail($id);
                $r->status === 'no_show' ? app(ReservationService::class)->reinstate($r) : app(ManualNoShow::class)->mark($r, ['method' => 'amount', 'amount' => 10.0], true);
            }),
            $this->repeat(fn ($i) => $service()->assignRoom(Reservation::query()->findOrFail($ids[$i % 3]), Room::query()->findOrFail($rooms[$i % 3]))),
            $this->repeat(fn ($i) => $service()->changeDates(Reservation::query()->findOrFail($ids[$i % 3]), '2026-12-01', $i % 2 ? '2026-12-03' : '2026-12-04')),
        ]);
        $this->assertSame(['ok', 'ok', 'ok'], $results, implode(' | ', $results));
        foreach ($ids as $id) {   // geri alıp yeniden no-show: ücret yine tek
            $this->assertLessThanOrEqual(1, DB::table('pms_postings')->where('reservation_id', $id)->where('source', 'no_show_penalty')->count());
        }
    }
}
