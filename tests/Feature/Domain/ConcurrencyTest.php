<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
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
                } catch (ReservationException|PostingException) {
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
}
