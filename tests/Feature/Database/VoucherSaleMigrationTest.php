<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 5: hediye çeki tablolarına eklenen alanlar geri alınabilir ve göç tekrar çalışınca değişmez (kendi şemasını kurar). */
class VoucherSaleMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_130000_voucher_sale.php';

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
        $this->assertFalse(Schema::hasColumn('pms_vouchers', 'sale_folio_id'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('pms_vouchers', ['is_complimentary', 'sale_folio_id', 'sale_posting_id']));
        $this->assertTrue(Schema::hasColumn('pms_voucher_types', 'sale_transaction_code_id'));
    }
}
