<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Domain\DomainTestCase;

/** Tester senaryoları: açık oturumda yetki / kullanıcı / şifre değişikliği ve hatalı giriş kilidi. */
class SessionSecurityScenarioTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->user = User::create(['username' => 'QFO', 'name' => 'QA FO', 'email' => 'qfo@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
    }

    private function login(string $password = 'Gizli-sifre1', string $login = 'QFO')
    {
        return $this->post('/login', ['login' => $login, 'password' => $password]);
    }

    public function test_role_change_applies_on_next_request(): void
    {
        $this->login()->assertRedirect();
        $this->get('/reservations')->assertOk();
        DB::table('pms_user_properties')->where('user_id', $this->user->id)->update(['role_id' => DB::table('pms_roles')->where('code', 'HKA')->value('id')]);
        $this->get('/reservations')->assertForbidden();
    }

    public function test_property_access_removed_while_logged_in(): void
    {
        $this->login();
        DB::table('pms_user_properties')->where('user_id', $this->user->id)->delete();
        // Koordinatör kararı: hiçbir tesise yetkisi kalmayan kullanıcının oturumu kapanır (403 yerine giriş ekranı)
        $this->get('/reservations')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_deactivated_user_is_thrown_out_of_open_session(): void
    {
        $this->login();
        $this->get('/reservations')->assertOk();
        DB::table('pms_users')->where('id', $this->user->id)->update(['is_active' => false]);
        $r = $this->get('/reservations');
        $this->assertTrue($r->isRedirect(route('login')) || $r->status() === 403,
            'Pasif yapılan kullanıcı açık oturumla çalışmaya devam ediyor (HTTP '.$r->status().')');
    }

    public function test_password_change_by_admin_ends_other_sessions(): void
    {
        $this->login();
        $this->get('/reservations')->assertOk();
        // Yönetici şifreyi sıfırladı (ör. ayrılan personel / şifre çalındı)
        DB::table('pms_users')->where('id', $this->user->id)->update(['password' => Hash::make('Baska-sifre2')]);
        $r = $this->get('/reservations');
        $this->assertTrue($r->isRedirect(route('login')), 'Şifre değişti ama eski oturum geçerli (HTTP '.$r->status().')');
    }

    public function test_five_wrong_passwords_then_throttled_even_with_correct_password(): void
    {
        GlobalSettings::save($this->property, 'generic', ['login_lockout_attempts' => 0], null);   // yalnız süreli sınır (kilit kapalı)
        for ($i = 0; $i < 5; $i++) {
            $this->login('yanlis'.$i)->assertSessionHasErrors('login');
        }
        $this->login()->assertSessionHasErrors('login');   // doğru şifre de kilit süresince reddedilir
        $this->assertGuest();
        $this->travel(61)->seconds();
        $this->login()->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_throttle_is_per_user_not_bypassed_by_case_or_email(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('yanlis'.$i, $i % 2 ? 'qfo' : 'QFO');
        }
        $this->login('Gizli-sifre1', 'qfo@rocks.test');   // aynı kullanıcı, e-posta ile
        $this->assertGuest('web');
    }

    public function test_inactive_user_cannot_log_in_and_message_does_not_reveal_it(): void
    {
        DB::table('pms_users')->where('id', $this->user->id)->update(['is_active' => false]);
        $a = $this->login()->assertSessionHasErrors('login');
        $this->assertGuest();
        $msgInactive = session('errors')->first('login');
        $this->login('yanlis')->assertSessionHasErrors('login');
        $this->assertSame(session('errors')->first('login'), $msgInactive);
    }

    /** EKSIK-43: art arda 5 hatalı şifrede hesap kilitlenir; süre geçse de doğru şifreyle girilemez, yönetici açar. */
    public function test_account_locks_after_failed_logins_and_admin_unlocks(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login('yanlis'.$i);
        }
        $this->login()->assertSessionHasNoErrors();   // 4 hata + doğru şifre: sayaç sıfırlanır
        $this->assertSame(0, (int) DB::table('pms_users')->where('id', $this->user->id)->value('failed_login_count'));
        $this->post('/logout');

        for ($i = 0; $i < 5; $i++) {
            $this->login('yanlis'.$i)->assertSessionHasErrors('login');
        }
        $this->assertNotNull(DB::table('pms_users')->where('id', $this->user->id)->value('locked_at'));
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'user')->where('auditable_id', $this->user->id)->where('action', 'locked')->exists());
        $this->travel(2)->minutes();
        $this->login()->assertSessionHasErrors(['login' => __('pms.login.failed')]);   // aynı mesaj
        $this->assertGuest();

        $admin = User::create(['username' => 'QSUP', 'name' => 'QA SUP', 'email' => 'qsup@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $this->actingAs($admin)->get('/settings/users')->assertOk()->assertSee('data-locked', false)->assertSee(__('pms.users.unlock'));
        $foa = User::create(['username' => 'QFOA', 'name' => 'QA FOA', 'email' => 'qfoa@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $foa->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($foa)->post("/settings/users/{$this->user->id}/unlock")->assertForbidden();
        $this->actingAs($admin)->post("/settings/users/{$this->user->id}/unlock")->assertSessionHas('status', __('pms.users.unlocked', ['name' => 'QFO']));
        $this->assertSame([null, 0], array_values((array) DB::table('pms_users')->where('id', $this->user->id)->first(['locked_at', 'failed_login_count'])));
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $this->user->id)->where('action', 'unlocked')->where('user_id', $admin->id)->exists());
        $this->post('/logout');
        $this->login()->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    /** HATA-41: kendi şifresini değiştiren kullanıcının bu oturumu açık kalır, diğer oturumu kapanır; "beni hatırla" anahtarı değişir. */
    public function test_own_password_change_keeps_this_session_and_ends_the_other(): void
    {
        $this->login()->assertRedirect();
        $other = session()->all();   // ikinci tarayıcının oturumu
        $remember = DB::table('pms_users')->where('id', $this->user->id)->value('remember_token');
        $this->put('/password', ['current_password' => 'Gizli-sifre1', 'password' => 'Yeni-sifre22', 'password_confirmation' => 'Yeni-sifre22'])->assertRedirect(route('home'));
        $this->get('/reservations')->assertOk();
        $this->assertNotSame($remember, DB::table('pms_users')->where('id', $this->user->id)->value('remember_token'));

        $this->flushSession();
        $this->withSession($other)->get('/reservations')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /** Güvenlik G-2: bilinmeyen, pasif ve kilitli kullanıcıda da şifre özeti denetlenir (cevap süresi hesabı açığa çıkarmaz). */
    public function test_password_hash_is_checked_for_unknown_inactive_and_locked_users(): void
    {
        $this->user->forceFill(['is_active' => false])->save();
        Hash::spy();
        $this->login('Yanlis-sifre1', 'YOKBOYLEBIRI')->assertSessionHasErrors(['login' => __('pms.login.failed')]);
        $this->login('Gizli-sifre1')->assertSessionHasErrors(['login' => __('pms.login.failed')]);
        Hash::shouldHaveReceived('check')->twice();
    }

    /** Güvenlik G-6: "Beni hatırla" 12 saat; APP_URL https ise oturum çerezi Secure. */
    public function test_remember_cookie_lasts_one_shift_and_cookie_is_secure_on_https(): void
    {
        $response = $this->post('/login', ['login' => 'QFO', 'password' => 'Gizli-sifre1', 'remember' => 1])->assertRedirect();
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(now()->addMinutes(720)->getTimestamp(), $cookie->getExpiresTime(), 60);

        [$server, $env] = [$_SERVER['APP_URL'] ?? null, $_ENV['APP_URL'] ?? null];
        foreach (['https://pms.rocks.local' => true, 'http://localhost' => false] as $url => $secure) {
            $_SERVER['APP_URL'] = $_ENV['APP_URL'] = $url;
            $this->assertSame($secure, (require base_path('config/session.php'))['secure'], $url);
        }
        foreach ([[&$_SERVER, $server], [&$_ENV, $env]] as [&$bag, $value]) {
            if ($value === null) {
                unset($bag['APP_URL']);
            } else {
                $bag['APP_URL'] = $value;
            }
        }
    }
}
