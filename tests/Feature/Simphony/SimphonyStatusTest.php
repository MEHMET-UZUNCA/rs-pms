<?php

namespace Tests\Feature\Simphony;

use App\Models\User;
use App\Support\Heartbeat;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Düşük t: Simphony ekranındaki durum dinleyicinin "çalışıyorum" kaydından gelir (Arka plan servisleri ekranıyla aynı); 2 dakikadır çek
 * gelmemesi "Çalışmıyor" değildir, ayrı bilgi olarak yazılır.
 */
class SimphonyStatusTest extends DomainTestCase
{
    public function test_status_follows_listener_heartbeat_not_last_check(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        DB::table('pms_pos_interfaces')->where('system', 'simphony')->update(['source' => 'direct', 'is_active' => true, 'last_heartbeat_at' => now()->subMinutes(10)]);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $status = fn () => $this->actingAs($user)->get('/settings/simphony')->assertOk()->getContent();

        // Dinleyici kaydı yok: çalışmıyor
        $html = $status();
        $this->assertStringContainsString(__('pms.simphony.stopped'), $html);

        // Dinleyici çalışıyor, 10 dakikadır çek yok: çalışıyor + ayrı bilgi
        Heartbeat::beat('simphony', 0);
        $html = $status();
        $this->assertMatchesRegularExpression('/data-simphony-status>\s*<span[^>]*>\s*'.preg_quote(__('pms.simphony.running'), '/').'/', $html);
        $this->assertStringContainsString(__('pms.simphony.no_message_for', ['minutes' => 10]), $html);

        // Çek yeni geldi: bilgi yok
        DB::table('pms_pos_interfaces')->where('system', 'simphony')->update(['last_heartbeat_at' => now()]);
        $this->assertStringNotContainsString('data-simphony-quiet', $status());
    }
}
