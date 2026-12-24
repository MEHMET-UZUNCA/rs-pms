<?php

namespace App\Support\Http;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * QA bh: oturum bittiğinde kullanıcı nedenini görür (tarayıcı bekçisi session.js çalışmadıysa son güvence). Girişten sonra Laravel'in
 * "intended" adresi aynı sayfaya döndürür. Gönderilen form içeriği (kart, kimlik, not) sunucuda saklanmaz.
 */
final class SessionNotice
{
    /** Oturumsuz isteğin gideceği giriş adresi; uygulama içinden gelen istekte iletiyle. */
    public static function loginUrl(Request $request): string
    {
        $inside = str_starts_with((string) $request->headers->get('referer'), $request->getSchemeAndHttpHost().'/');
        if ($request->hasSession() && $inside && ! $request->expectsJson() && ! $request->is('logout')) {
            $request->session()->flash('session_notice', __($request->isMethodSafe() ? 'pms.session.ended' : 'pms.session.ended_unsaved'));
        }

        return '/login';
    }

    /** 419: belirteci eskimiş form. Oturum açıksa aynı sayfaya, değilse giriş ekranına. */
    public static function expiredForm(Request $request): ?RedirectResponse
    {
        if (! $request->hasSession()) {
            return null;
        }
        if ($request->user()) {
            return back()->with('error', __('pms.session.stale_form'));
        }
        if ($request->is('login', 'logout')) {
            return redirect('/login')->with('session_notice', __('pms.session.ended'));
        }

        return redirect()->guest(self::loginUrl($request));
    }
}
