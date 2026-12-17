<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 5: stopaj ve cari hesap tablolarına eklenen alanlar geri alınabilir ve göç tekrar çalışınca değişmez (kendi şemasını kurar). */
class WithholdingMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_110000_tax_withholdings.php';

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
        $this->assertFalse(Schema::hasColumn('pms_tax_withholdings', 'cash_payment_id'));
        $this->assertFalse(Schema::hasColumn('pms_ar_accounts', 'withholding_rate'));
        $migration->up();
        $migration->up();
        foreach (['cash_payment_id', 'basis', 'base_amount', 'certificate_date', 'received_at', 'received_by', 'created_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('pms_tax_withholdings', $column), $column);
        }
        $this->assertTrue(Schema::hasColumns('pms_ar_accounts', ['withholding_rate', 'withholding_basis']));
    }
}
