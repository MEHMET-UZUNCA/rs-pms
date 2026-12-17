<?php

namespace App\Http\Middleware;

use App\Support\Http\LegacyQuery;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Eski Türkçe sorgu parametrelerini İngilizce adlarına çevirir (yer imleri ve eski bağlantılar için; bkz. LegacyQuery). */
class TranslateLegacyQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        $query = $request->query->all();
        if ($query !== []) {
            $route = $request->route();
            $translated = LegacyQuery::translate($query, $route?->defaults['_target'] ?? $route?->getName());   // eski yol: hedef ekranın adları
            if ($translated !== $query) {
                $request->query->replace($translated);
                $request->server->set('QUERY_STRING', http_build_query($translated, '', '&', PHP_QUERY_RFC3986));
            }
        }

        return $next($request);
    }
}
