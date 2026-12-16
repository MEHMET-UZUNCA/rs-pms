<?php

namespace Tests\Feature\Database;

use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * HATA-60 / HATA-63: var olan yinelenen tercih ve üyelik kartları göçte temizlenir, sonra tekil dizinler eklenir.
 * Göç DDL içerdiği için (MariaDB'de örtük commit) test kendi şemasını kurar ve sonunda temizler.
 */
class ProfileExtrasUniqueMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_17_110000_profile_extras_unique.php';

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

    public function test_duplicates_are_removed_and_numbers_normalized(): void
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->seed(DemoDataSeeder::class);
        $property = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        [$a, $b] = DB::table('pms_profiles')->where('property_id', $property)->where('type', 'individual')->orderBy('id')->limit(2)->pluck('id')->all();
        $special = (int) DB::table('pms_special_requests')->where('property_id', $property)->value('id');
        $type = (int) DB::table('pms_membership_types')->insertGetId(['property_id' => $property, 'code' => 'LOY', 'name' => 'Loyalty', 'role' => 'loyalty']);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('pms_profile_preferences')->insert([['profile_id' => $a, 'special_request_id' => $special, 'note' => null] + $now,
            ['profile_id' => $a, 'special_request_id' => $special, 'note' => 'deniz manzarası'] + $now]);
        DB::table('pms_profile_memberships')->insert([['profile_id' => $a, 'membership_type_id' => $type, 'number' => 'tk 100'] + $now,
            ['profile_id' => $b, 'membership_type_id' => $type, 'number' => 'TK100'] + $now, ['profile_id' => $b, 'membership_type_id' => $type, 'number' => ' x 9 '] + $now]);

        $migration->up();

        $this->assertSame(['deniz manzarası'], DB::table('pms_profile_preferences')->where('profile_id', $a)->pluck('note')->all());
        $cards = DB::table('pms_profile_memberships')->orderBy('id')->get(['profile_id', 'number'])->map(fn ($r) => $r->profile_id.':'.$r->number)->all();
        $this->assertSame([$a.':TK100', $b.':X9'], $cards);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $b)->where('action', 'membership_removed')->exists());
        $this->assertSame(0, (int) DB::table('pms_profile_negotiated_rates')->max('sort'));
    }
}
