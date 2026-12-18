<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as Router;

/**
 * Düşük q: bağlantı yalnız kullanıcının açabileceği ekrana verilir. Hedef rotanın `permission:` ara katmanları (pms:route-permissions
 * tablosu, docs/27) oturumdaki kullanıcı için denetlenir; geçmiyorsa bağlantı düz metin olur (`<x-route-link>`, `@routeAllowed`).
 * Denetçide yapılan ek denetimler (ALLOWLIST) burada görülmez; o rotalar açık sayılır.
 */
class RouteAccess
{
    /** @var array<string, list<string>> rota adı => izinler */
    private static array $perms = [];

    /** Ad verilmiş rotayı kullanıcı açabilir mi? */
    public static function allows(string $name): bool
    {
        $route = Router::getRoutes()->getByName($name);

        return $route === null || self::passes(self::$perms[$name] ??= self::permissions($route));
    }

    /** Uygulama içi adres (ör. /reservations/12) GET ile açılabilir mi? Rota bulunamazsa açık sayılır. */
    public static function allowsUrl(string $url): bool
    {
        try {
            $route = Router::getRoutes()->match(Request::create($url, 'GET'));
        } catch (\Throwable) {
            return true;
        }

        return self::passes(self::permissions($route));
    }

    /** @return list<string> */
    public static function permissions(Route $route): array
    {
        return array_values(array_map(fn ($m) => substr($m, 11), array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'permission:'))));
    }

    /** @param list<string> $perms */
    private static function passes(array $perms): bool
    {
        foreach ($perms as $code) {
            if (! Gate::allows('permission', $code)) {
                return false;
            }
        }

        return true;
    }

    /** Bağlantı biçimini (altı çizili, bağlantı rengi, üzerine gelince) düz metin için atar; yerleşim sınıfları kalır. */
    public static function plainClass(string $class): string
    {
        return implode(' ', array_filter(preg_split('/\s+/', trim($class)) ?: [], fn ($c) => $c !== '' && ! preg_match('/^(underline|hover:.*|text-brand-\d+|cursor-pointer)$/', $c)));
    }
}
