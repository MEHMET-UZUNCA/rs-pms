<?php

namespace Tests\Feature\Http;

use App\Domain\Migration\Center\MigrationCenter;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-49 (izin kümesi istek başına bir kez), HATA-44 (API sayaçları), HATA-45 (rol yükseltme), güvenlik başlıkları, ortak önbellek ön koşulu. */
class SecurityHardeningTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_api_read_and_write_have_separate_per_client_counters(): void
    {
        Artisan::call('pms:api-client', ['name' => 'Web sitesi']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);
        DB::table('pms_api_clients')->update(['read_per_minute' => 3, 'write_per_minute' => 2]);
        $auth = ['Authorization' => 'Bearer '.$m[1]];

        for ($i = 0; $i < 3; $i++) {
            $this->withHeaders($auth)->getJson('/api/v1/room-types')->assertOk();
        }
        $this->withHeaders($auth)->getJson('/api/v1/room-types')->assertStatus(429);
        // Okuma sınırı dolu: yazma ayrı sayaçta (eskiden aynı IP sayacındaydı ve POST iki kez sayılıyordu)
        $this->withHeaders($auth)->postJson('/api/v1/reservations', [])->assertStatus(503);
        $this->withHeaders($auth)->postJson('/api/v1/reservations', [])->assertStatus(503);
        $this->withHeaders($auth)->postJson('/api/v1/reservations', [])->assertStatus(429);

        // İkinci istemci (aynı IP) kendi sayacıyla çalışır
        Artisan::call('pms:api-client', ['name' => 'Kanal yöneticisi']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m2);
        $this->withHeaders(['Authorization' => 'Bearer '.$m2[1]])->getJson('/api/v1/room-types')->assertOk();
    }

    public function test_role_assigner_cannot_grant_more_than_they_have(): void
    {
        $perm = fn (string $code) => (int) DB::table('pms_permissions')->where('code', $code)->value('id');
        $mgr = DB::table('pms_roles')->insertGetId(['code' => 'QMGR', 'name' => 'QA user manager', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_role_permissions')->insert([['role_id' => $mgr, 'permission_id' => $perm('setup.users')], ['role_id' => $mgr, 'permission_id' => $perm('reservations.view')]]);
        $small = DB::table('pms_roles')->insertGetId(['code' => 'QSML', 'name' => 'QA small', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_role_permissions')->insert(['role_id' => $small, 'permission_id' => $perm('reservations.view')]);
        $actor = User::create(['username' => 'QMGR', 'name' => 'QA', 'email' => 'qmgr@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $actor->id, 'property_id' => $this->property, 'role_id' => $mgr]);
        $form = fn (int $role) => ['username' => 'QNEW', 'name' => 'Yeni', 'locale' => 'en', 'role_id' => $role, 'is_active' => 1];

        $sup = (int) DB::table('pms_roles')->where('code', 'SUP')->value('id');
        $this->actingAs($actor)->post('/settings/users', $form($sup))->assertSessionHasErrors('is_active');
        $this->assertStringContainsString('setup.migration', session('errors')->first('is_active'));
        $this->assertFalse(DB::table('pms_users')->where('username', 'QNEW')->exists());
        $this->actingAs($actor)->post('/settings/users', $form($small))->assertSessionHasNoErrors();
        $this->assertTrue(DB::table('pms_users')->where('username', 'QNEW')->exists());

        // Rol düzenleme: sahip olmadığı izni ekleyemez; sahip olduğunu ekleyebilir. Ekranda "roller ortak" uyarısı
        $this->actingAs($actor)->get("/settings/roles/{$small}/edit")->assertOk()->assertSee(__('pms.roles.global_notice'));
        $this->actingAs($actor)->put("/settings/roles/{$small}", ['code' => 'QSML', 'name' => 'QA small', 'permissions' => [$perm('reservations.view'), $perm('cashiering.credit_bill')]])
            ->assertSessionHasErrors('permissions');
        $this->actingAs($actor)->put("/settings/roles/{$small}", ['code' => 'QSML', 'name' => 'QA small', 'permissions' => [$perm('reservations.view'), $perm('setup.users')]])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('pms_role_permissions')->where('role_id', $small)->count());

        // SUP sınırsız
        $admin = User::create(['username' => 'QSUP', 'name' => 'QA', 'email' => 'qsup2@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => $sup]);
        $this->actingAs($admin)->post('/settings/users', ['username' => 'QNEW2'] + $form($sup))->assertSessionHasNoErrors();

        // Güvenlik G-9: kendisinden yetkili kullanıcının (SUP) şifresini sıfırlayamaz, düzenleyemez, kilidini açamaz; düğmeler görünmez
        $hash = DB::table('pms_users')->where('id', $admin->id)->value('password');
        $this->actingAs($actor)->post("/settings/users/{$admin->id}/password")->assertSessionHas('error');
        $this->assertSame($hash, DB::table('pms_users')->where('id', $admin->id)->value('password'));
        $this->assertNull(session('temp_password'));
        $this->actingAs($actor)->get("/settings/users/{$admin->id}/edit")->assertForbidden();
        $this->actingAs($actor)->put("/settings/users/{$admin->id}", ['username' => 'QSUP', 'name' => 'Ele geçirildi', 'locale' => 'en', 'role_id' => $sup, 'is_active' => 1])
            ->assertSessionHasErrors('is_active');
        $this->assertSame('QA', DB::table('pms_users')->where('id', $admin->id)->value('name'));
        DB::table('pms_users')->where('id', $admin->id)->update(['locked_at' => now()]);
        DB::table('pms_role_permissions')->insert(['role_id' => $mgr, 'permission_id' => $perm('setup.users.unlock')]);
        $this->actingAs($actor)->post("/settings/users/{$admin->id}/unlock")->assertSessionHas('error');
        $list = $this->actingAs($actor)->get('/settings/users')->assertOk()->getContent();
        $this->assertStringNotContainsString(route('setup.users.password', $admin->id).'"', $list);
        $qnew = DB::table('pms_users')->where('username', 'QNEW')->value('id');
        $this->assertStringContainsString(route('setup.users.password', $qnew).'"', $list);   // kendi alt kümesindeki kullanıcı
        $this->actingAs($actor)->post("/settings/users/{$qnew}/password")->assertSessionHas('temp_password');
    }

    public function test_csp_report_is_logged_without_session_or_query_string(): void
    {
        // Güvenlik G-7: tarayıcı ihlali oturumsuz ve CSRF belirteçsiz gönderir; sorgu dizesi (kişisel veri olabilir) loga yazılmaz
        Log::spy();
        $report = ['csp-report' => ['document-uri' => 'https://pms.test/reservations/5?guest=Ali', 'violated-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.test/x.js?token=abc', 'source-file' => 'https://pms.test/reservations/5', 'line-number' => 12]];
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode($report))->assertNoContent();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($msg, $ctx) => $msg === 'CSP ihlali'
            && $ctx['page'] === 'https://pms.test/reservations/5' && $ctx['blocked'] === 'https://evil.test/x.js'
            && $ctx['directive'] === 'script-src-elem' && $ctx['line'] === 12);
        // Bozuk gövde hata vermez
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], 'not json')->assertNoContent();
    }

    public function test_csp_report_passes_real_csrf_stack_and_is_throttled(): void
    {
        // HATA-134: testte CSRF denetimi kapalıdır (runningUnitTests); gerçek ara katmanı açıp dene. Web grubunda PreventRequestForgery var.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->postJson('/logout')->assertStatus(419);   // gerçek CSRF denetimi çalışıyor
        $route = app('router')->getRoutes()->getByName('csp-report');
        $this->assertNotContains(PreventRequestForgery::class, app('router')->gatherRouteMiddleware($route));

        $body = json_encode(['csp-report' => ['document-uri' => 'https://pms.test/x', 'violated-directive' => 'script-src']]);
        for ($i = 1; $i <= 30; $i++) {
            $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body)->assertNoContent();
        }
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body)->assertStatus(429);   // dakikada 30
    }

    public function test_security_headers_and_shared_cache_check(): void
    {
        $this->get('/login')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'same-origin');
        // Güvenlik G-7: HTML sayfasında CSP (varsayılan Report-Only, ayarla uygulanır) ve tarayıcı izinleri; HSTS yalnız HTTPS isteğinde; JSON'da CSP yok
        $this->get('/login')->assertHeader('Content-Security-Policy-Report-Only', SecurityHeaders::CSP.'; report-uri /csp-report')
            ->assertHeaderMissing('Content-Security-Policy')->assertHeader('Permissions-Policy')->assertHeaderMissing('Strict-Transport-Security');
        config(['security.csp_enforce' => true]);
        $this->get('/login')->assertHeader('Content-Security-Policy', SecurityHeaders::CSP)->assertHeaderMissing('Content-Security-Policy-Report-Only');
        config(['security.csp_enforce' => false]);
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', SecurityHeaders::HSTS);
        // Güvenlik G-8: özel disk /storage/{path} rotasıyla verilmez (imzalı olsa da); dosyalar yalnız yetki denetleyen ekranlardan
        $this->assertFalse(app('router')->has('storage.local'));
        $this->assertFalse(collect(app('router')->getRoutes()->getRoutes())->contains(fn ($r) => str_starts_with($r->uri(), 'storage/')));
        $this->getJson('/api/v1/room-types')->assertStatus(401)->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only')->assertHeader('X-Content-Type-Options', 'nosniff');

        config(['cache.default' => 'array']);
        $check = collect(app(MigrationCenter::class)->prerequisites($this->property, false))->firstWhere('key', 'shared_cache');
        $this->assertFalse($check['ok']);
        config(['cache.default' => 'database']);
        $check = collect(app(MigrationCenter::class)->prerequisites($this->property, false))->firstWhere('key', 'shared_cache');
        $this->assertTrue($check['ok']);
    }

    /** HATA-49: sayfadaki her @can ayrı sorgu değil; izin kümesi istekte bir kez okunur. İzin geri alınınca sonraki istekte geçerli (HATA-40). */
    public function test_permissions_are_loaded_once_per_request_and_changes_apply_next_request(): void
    {
        $role = (int) DB::table('pms_roles')->where('code', 'FOM')->value('id');
        $user = User::create(['username' => 'QFOM', 'name' => 'QA', 'email' => 'qfom49@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => $role]);
        $permissionQueries = 0;
        DB::listen(function ($q) use (&$permissionQueries) {
            if (str_contains($q->sql, 'pms_role_permissions')) {
                $permissionQueries++;
            }
        });
        $this->actingAs($user)->get('/reservations')->assertOk();
        $this->assertSame(1, $permissionQueries, 'İzinler istekte bir kez okunmalı');

        $view = (int) DB::table('pms_permissions')->where('code', 'reservations.view')->value('id');
        DB::table('pms_role_permissions')->where('role_id', $role)->where('permission_id', $view)->delete();
        $this->actingAs($user)->get('/reservations')->assertForbidden();
    }

    /** H2-12: /up düz metin, dış kaynak yok (CSP engellemez), oturum çerezi yok; veritabanı / tanı hatasında 503. */
    public function test_health_check_is_self_contained(): void
    {
        $res = $this->get('/up')->assertOk()->assertSee('OK');
        $this->assertStringStartsWith('text/plain', (string) $res->headers->get('Content-Type'));
        $body = (string) $res->getContent();
        foreach (['<script', '<link', 'http://', 'https://', 'cdn'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
        $this->assertEmpty($res->headers->getCookies());

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Events\DiagnosingHealth::class, fn () => throw new \RuntimeException('kuyruk yok'));
        $this->get('/up')->assertStatus(503)->assertSee('FAIL');
    }

    /** docs/27 §27.8: tek sunucu, vekile güvenilmez; X-Forwarded-For ile giriş sınırının IP'si değiştirilemez. */
    public function test_forwarded_headers_are_not_trusted(): void
    {
        \Illuminate\Support\Facades\RateLimiter::clear('login:ip:10.9.9.9');
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->withHeaders(['X-Forwarded-For' => '6.6.6.6', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'https'])
            ->post('/login', ['login' => 'YOKBOYLEBIRI', 'password' => 'yanlis'])->assertSessionHasErrors('login');

        $this->assertSame(1, \Illuminate\Support\Facades\RateLimiter::attempts('login:ip:10.9.9.9'));
        $this->assertSame(0, \Illuminate\Support\Facades\RateLimiter::attempts('login:ip:6.6.6.6'));
        $this->assertNotSame('evil.example', request()->getHost());
        $this->assertFalse(request()->isSecure());
    }
}
