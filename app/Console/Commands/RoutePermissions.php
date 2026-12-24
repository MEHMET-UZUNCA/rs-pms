<?php

namespace App\Console\Commands;

use App\Http\Controllers\LegacyRedirectController;
use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\RequireApiScope;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * Güvenlik (docs/27 §27.2): rota → izin tablosu. Oturum açmış kullanıcının her rotası ya `permission:` ara katmanıyla ya da denetçide
 * (ALLOWLIST: neden yazılı) yetki denetler; tablo docs/27'ye bu komutla yazılır, test (RoutePermissionMatrixTest) eksik rotayı yakalar.
 */
class RoutePermissions extends Command
{
    protected $signature = 'pms:route-permissions {--markdown : docs/27 için Markdown tablo}';

    protected $description = 'Rota → izin tablosu (yetki denetimi olmayan rotayı gösterir)';

    /** Ara katmanda izin olmadan da güvenli rotalar: herkese açık, yalnız oturum ya da denetçide izin. Anahtar rota adı ya da "YÖNTEM /adres"; değer: neden. */
    public const ALLOWLIST = [
        'login' => 'Giriş ekranı (misafir)', 'POST /login' => 'Giriş (misafir; kullanıcı ve IP başına sınır)', 'login.background' => 'Giriş ekranı arka planı (herkese açık resim)', 'login.logo' => 'Otelin logosu (herkese açık resim)',
        'csp-report' => 'Tarayıcının CSP ihlal bildirimi (oturumsuz; IP başına sınır, yalnız log)',
        'session.state' => 'Oturum bekçisi: yalnız kendi kullanıcı no ve form belirteci (oturumsuz da; dakikada 60)',
        'logout' => 'Çıkış (yalnız oturum)', 'password.edit' => 'Kendi şifresini değiştirme (yalnız oturum)', 'password.update' => 'Kendi şifresini değiştirme (yalnız oturum)',
        'locale' => 'Arayüz dili (giriş ekranında da; yalnız oturum ve kendi kaydı)', 'home' => 'Ana ekran: kutular izne göre (denetçide)', 'shortcuts' => 'Kısayol listesi (statik)',
        'reports.index' => 'Raporlar: liste ve rapor, rapor grubunun izniyle (denetçide)', 'front-office.house-status' => 'reservations.view ya da housekeeping.view (denetçide)',
        'rooms.discrepancies' => 'housekeeping.view ya da reservations.view (denetçide)', 'rooms.discrepancies.note' => 'housekeeping.hk_occupancy ya da reservations.edit (denetçide)',
        'rooms.history' => 'housekeeping.view ya da reservations.view (denetçide)',
        'reports.saved.store' => 'Favori rapor kaydetme: raporun grubunun izni, paylaşmak reports.saved_share (denetçide)',
        'reports.saved.run' => 'Favori raporu açma: kendi ya da paylaşılan, raporun grubunun izniyle (denetçide)',
        'reports.saved.destroy' => 'Favori rapor silme: kendi; paylaşılan reports.saved_share ile (denetçide)',
    ];

    public function handle(): int
    {
        $rows = self::rows();
        if ($this->option('markdown')) {
            $this->line('| Yöntem | Adres | Ad | Yetki |');
            $this->line('|---|---|---|---|');
            foreach ($rows as $r) {
                $this->line("| {$r['method']} | `{$r['uri']}` | {$r['name']} | {$r['guard']} |");
            }

            return self::SUCCESS;
        }
        $this->table(['Yöntem', 'Adres', 'Ad', 'Yetki'], array_map(fn ($r) => [$r['method'], $r['uri'], $r['name'], $r['guard']], $rows));
        $missing = array_filter($rows, fn ($r) => $r['guard'] === '');
        $missing ? $this->error(count($missing).' rotada yetki denetimi yok.') : $this->info('Bütün rotalarda yetki denetimi var.');

        return $missing ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Eski Türkçe yönlendirmeler (301) dışındaki rotalar ve yetki denetimi; denetim yoksa guard boş.
     *
     * @return list<array{method: string, uri: string, name: string, guard: string}>
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if ($route->getActionName() === LegacyRedirectController::class || $route->uri() === 'up') {
                continue;
            }
            $mw = $route->gatherMiddleware();
            $perms = array_map(fn ($m) => substr($m, 11), array_values(array_filter($mw, fn ($m) => is_string($m) && str_starts_with($m, 'permission:'))));
            $api = in_array(AuthenticateApiClient::class, $mw, true);
            $scope = array_values(array_filter($mw, fn ($m) => is_string($m) && str_starts_with($m, RequireApiScope::class.':')));
            $guard = match (true) {
                $perms !== [] => implode(' + ', $perms),
                $api => 'API anahtarı'.($scope ? ', kapsam '.substr($scope[0], strlen(RequireApiScope::class) + 1) : ''),
                isset(self::ALLOWLIST[$route->getName() ?? '']) => '— '.self::ALLOWLIST[$route->getName()],
                isset(self::ALLOWLIST[$key = implode('|', array_diff($route->methods(), ['HEAD'])).' /'.ltrim($route->uri(), '/')]) => '— '.self::ALLOWLIST[$key],
                default => '',
            };
            $rows[] = ['method' => implode('|', array_diff($route->methods(), ['HEAD'])), 'uri' => '/'.ltrim($route->uri(), '/'), 'name' => (string) $route->getName(), 'guard' => $guard];
        }
        usort($rows, fn ($a, $b) => [$a['uri'], $a['method']] <=> [$b['uri'], $b['method']]);

        return $rows;
    }
}
