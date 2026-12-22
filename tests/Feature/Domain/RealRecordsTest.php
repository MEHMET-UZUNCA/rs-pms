<?php

namespace Tests\Feature\Domain;

use App\Console\Commands\RealRecords;
use Illuminate\Support\Facades\DB;

/** pms:real-records (scripts/sifirla.sh): tanımlar sayılmaz; tanımları yüklenmiş yeni kurulumda gerçek kayıt yoktur. */
class RealRecordsTest extends DomainTestCase
{
    public function test_fresh_install_has_no_real_records_and_a_profile_counts(): void
    {
        foreach (array_keys(RealRecords::TABLES) as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table}: tanım seeder'ı gerçek kayıt yazmamalı");
        }
        $this->artisan('pms:real-records')->expectsOutputToContain('Gerçek kayıt yok.')->assertExitCode(0);

        DB::table('pms_profiles')->insert(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Deneme', 'display_name' => 'Deneme',
            'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('pms:real-records')->expectsOutputToContain('Profil           1')->expectsOutputToContain('Gerçek kayıt VAR (1).')->assertExitCode(2);
    }
}
