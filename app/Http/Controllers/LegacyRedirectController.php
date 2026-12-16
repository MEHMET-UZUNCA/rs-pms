<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Eski Türkçe GET adresleri (config/legacy_paths.php) yeni İngilizce adrese kalıcı (301) yönlenir. Rota parametreleri aynı adla
 * aktarılır, sorgu dizesi korunur.
 */
class LegacyRedirectController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $route = $request->route();
        $params = array_filter($route->parameters(), fn ($v, $k) => $k !== '_target' && $v !== null, ARRAY_FILTER_USE_BOTH);
        $url = route($route->defaults['_target'], $params);
        $query = $request->getQueryString();

        return redirect()->to($query ? $url.'?'.$query : $url, 301);
    }
}
