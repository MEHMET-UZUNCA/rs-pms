<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 5: komisyon tablolarına eklenen alanlar geri alınabilir ve göç tekrar çalışınca değişmez (kendi şemasını kurar). */
class CommissionMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_100000_travel_agent_commissions.php';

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
        $this->assertFalse(Schema::hasColumn('pms_commissions', 'approved_by'));
        $this->assertFalse(Schema::hasColumn('pms_commission_codes', 'is_active'));
        $migration->up();
        $migration->up();
        foreach (['basis', 'percent', 'amount_per_night', 'nights', 'calculated_amount', 'is_manual', 'approved_by', 'approved_at', 'paid_reference', 'paid_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('pms_commissions', $column), $column);
        }
    }
}
