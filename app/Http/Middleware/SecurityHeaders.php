<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Güvenlik başlıkları (docs/27, docs/15 §15.3):
 *  - Her cevap: çerçeveye gömme yalnız aynı site, MIME tahmini kapalı, yönlendiren bilgisi yalnız aynı site, tarayıcı izinleri kapalı.
 *  - HTML sayfaları (G-7): Content-Security-Policy — kaynaklar yalnız bu sunucudan; satır içi betik / stil (onsubmit, onclick, style="")
 *    kullanıldığı için 'unsafe-inline' açık, eval yok; form yalnız bu siteye, eklenti (object) yok. Varsayılan Report-Only: tarayıcı
 *    engellemez, ihlali /csp-report'a bildirir (loga yazılır); `security.csp_enforce` (CSP_ENFORCE=true) açılınca uygulanır.
 *    Vite geliştirme sunucusu açıkken CSP eklenmez. PDF / dosya cevaplarına eklenmez (ekler kendi başlığını koyar).
 *  - HTTPS isteği (G-7): Strict-Transport-Security bir yıl.
 */
class SecurityHeaders
{
    public const HEADERS = ['X-Frame-Options' => 'SAMEORIGIN', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()'];

    public const CSP = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
        ."font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public const HSTS = 'max-age=31536000';

    /** Report-Only kipinde tarayıcının ihlal bildirdiği adres (CspReportController). */
    public const REPORT_URI = '/csp-report';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
        $html = str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html');
        if ($html && ! $response->headers->has('Content-Security-Policy') && ! Vite::isRunningHot()) {
            config('security.csp_enforce')
                ? $response->headers->set('Content-Security-Policy', self::CSP)
                : $response->headers->set('Content-Security-Policy-Report-Only', self::CSP.'; report-uri '.self::REPORT_URI);
        }
        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }
}
