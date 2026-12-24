<?php

namespace Tests\Feature\Http;

use App\Console\Commands\RoutePermissions;
use App\Http\Controllers\LegacyRedirectController;
use App\Http\Middleware\AuthenticateApiClient;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Güvenlik (docs/27 §27.2): her rota yetki denetler; yeni rota izinsiz eklenirse bu test kırılır. */
class RoutePermissionMatrixTest extends TestCase
{
    /** Oturum gerektirmeyen rotalar (giriş ekranı, dil, CSP bildirimi). */
    private const GUEST = ['login', 'POST /login', 'login.background', 'login.logo', 'locale', 'csp-report', 'session.state'];

    /** Yalnız *.view izniyle korunan veri değiştiren rotalar: bilerek (kullanılabilirlik yeniden hesap, kendi rezervasyon tercihi). */
    private const VIEW_ONLY_WRITES = ['availability.rebuild', 'reservations.preferences'];

    public function test_every_route_has_a_permission_check(): void
    {
        $rows = RoutePermissions::rows();
        $this->assertGreaterThan(300, count($rows));
        $missing = array_map(fn ($r) => "{$r['method']} {$r['uri']}", array_filter($rows, fn ($r) => $r['guard'] === ''));
        $this->assertSame([], array_values($missing), 'İzin denetimi olmayan rota: RoutePermissions::ALLOWLIST ya da permission: ekleyin');
        $this->assertSame(0, $this->artisan('pms:route-permissions')->run());
    }

    public function test_allowlist_entries_exist(): void
    {
        $keys = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $keys[] = (string) $route->getName();
            $keys[] = implode('|', array_diff($route->methods(), ['HEAD'])).' /'.ltrim($route->uri(), '/');
        }
        foreach (array_keys(RoutePermissions::ALLOWLIST) as $key) {
            $this->assertContains($key, $keys, "ALLOWLIST'te olmayan rota: {$key}");
        }
    }

    public function test_only_guest_routes_skip_auth_and_view_permission_rarely_guards_writes(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            $methods = array_diff($route->methods(), ['HEAD']);
            $key = implode('|', $methods).' /'.ltrim($route->uri(), '/');
            if ($route->getActionName() === LegacyRedirectController::class || $route->uri() === 'up' || in_array(AuthenticateApiClient::class, $mw, true)
                || in_array($route->getName(), self::GUEST, true) || in_array($key, self::GUEST, true)) {
                continue;
            }
            $this->assertContains('auth', $mw, "Oturumsuz rota: {$key}");
            $this->assertContains('property', $mw, "Tesis denetimi olmayan rota: {$key}");

            $perms = array_values(array_filter($mw, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')));
            if ($methods !== ['GET'] && $perms !== [] && collect($perms)->every(fn ($p) => str_ends_with($p, '.view'))) {
                $this->assertContains($route->getName(), self::VIEW_ONLY_WRITES, "Veri değiştiren rota yalnız görüntüleme izniyle: {$key}");
            }
        }
    }
}
