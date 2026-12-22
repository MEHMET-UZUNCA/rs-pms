<?php

namespace Tests\Feature;

use App\Domain\Core\Services\ExchangeRateService;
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
        $this->assertSame(1, Artisan::call('pms:golive-check', ['--min-free-gb' => 0.1]));
        $out = Artisan::output();
        $this->assertStringContainsString('APP_ENV', $out);
        $this->assertStringContainsString('Yedek: veritabanı', $out);   // pms:health satırları da (SystemHealth)
        $this->assertStringContainsString('Servis: scheduler', $out);
        $this->assertSame(GoLiveCheck::FAIL, $status()['APP_ENV']);
        $this->assertSame(GoLiveCheck::FAIL, $status()['Simphony arayüzü']);
        $detail = fn () => collect(GoLiveCheck::checks($this->property))->pluck('detail', 'check');
        $this->assertSame('etkin kayıt yok (docs/04)', $detail()['Simphony arayüzü']);   // Düşük (c)
        $this->assertSame('etkin kayıt yok (docs/16)', $detail()['Santral arayüzü (FIAS)']);
        $this->assertSame(GoLiveCheck::OK, $status()['Rota izin matrisi']);
        $this->assertArrayNotHasKey('Yedek: veritabanı', $status()->all());   // sağlık satırları tek yerde
        $this->assertSame(GoLiveCheck::WARN, $status()['CSP']);   // Report-Only uyarı, geçişi durdurmaz

        // Hazır kurulum
        $dir = sys_get_temp_dir().'/rspms-golive-'.uniqid();
        mkdir("{$dir}/out", 0777, true);
        mkdir("{$dir}/copy");
        foreach (['out', 'copy'] as $d) {
            touch("{$dir}/{$d}/rs-pms_mysql_x.sql.gz");
            touch("{$dir}/{$d}/rs-pms_files_x.tar.gz");
        }
        $env = app()['env'];
        app()['env'] = 'production';
        config(['app.debug' => false, 'app.url' => 'https://pms.rocks.local', 'session.secure' => true, 'mail.default' => 'smtp',
            'cache.default' => 'database', 'queue.default' => 'database', 'backup.path' => "{$dir}/out", 'backup.copy_path' => "{$dir}/copy"]);
        foreach (['scheduler', 'queue', 'simphony'] as $beat) {
            Heartbeat::beat($beat, 0);
        }
        DB::table('pms_settings')->insert(['property_id' => $this->property, 'key' => ExchangeRateService::LAST_FETCH, 'value' => json_encode(['at' => now()->toIso8601String(), 'source' => 'kktcmb', 'count' => 12])]);
        DB::table('pms_pos_interfaces')->insert(['property_id' => $this->property, 'name' => 'Simphony', 'listen_port' => 5010, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['FO1', 'FO2'] as $name) {
            $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        }
        try {
            $this->assertSame('etkin kayıt var (docs/04)', $detail()['Simphony arayüzü']);
            $failed = $status()->filter(fn ($s) => $s === GoLiveCheck::FAIL);
            $this->assertSame([], $failed->all());
            $code = Artisan::call('pms:golive-check', ['--min-free-gb' => 0.1]);
            $out = Artisan::output();
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('Hata yok', $out);
            $this->assertStringNotContainsStringIgnoringCase('kilit', $out);   // kapı kilidi arayüzü şimdilik yok (otel kararı, SORU-25): sorulmaz
        } finally {
            app()['env'] = $env;
            array_map('unlink', glob("{$dir}/*/*"));
        }
    }
}
