<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sayfanın arka planda yaptığı okuma isteği (satır özeti, arama) oturumdaki bir sonraki sayfaya ait iletiyi tüketmez: işlem ile sayfa
 * yenilenmesi arasına girerse soru penceresi ya da sonuç iletisi kaybolurdu.
 */
class KeepFlashOnBackgroundRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && ($request->ajax() || $request->expectsJson()) && $request->hasSession()) {
            $request->session()->reflash();
        }

        return $next($request);
    }
}
