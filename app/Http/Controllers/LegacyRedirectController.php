<?php

namespace App\Http\Controllers;

use App\Support\Http\LegacyQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Eski Türkçe GET adresleri (config/legacy_paths.php) yeni İngilizce adrese kalıcı (301) yönlenir. Rota parametreleri aynı adla
 * aktarılır; sorgu dizesi korunur, eski Türkçe parametre adları ve değerleri İngilizceye çevrilir (LegacyQuery).
 */
class LegacyRedirectController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $route = $request->route();
        $params = array_filter($route->parameters(), fn ($v, $k) => $k !== '_target' && $v !== null, ARRAY_FILTER_USE_BOTH);
        $url = route($route->defaults['_target'], $params);
        $query = LegacyQuery::translate($request->query->all(), $route->defaults['_target']);   // eski sorgu adları da

        return redirect()->to($query ? $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $url, 301);
    }
}
