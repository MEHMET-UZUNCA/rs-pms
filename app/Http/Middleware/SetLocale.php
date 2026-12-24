<?php

namespace App\Http\Middleware;

use App\Support\GlobalSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Arayüz dili: kullanıcının seçtiği dil, yoksa oturumdaki seçim, yoksa Genel ayarlar → Otel "Startup language" (giriş
 * ekranı), yoksa varsayılan (İngilizce). Desteklenen diller: config('app.locales'). */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = array_keys(config('app.locales', ['en' => 'English']));
        $locale = $request->user()?->locale ?? $request->session()->get('locale') ?? ($request->user() ? null : $this->startup());
        app()->setLocale(in_array($locale, $supported, true) ? $locale : config('app.locale'));

        return $next($request);
    }

    /** Oturum açılmadan otel seçilmez: ilk etkin tesisin ayarı. Veritabanı yoksa giriş ekranı varsayılan dille açılır. */
    private function startup(): ?string
    {
        return rescue(function () {
            $property = DB::table('pms_properties')->where('is_active', true)->min('id');

            return $property ? GlobalSettings::value((int) $property, 'generic', 'startup_language') : null;
        }, null, false);
    }
}
