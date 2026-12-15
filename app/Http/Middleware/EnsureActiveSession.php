<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Açık oturum her istekte denetlenir (HATA-40/41): kullanıcı pasif yapıldıysa, kilitlendiyse, hiçbir tesise yetkisi kalmadıysa ya da
 * şifresi (kendisi ya da yönetici tarafından) değiştiyse oturum kapanır ve giriş ekranına dönülür.
 */
class EnsureActiveSession
{
    public const SESSION_KEY = 'auth_password_fingerprint';

    /** Oturuma yazılan değer: kullanıcı + şifre özetinin HMAC'i (şifre özeti oturuma yazılmaz). */
    public static function fingerprint(int|string $userId, ?string $passwordHash): string
    {
        return $userId.':'.hash_hmac('sha256', $userId.'|'.$passwordHash, (string) config('app.key'));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $request->hasSession()) {
            return $next($request);
        }

        // Bellekteki modele değil veritabanına bakılır (uzun yaşayan işçi / aynı istekte değişiklik)
        $row = DB::table('pms_users')->where('id', $user->getAuthIdentifier())->first(['is_active', 'locked_at', 'password']);
        $ended = ! $row || ! $row->is_active || $row->locked_at !== null
            || ! DB::table('pms_user_properties')->where('user_id', $user->getAuthIdentifier())->exists();
        if (! $ended) {
            $current = self::fingerprint($user->getAuthIdentifier(), $row->password);
            $stored = (string) $request->session()->get(self::SESSION_KEY, '');
            if (! str_starts_with($stored, $user->getAuthIdentifier().':')) {
                $request->session()->put(self::SESSION_KEY, $current);   // önceki sürümden kalan oturum / beni hatırla
            } elseif (! hash_equals($stored, $current)) {
                $ended = true;
            }
        }
        if (! $ended) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($request->expectsJson()) {
            return response()->json(['message' => __('pms.login.session_ended')], 401);
        }

        return redirect()->route('login')->withErrors(['login' => __('pms.login.session_ended')]);
    }
}
