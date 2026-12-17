<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 5: hediye çeki tablolarına eklenen alanlar geri alınabilir ve göç tekrar çalışınca değişmez (kendi şemasını kurar). */
class VoucherMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_120000_vouchers.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
        parent::tearDown();
    }

    public function test_down_and_up_again(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('pms_vouchers', 'used_amount'));
        $this->assertFalse(Schema::hasColumn('pms_voucher_types', 'is_active'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('pms_vouchers', ['issued_to_name', 'note', 'issued_by', 'used_amount', 'used_at', 'used_by', 'cancelled_at', 'cancelled_by', 'cancel_reason']));
        $this->assertTrue(Schema::hasColumns('pms_voucher_types', ['is_active', 'default_amount', 'valid_days']));
    }
}
