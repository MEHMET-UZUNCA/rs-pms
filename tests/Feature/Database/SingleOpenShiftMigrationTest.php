<?php

namespace Tests\Feature\Database;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * HATA-78: tekil açık vardiya göçü, kayıtları olan çift açık vardiyalarda durmamalı. pms_postings tetikleyicisi cashier_shift_id
 * değişikliğini yasaklar; eski vardiya yerinde kendi toplamlarıyla kapatılır. Göç DDL içerdiği için (MariaDB'de örtük commit) test kendi
 * şemasını kurar ve sonunda temizler; RefreshDatabase kullanılmaz.
 */
class SingleOpenShiftMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_16_130000_single_open_cashier_shift.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Artisan::call('migrate:fresh', ['--force' => true]);   // sonraki testler boş şemayla başlar
        }
        parent::tearDown();
    }

    public function test_duplicate_open_shifts_with_postings_are_closed_in_place(): void
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->seed(DemoDataSeeder::class);
        $property = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        $user = User::create(['username' => 'CIFT', 'name' => 'Çift', 'email' => 'cift@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $folio = Folio::query()->where('window', 1)->whereHas('reservation', fn ($q) => $q->where('status', 'in_house'))->firstOrFail();
        $cash = TransactionCode::query()->where('property_id', $property)->where('code', '900')->firstOrFail();
        $pay = fn (int $shift, float $amount) => app(PostingService::class)->payment($folio->fresh(), $cash, $amount, null, ['cashier_shift_id' => $shift, 'posted_by' => $user->id]);

        $older = app(CashierService::class)->shiftFor($property, $user);
        $pay($older->id, 300);
        $pay($older->id, 200);

        // HATA-66 öncesi durum: tekil dizin yok, aynı kasiyerde ikinci açık vardiya
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $newer = DB::table('pms_cashier_shifts')->insertGetId(['property_id' => $property, 'cashier_id' => $older->cashier_id, 'status' => 'open',
            'business_date' => $older->business_date, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $pay($newer, 50);
        $postings = DB::table('pms_postings')->orderBy('id')->get(['id', 'cashier_shift_id', 'amount'])->toArray();

        $migration->up();

        $closed = DB::table('pms_cashier_shifts')->find($older->id);
        $this->assertSame(['closed', null], [$closed->status, $closed->closed_by]);
        $this->assertStringContainsString('HATA-66', (string) $closed->notes);
        $total = DB::table('pms_cashier_shift_totals')->where('shift_id', $older->id)->where('transaction_code_id', $cash->id)->sole();
        $this->assertSame([500.0, 500.0, 0.0], [(float) $total->system_amount, (float) $total->counted_amount, (float) $total->difference]);
        $this->assertSame('open', DB::table('pms_cashier_shifts')->where('id', $newer)->value('status'));
        $this->assertSame(0, DB::table('pms_cashier_shift_totals')->where('shift_id', $newer)->count());
        $this->assertEquals($postings, DB::table('pms_postings')->orderBy('id')->get(['id', 'cashier_shift_id', 'amount'])->toArray());   // kayıtlar yerinde
        $this->assertSame($newer, app(CashierService::class)->shiftFor($property, $user)->id);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('pms_cashier_shifts')->insert(['property_id' => $property, 'cashier_id' => $older->cashier_id, 'status' => 'open',
            'business_date' => $older->business_date, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
