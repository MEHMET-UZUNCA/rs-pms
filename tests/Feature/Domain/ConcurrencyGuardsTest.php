<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Eşzamanlılık korumalarının tek süreçte görülebilen yanları (HATA-65, 66, 67); asıl yarış testleri ConcurrencyTest'te (MariaDB). */
class ConcurrencyGuardsTest extends DomainTestCase
{
    public function test_database_allows_one_open_shift_per_cashier(): void
    {
        $user = User::create(['username' => 'KS1', 'name' => 'Kasa', 'email' => 'ks1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $shift = app(CashierService::class)->shiftFor($this->property, $user);
        $this->assertSame($shift->id, app(CashierService::class)->shiftFor($this->property, $user)->id);

        $row = ['property_id' => $this->property, 'cashier_id' => $shift->cashier_id, 'business_date' => '2026-12-01', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('pms_cashier_shifts')->insert($row + ['status' => 'closed']);   // kapalı vardiyalar sınırsız
        DB::table('pms_cashier_shifts')->insert($row + ['status' => 'closed']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('pms_cashier_shifts')->insert($row + ['status' => 'open']);
    }

    public function test_payment_into_closed_shift_is_refused_and_close_rechecks_status(): void
    {
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'KS2', 'name' => 'Kasa', 'email' => 'ks2@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $cashiers = app(CashierService::class);
        $shift = $cashiers->shiftFor($this->property, $user);
        $stale = clone $shift;
        $cashiers->close($shift, [], null, $user->id);

        try {   // kapanıştan önce okunmuş (eski) vardiya nesnesiyle ikinci kapanış
            $cashiers->close($stale, [], null, $user->id);
            $this->fail('closed twice');
        } catch (PostingException $e) {
            $this->assertSame(__('pms.err.shift_closed'), $e->getMessage());
        }

        $folio = Folio::query()->where('window', 1)->whereHas('reservation', fn ($q) => $q->where('status', 'in_house'))->firstOrFail();
        $before = DB::table('pms_postings')->count();
        try {
            app(PostingService::class)->payment($folio, TransactionCode::query()->findOrFail($this->code('900')), 50, null, ['cashier_shift_id' => $shift->id]);
            $this->fail('posted into a closed shift');
        } catch (PostingException $e) {
            $this->assertSame(__('pms.err.shift_closed'), $e->getMessage());
        }
        $this->assertSame($before, DB::table('pms_postings')->count());
    }

    public function test_second_night_audit_while_one_runs_gets_a_message(): void
    {
        $lock = Cache::lock('pms:night-audit:'.$this->property, 60);
        $this->assertTrue($lock->get());
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('second audit started');
        } catch (NightAuditException $e) {
            $this->assertSame(__('pms.err.audit_running'), $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame(0, DB::table('pms_night_audit_runs')->count());
    }

    public function test_check_in_rereads_status_under_lock(): void
    {
        $type = $this->roomType('CHK', 1);
        $room = (int) DB::table('pms_rooms')->where('room_type_id', $type)->value('id');
        $id = $this->reservation($type, $this->rateCode('CHK'), '2026-12-01', 2);
        DB::table('pms_reservations')->where('id', $id)->update(['room_id' => $room]);
        $stale = \App\Domain\Reservations\Models\Reservation::query()->findOrFail($id);
        $service = app(\App\Domain\Reservations\Services\ReservationService::class);
        $service->checkIn(\App\Domain\Reservations\Models\Reservation::query()->findOrFail($id));

        $this->expectException(\App\Domain\Reservations\Exceptions\ReservationException::class);
        $service->checkIn($stale);   // ekran eski durumu (confirmed) gösteriyordu
    }
}
