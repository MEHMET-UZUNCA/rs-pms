<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 6: fiyat kısıtlaması tarih indeksi geri alınabilir ve göç tekrar çalışınca değişmez. */
class RateRestrictionMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_19_100000_rate_restrictions_date_index.php';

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
        $this->assertFalse(Schema::hasIndex('pms_rate_restrictions', 'pms_rate_restrictions_property_date_index'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('pms_rate_restrictions', 'pms_rate_restrictions_property_date_index'));
    }
}
