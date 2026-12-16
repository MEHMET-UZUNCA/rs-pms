<?php

namespace Tests\Feature\Http;

use App\Support\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** İngilizce adresler: eski Türkçe GET adresleri yeni adrese 301 ile yönlenir; diller lang/ klasöründen bulunur. */
class LegacyPathsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_old_turkish_path_redirects_permanently_to_its_new_route(): void
    {
        $map = config('legacy_paths');
        $this->assertGreaterThan(100, count($map));
        foreach ($map as $old => $name) {
            $this->assertTrue(Route::has($name), "$old → $name");
            $params = [];
            $path = preg_replace_callback('/\{(\w+)\??\}/', function ($m) use (&$params) {
                $params[$m[1]] = '7';

                return '7';
            }, $old);
            $new = route($name, $params);
            $this->assertNotSame(url($path), $new, $old);
            $this->get('/'.$path.'?a=1&b=x')->assertStatus(301)->assertRedirect($new.'?a=1&b=x');
        }
    }

    public function test_web_paths_are_english(): void
    {
        $turkish = ['rezervasyon', 'profiller', 'kasa', 'folyo', 'musaitlik', 'ayarlar', 'cari', 'giris', 'cikis', 'duzenle', 'yeni', 'sil', 'ozet'];
        foreach (Route::getRoutes() as $route) {
            if ($route->getControllerClass() === \App\Http\Controllers\LegacyRedirectController::class) {
                continue;
            }
            $this->assertEmpty(array_intersect(explode('/', $route->uri()), $turkish), $route->uri());
            // tek önek: kasa ekranları cashier/…, rezervasyonsuz hesaplar financial-accounts/…, cari hesaplar accounts-receivable/…
            $this->assertDoesNotMatchRegularExpression('#^(cashiering|accounts)(/|$)#', $route->uri());
        }
        $this->assertSame('/reservations/new', route('reservations.create', [], false));
        $this->assertSame(['/cashier/postings', '/financial-accounts/new'], [route('cashiering.posting', [], false), route('accounts.create', [], false)]);
        $this->get('/login')->assertOk();
        $this->get('/settings/outlets')->assertRedirect('/login');
    }

    public function test_languages_are_discovered_from_lang_folders(): void
    {
        $this->assertSame(['en' => 'English', 'tr' => 'Türkçe'], config('app.locales'));

        $dir = sys_get_temp_dir().'/rs-lang-'.uniqid();
        foreach (['tr' => 'Türkçe', 'de' => 'Deutsch', 'en' => 'English'] as $code => $label) {
            mkdir("$dir/$code", 0777, true);
            file_put_contents("$dir/$code/pms.php", "<?php return [];");
            file_put_contents("$dir/$code/meta.php", "<?php return ['name' => '$label'];");
        }
        mkdir("$dir/vendor/x", 0777, true);   // paket çevirileri dil değildir
        mkdir("$dir/ru");                      // pms.php yoksa dil sayılmaz
        $this->assertSame(['en' => 'English', 'de' => 'Deutsch', 'tr' => 'Türkçe'], Locales::discover($dir));
        exec('rm -rf '.escapeshellarg($dir));
    }

    public function test_lang_check_reports_no_missing_keys(): void
    {
        $this->artisan('pms:lang-check')->expectsOutputToContain('Eksik anahtar yok.')->assertSuccessful();
        $this->artisan('pms:lang-check', ['locale' => 'xx'])->assertFailed();
    }
}
