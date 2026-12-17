<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\Http\LegacyQuery;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/** Sorgu parametreleri İngilizce; eski Türkçe adlar ve değerler (yer imleri) okunmaya devam eder, eski yoldan yönlendirmede çevrilir. */
class LegacyQueryTest extends DomainTestCase
{
    public function test_translation_rules(): void
    {
        $this->assertSame(['f' => 'in-house', 'name' => 'Yılmaz', 'from' => '01.12.2026'],
            LegacyQuery::translate(['f' => 'iceride', 'ad' => 'Yılmaz', 'bas' => '01.12.2026'], 'reservations.navigator'));
        // ekrana göre: uyandırma ve seyir defterinde "gun" tarih, diğerlerinde gün sayısı
        $this->assertSame(['date' => '02.12.2026'], LegacyQuery::translate(['gun' => '02.12.2026'], 'wake-up.index'));
        $this->assertSame(['date' => '02.12.2026', 'days' => '7'], LegacyQuery::translate(['gun' => '02.12.2026', 'sure' => '7'], 'logbook.index'));
        $this->assertSame(['days' => '14'], LegacyQuery::translate(['gun' => '14'], 'availability.index'));
        $this->assertSame(['type' => '3'], LegacyQuery::translate(['tip' => '3'], 'ar.index'));
        $this->assertSame(['room_type' => '3'], LegacyQuery::translate(['tip' => '3'], 'front-office.room-rack'));
        $this->assertSame(['f' => 'dirty', 'floor' => '2'], LegacyQuery::translate(['f' => 'kirli', 'kat' => '2'], 'housekeeping.mobile'));
        $this->assertSame(['type' => 'company', 'q' => 'Rocks'], LegacyQuery::translate(['tur' => 'firma', 'q' => 'Rocks'], 'reservations.profiles'));
        // yeni ad varsa eski ad yok sayılır; bilinmeyen parametreler olduğu gibi kalır
        $this->assertSame(['name' => 'Yeni', 'r' => 'arrivals'], LegacyQuery::translate(['ad' => 'Eski', 'name' => 'Yeni', 'r' => 'arrivals'], 'reports.index'));
        $this->assertSame(['f' => 'upcoming'], LegacyQuery::translate(['f' => 'upcoming'], 'reservations.navigator'));
    }

    public function test_old_and_new_parameters_give_the_same_screen_and_links_use_english_names(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);

        foreach (['/reservations?f=gelecek', '/reservations?f=upcoming'] as $url) {
            $this->get($url)->assertOk()->assertSee('Öztürk, Zeynep')->assertDontSee('Yılmaz, Ahmet');
        }
        $this->get('/reservations?ad=Smith')->assertSee('Smith, John')->assertDontSee('Cohen, David');
        $this->get('/reservations?name=Smith')->assertSee('Smith, John')->assertDontSee('Cohen, David');

        $html = $this->get('/reservations')->getContent();
        $this->assertStringContainsString('f=upcoming', $html);
        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringNotContainsString('f=gelecek', $html);
        $this->assertStringNotContainsString('f=iceride', $html);

        $rack = $this->get('/room-rack?bas=01.12.2026&gun=7')->assertOk()->getContent();
        $this->assertStringContainsString('days=7', $rack);
        preg_match_all('/[?&;](gun|bas)=/', $rack, $m);
        $this->assertSame([], $m[0]);
    }

    public function test_old_path_with_old_query_redirects_to_new_path_with_new_query(): void
    {
        $this->get('/rezervasyon?f=iceride&ad=Smith')->assertStatus(301)->assertRedirect(route('reservations.navigator', ['f' => 'in-house', 'name' => 'Smith']));
        $this->get('/uyandirma?gun=02.12.2026')->assertStatus(301)->assertRedirect(route('wake-up.index', ['date' => '02.12.2026']));
        $this->get('/kat-hizmetleri/mobil?f=istek&kat=3')->assertStatus(301)->assertRedirect(route('housekeeping.mobile', ['f' => 'requests', 'floor' => 3]));
    }

    public function test_screens_no_longer_build_turkish_query_names(): void
    {
        $old = implode('|', array_keys(LegacyQuery::KEYS));
        $bad = [];
        foreach ([app_path('Http/Controllers'), app_path('Support'), resource_path('views'), resource_path('js'), base_path('tests/browser')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if ($file->getFilename() === 'LegacyQuery.php') {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    // HATA-89: tarayıcı testlerinde adres parçası tırnakla başlar (includes('grup=1'))
                    if (preg_match("/(query|boolean|filled)\\('($old)'|name=\"($old)\"|[?&'\"]($old)=|searchParams\\.set\\('($old)'|'($old)' =>/", $line)) {
                        $bad[] = $file->getRelativePathname().':'.($n + 1);
                    }
                }
            }
        }
        $this->assertSame([], $bad);
    }
    /** Eski değerler de (['f' => 'gelecek'], ?f=iceride) bağlantı kurulurken kullanılmaz; LegacyQuery::VALUES'tan türetilir. */
    public function test_screens_no_longer_build_turkish_query_values(): void
    {
        $patterns = [];
        foreach (LegacyQuery::VALUES as $params) {
            foreach ($params as $param => $map) {
                $old = implode('|', array_map(fn ($v) => preg_quote($v, '/'), array_keys($map)));
                $patterns[] = "/'".preg_quote($param, '/')."' => '($old)'|[?&'\"]".preg_quote($param, '/')."=($old)(?![\\w-])/";
            }
        }
        $bad = [];
        foreach ([app_path('Http/Controllers'), app_path('Support'), resource_path('views'), resource_path('js'), base_path('tests/browser')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if ($file->getFilename() === 'LegacyQuery.php') {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    foreach ($patterns as $pattern) {
                        if (preg_match($pattern, $line)) {
                            $bad[] = $file->getRelativePathname().':'.($n + 1);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $bad);
    }
}
