<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActiveSession;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use App\Support\LoginAppearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fidelio giriş penceresi: kullanıcı adı (ya da e-posta) ve şifre. */
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login', ['look' => LoginAppearance::get(), 'hotel' => LoginAppearance::property()]);
    }

    /** Kullanıcı başına art arda hatalı deneme sınırı (1 dakika) ve IP başına üst sınır (5 dakika). */
    public const USER_ATTEMPTS = 5;

    public const IP_ATTEMPTS = 30;

    public function login(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string']]);
        $login = trim($data['login']);
        $field = str_contains($login, '@') ? 'email' : 'username';
        $user = User::query()->where($field, $field === 'username' ? Str::upper($login) : Str::lower($login))->first();

        // Sayaç kullanıcıya bağlı (kullanıcı adı / e-posta / büyük-küçük harf aynı sayaç); bilinmeyen ad için yazılan + IP (HATA-42)
        $key = $user ? 'login:user:'.$user->id : 'login:'.Str::lower($login).'|'.$request->ip();
        $ipKey = 'login:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::USER_ATTEMPTS) || RateLimiter::tooManyAttempts($ipKey, self::IP_ATTEMPTS)) {
            $seconds = max(RateLimiter::availableIn($key), RateLimiter::tooManyAttempts($ipKey, self::IP_ATTEMPTS) ? RateLimiter::availableIn($ipKey) : 0);
            throw ValidationException::withMessages(['login' => __('pms.login.throttled', ['seconds' => $seconds])]);
        }

        // Pasif, kilitli ya da yanlış şifre: hepsinde aynı mesaj (hesabın durumu açığa çıkmaz). Güvenlik G-2: şifre her durumda
        // denetlenir (bilinmeyen kullanıcıda sahte özetle), cevap süresinden kullanıcının varlığı ya da durumu anlaşılmaz.
        $valid = Hash::check($data['password'], $user ? (string) $user->password : self::dummyHash());
        if (! $user || ! $user->is_active || $user->locked_at !== null || ! $valid) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 300);
            if ($user && $user->is_active && $user->locked_at === null) {
                $this->failedAttempt($user);
            }
            throw ValidationException::withMessages(['login' => __('pms.login.failed')]);
        }

        RateLimiter::clear($key);
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->put(EnsureActiveSession::SESSION_KEY, EnsureActiveSession::fingerprint($user->getAuthIdentifier(), $user->getAuthPassword()));
        DB::table('pms_users')->where('id', $user->id)->update(['last_login_at' => now(), 'failed_login_count' => 0]);

        return $request->expectsJson() ? response()->json(['user' => $user->id]) : redirect()->intended(route('home'));   // JSON: yerinde yeniden giriş (session.js)
    }

    /** Oturum bekçisi (session.js): açık oturumun kullanıcısı ve form belirteci; istek oturumun süresini uzatır. Oturum yoksa kullanıcı boş. */
    public function state(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()?->id, 'token' => $request->session()->token()])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Suite8 gibi: art arda N hatalı şifrede hesap kilitlenir, yönetici açar (EKSIK-43). N, kullanıcının ilk tesisinin
     * Global Settings → Hotel "Hatalı girişte kilit" değeri (0 = kapalı).
     */
    private function failedAttempt(User $user): void
    {
        $count = (int) $user->failed_login_count + 1;
        $propertyId = DB::table('pms_user_properties')->where('user_id', $user->id)->min('property_id');
        $limit = $propertyId ? (int) GlobalSettings::value((int) $propertyId, 'generic', 'login_lockout_attempts') : 0;
        $lock = $limit > 0 && $count >= $limit;
        DB::table('pms_users')->where('id', $user->id)->update(['failed_login_count' => $count] + ($lock ? ['locked_at' => now()] : []));
        if ($lock) {
            Audit::record('user', $user->id, 'locked', null, ['failed_login_count' => $count], null, $propertyId ? (int) $propertyId : null);
        }
    }

    /** Bilinmeyen kullanıcı adında karşılaştırılan özet: rastgele bir değerin bcrypt (12 tur) özeti, hiçbir şifreye karşılık gelmez. */
    private static function dummyHash(): string
    {
        return '$2y$12$Bd06f5LA6NmDVLVljaMFxeFBQa9YAvek6/F6gbMEIow/IBxRcFzLa';
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
