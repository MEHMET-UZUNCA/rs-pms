<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Parti 5: fatura tablosuna (HATA-81) eklenen alanlar geri alınabilir ve göç tekrar çalışınca değişmez (kendi şemasını kurar). */
class InvoiceExemptionSnapshotMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_140000_invoice_tax_exemption_snapshot.php';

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
        $this->assertFalse(Schema::hasColumn('pms_invoices', 'tax_exemptions'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('pms_invoices', ['tax_exemptions', 'tax_exemption_number']));
    }
}
