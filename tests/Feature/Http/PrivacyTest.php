<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Otel kararı: misafir verisi hiçbir yoldan (ekran, adres, komut, zamanlayıcı) anonimleştirilmez / silinmez. */
class PrivacyTest extends DomainTestCase
{
    public function test_guest_data_cannot_be_anonymised_from_anywhere(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $past = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Eski', 'display_name' => 'Eski', 'status' => 'active']);

        $this->actingAs($user)->get("/profiles/{$past->id}/edit")->assertOk()->assertDontSee('anonymize')->assertDontSee('Anonymise');
        $this->actingAs($user)->post("/profiles/{$past->id}/anonymize")->assertNotFound();
        $this->actingAs($user)->get(route('setup.options.reservation'))->assertOk()->assertDontSee('privacy_retention_years');
        $this->assertSame('Eski', $past->fresh()->last_name);

        $this->assertArrayNotHasKey('pms:anonymize-profiles', Artisan::all());
        $scheduled = array_map(fn ($event) => (string) $event->command, app(Schedule::class)->events());
        $this->assertNotEmpty($scheduled);
        $this->assertSame([], array_filter($scheduled, fn (string $command) => str_contains($command, 'anonym')));
        $this->assertFalse(DB::table('pms_permissions')->where('code', 'profiles.anonymize')->exists());
    }

    /** 1. yayından yükseltme: kullanılmayan yetki ve rol bağları kalkar, başka yetki ve bağ değişmez; ikinci çalıştırma bir şey yapmaz. */
    public function test_upgrade_drops_the_unused_anonymize_permission(): void
    {
        $state = fn () => [DB::table('pms_permissions')->orderBy('id')->get()->all(),
            DB::table('pms_role_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all()];
        $before = $state();
        $this->assertNotEmpty($before[1]);
        $id = DB::table('pms_permissions')->insertGetId(['code' => 'profiles.anonymize', 'name' => 'Eski yetki', 'group' => 'profiles', 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('pms_roles')->pluck('id') as $role) {
            DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }

        $migration = require database_path('migrations/2026_12_30_110000_drop_anonymize_permission.php');
        $migration->up();
        $this->assertEquals($before, $state());
        $migration->up();
        $this->assertEquals($before, $state());
    }
}
