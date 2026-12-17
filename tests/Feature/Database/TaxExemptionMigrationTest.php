<?php

namespace Tests\Feature\Database;

use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SORU-13: ilk şemadaki yer tutucu pms_tax_exemptions yeni tasarımla değişir; doluysa _old adıyla saklanır, geri almada yerine döner.
 * Göç DDL içerdiği için (MariaDB'de örtük commit) test kendi şemasını kurar ve sonunda temizler.
 */
class TaxExemptionMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_18_090000_tax_exemptions.php';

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

    public function test_placeholder_is_replaced_and_kept_when_it_has_rows(): void
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        $property = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertTrue(Schema::hasColumn('pms_tax_exemptions', 'exemptable_type'));
        $this->assertFalse(Schema::hasColumn('pms_profiles', 'tax_exemption_id'));
        DB::table('pms_tax_exemptions')->insert(['property_id' => $property, 'code' => 'OLD', 'name' => 'Eski', 'tax_id' => DB::table('pms_taxes')->value('id'),
            'exemptable_type' => 'profile', 'exemptable_id' => 1]);

        $migration->up();
        $this->assertSame('OLD', DB::table('pms_tax_exemptions_old')->value('code'));
        $this->assertTrue(Schema::hasColumn('pms_tax_exemptions', 'invoice_note'));
        foreach (['pms_profiles', 'pms_reservations', 'pms_folios', 'pms_postings'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tax_exemption_id'), $table);
        }
        $migration->up();   // tekrar çalışınca değişmez

        $migration->down();
        $this->assertSame('OLD', DB::table('pms_tax_exemptions')->value('code'));
        $this->assertFalse(Schema::hasTable('pms_tax_exemptions_old'));

        DB::table('pms_tax_exemptions')->delete();
        $migration->up();   // boş yer tutucu silinir
        $this->assertFalse(Schema::hasTable('pms_tax_exemptions_old'));
        $id = DB::table('pms_tax_exemptions')->insertGetId(['property_id' => $property, 'code' => 'DIP', 'name' => 'Diplomatik']);
        DB::table('pms_tax_exemption_codes')->insert(['tax_exemption_id' => $id, 'transaction_code_id' => DB::table('pms_transaction_codes')->where('type', 'revenue')->value('id')]);
        $this->assertSame(1, DB::table('pms_tax_exemption_codes')->count());
    }
}
