<?php

namespace Tests\Feature;

use App\Console\Commands\GoLiveCheck;
use App\Models\User;
use App\Support\Heartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** docs/28: pms:golive-check — .env, yedek, servisler, izin matrisi, kullanıcılar; HATA varsa çıkış kodu 1. */
class GoLiveCheckTest extends DomainTestCase
{
    public function test_reports_failures_then_passes_when_ready(): void
    {
        $status = fn () => collect(GoLiveCheck::checks($this->property))->pluck('status', 'check');

        // Test ortamı canlıya hazır değil
        $this->assertSame(1, Artisan::call('pms:golive-check'));
        $this->assertStringContainsString('APP_ENV', Artisan::output());
        $this->assertSame(GoLiveCheck::FAIL, $status()['APP_ENV']);
        $this->assertSame(GoLiveCheck::FAIL, $status()['Son yedek (26 saat)']);
        $this->assertSame(GoLiveCheck::FAIL, $status()['Zamanlayıcı (cron)']);
        $this->assertSame(GoLiveCheck::OK, $status()['Rota izin matrisi']);
        $this->assertSame(GoLiveCheck::WARN, $status()['CSP']);   // Report-Only uyarı, geçişi durdurmaz

        // Hazır kurulum
        $dir = sys_get_temp_dir().'/rspms-golive-'.uniqid();
        mkdir("{$dir}/out", 0777, true);
        mkdir("{$dir}/copy");
        touch("{$dir}/out/rs-pms_mysql_2026-12-18.sql.gz");
        $env = app()['env'];
        app()['env'] = 'production';
        config(['app.debug' => false, 'app.url' => 'https://pms.rocks.local', 'session.secure' => true, 'mail.default' => 'smtp',
            'cache.default' => 'database', 'queue.default' => 'database', 'backup.path' => "{$dir}/out", 'backup.copy_path' => "{$dir}/copy"]);
        foreach (['scheduler', 'queue', 'simphony'] as $beat) {
            Heartbeat::beat($beat, 0);
        }
        DB::table('pms_pos_interfaces')->insert(['property_id' => $this->property, 'name' => 'Simphony', 'listen_port' => 5010, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['FO1', 'FO2'] as $name) {
            $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        }
        try {
            $failed = $status()->filter(fn ($s) => $s === GoLiveCheck::FAIL);
            $this->assertSame([], $failed->all());
            $this->assertSame(0, Artisan::call('pms:golive-check'));
            $this->assertStringContainsString('Hata yok', Artisan::output());
        } finally {
            app()['env'] = $env;
            array_map('unlink', glob("{$dir}/*/*"));
        }
    }
}
