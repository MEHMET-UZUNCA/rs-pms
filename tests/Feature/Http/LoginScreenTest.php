<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\Branding;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domain\DomainTestCase;

class LoginScreenTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(Branding::DISK);
    }

    private function admin(): User
    {
        $admin = User::query()->firstOrCreate(['username' => 'ADMIN'], ['name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->updateOrInsert(['user_id' => $admin->id, 'property_id' => $this->property], ['role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $admin;
    }

    private function save(array $data)
    {
        return $this->actingAs($this->admin())->post('/settings/login-screen', $data + ['overlay' => 45]);
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk(Branding::DISK)->allFiles(Branding::DIR);
    }

    /** @return list<object> */
    private function audits(): array
    {
        return DB::table('pms_audit_logs')->where('auditable_type', 'settings')->where('note', 'login.appearance')->orderBy('id')->get()->all();
    }

    public function test_default_photo_and_logo_without_any_upload(): void
    {
        $page = $this->get('/login')->assertOk()->assertSee('data-login-screen', false)->assertSee('img/brand/login.jpg', false)->assertSee('img/brand/logo-light.svg', false)->assertSee('favicon.svg', false);
        foreach (['img/brand/login.jpg', 'img/brand/logo.svg', 'img/brand/logo-light.svg', 'favicon.svg', 'favicon.ico'] as $file) {
            $this->assertGreaterThan(100, (int) @filesize(public_path($file)), $file);
        }
        $this->get('/login/background')->assertNotFound();   // yalnız yüklenmiş dosya
        $this->get('/login/logo')->assertNotFound();
        // Enter girişi yapmalı: dil düğmeleri giriş formunun değil ayrı formun düğmesi (yoksa Enter dili değiştirir)
        $html = $page->getContent();
        $this->assertSame(substr_count($html, 'formaction="'.route('locale', 'en')), substr_count($html, 'form="lang-form" formaction="'.route('locale', 'en')));
    }

    public function test_photo_logo_title_and_overlay_are_set_from_setup_and_reset_to_default(): void
    {
        $this->actingAs($this->admin())->get('/settings/login-screen')->assertOk()->assertSee('data-login-screen-form', false)->assertDontSee('remove_logo', false);
        $this->save(['overlay' => 30, 'title' => 'Rocks Hotel & Casino', 'subtitle' => 'Girne', 'image' => UploadedFile::fake()->image('deniz.jpg', 1600, 900),
            'logo' => UploadedFile::fake()->image('logo.png', 300, 400)])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->save(['image' => UploadedFile::fake()->image('kucuk.jpg', 300, 200)])->assertSessionHasErrors('image');
        $this->save(['logo' => UploadedFile::fake()->image('kucuk.png', 50, 50)])->assertSessionHasErrors('logo');
        $this->assertEqualsCanonicalizing(['branding/login-background.jpg', 'branding/logo.png'], $this->files());
        $log = $this->audits();
        $this->assertCount(1, $log);
        $this->assertEqualsCanonicalizing(['overlay', 'title', 'subtitle', 'logo', 'background'], array_keys(json_decode($log[0]->new_values, true)));

        $this->get('/settings/login-screen')->assertSee('remove_logo', false)->assertSee('remove_image', false);
        $this->get('/')->assertOk()->assertSee('/login/logo?v=', false);
        auth()->logout();
        $this->get('/login')->assertOk()->assertSee('/login/background?v=', false)->assertSee('/login/logo?v=', false)->assertSee('Rocks Hotel &amp; Casino', false)->assertSee('Girne')
            ->assertDontSee('img/brand/', false);
        $this->get('/login/background')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/login/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        // Ayar satırı silinse de (scripts/sifirla.sh veritabanını boşaltır) dosyalar görünür kalır
        DB::table('pms_settings')->where('key', 'login.appearance')->delete();
        $this->get('/login')->assertSee('/login/logo?v=', false);

        // Dosya diskten silinmişse sessizce varsayılan (kırık resim / 500 yok)
        Storage::disk(Branding::DISK)->delete('branding/logo.png');
        $this->get('/login')->assertOk()->assertSee('img/brand/logo-light.svg', false);

        $this->save(['remove_image' => 1, 'title' => 'Rocks Hotel & Casino', 'subtitle' => 'Girne'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->files());
        auth()->logout();
        $this->get('/login')->assertSee('img/brand/login.jpg', false);
        $this->get('/login/background')->assertNotFound();
    }

    public function test_uploads_are_re_encoded_scaled_and_keep_transparency(): void
    {
        $png = imagecreatetruecolor(3000, 1500);
        imagealphablending($png, false);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        ob_start();
        imagepng($png);
        $bytes = ob_get_clean()."<?php echo 'gizli'; ?><script>alert(1)</script>";
        $this->save(['logo' => UploadedFile::fake()->createWithContent('logo.png', $bytes)])->assertSessionHasNoErrors();
        $stored = Storage::disk(Branding::DISK)->get('branding/logo.png');
        $this->assertStringNotContainsString('gizli', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $image = imagecreatefromstring($stored);
        $this->assertSame([1200, 600], [imagesx($image), imagesy($image)]);
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha']);

        // Önceki sürümün webp / png fotoğrafı da okunur; yeni yükleme eskisini siler
        Storage::disk(Branding::DISK)->put('branding/login-background.webp', 'eski');
        $this->assertSame('branding/login-background.webp', Branding::stored('background'));
        $this->save(['image' => UploadedFile::fake()->image('buyuk.png', 4000, 2000)])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['branding/login-background.jpg', 'branding/logo.png'], $this->files());
        $this->assertSame([2560, 1280], array_slice(getimagesizefromstring(Storage::disk(Branding::DISK)->get('branding/login-background.jpg')), 0, 2));
    }

    public function test_phone_photo_is_turned_upright_and_webp_is_accepted(): void
    {
        // EXIF yönü 6 (telefon dik tutulmuş): saklanan resimde yön bilgisi kalmaz, pikseller döndürülür
        $img = imagecreatetruecolor(1200, 800);
        imagefilledrectangle($img, 0, 0, 599, 799, imagecolorallocate($img, 255, 0, 0));
        ob_start();
        imagejpeg($img);
        $tiff = "MM\0*".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('nn', 6, 0).pack('N', 0);
        $app1 = "Exif\0\0".$tiff;
        $jpeg = ob_get_clean();
        $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
        $this->save(['image' => UploadedFile::fake()->createWithContent('telefon.jpg', $jpeg)])->assertSessionHasNoErrors();
        $stored = Storage::disk(Branding::DISK)->get('branding/login-background.jpg');
        $this->assertStringNotContainsString('Exif', $stored);
        $out = imagecreatefromstring($stored);
        $this->assertSame([800, 1200], [imagesx($out), imagesy($out)]);
        $red = fn (int $y) => (imagecolorat($out, 400, $y) >> 16) & 0xFF;
        $this->assertGreaterThan(200, $red(100));   // sol yarı üste gelir
        $this->assertLessThan(60, $red(1100));

        ob_start();
        imagewebp(imagecreatetruecolor(300, 400));
        $this->save(['logo' => UploadedFile::fake()->createWithContent('logo.webp', ob_get_clean())])->assertSessionHasNoErrors();
        $this->assertSame([300, 400, IMAGETYPE_PNG], array_slice(getimagesizefromstring(Storage::disk(Branding::DISK)->get('branding/logo.png')), 0, 3));
    }

    public function test_svg_and_disguised_logo_are_refused_and_a_broken_picture_keeps_the_old_one(): void
    {
        $this->save(['logo' => UploadedFile::fake()->image('logo.png', 300, 400)])->assertSessionHasNoErrors();
        $before = Storage::disk(Branding::DISK)->get('branding/logo.png');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="300"><script>alert(1)</script></svg>';
        foreach (['logo.svg' => $svg, 'logo.png' => $svg, 'logo.jpg' => '<?php echo 1;'] as $name => $content) {
            $this->save(['logo' => UploadedFile::fake()->createWithContent($name, $content)])->assertSessionHasErrors('logo');
        }
        // Başlığı doğru, içeriği bozuk; ve başlığında dev boyut yazan (bellek) PNG
        $good = UploadedFile::fake()->image('a.png', 300, 300)->getContent();
        $this->save(['logo' => UploadedFile::fake()->createWithContent('b.png', substr($good, 0, 40))])->assertSessionHasErrors('logo');
        $this->save(['logo' => UploadedFile::fake()->createWithContent('c.png', substr($good, 0, 16).pack('NN', 60000, 60000).substr($good, 24))])->assertSessionHasErrors('logo');
        $this->assertSame($before, Storage::disk(Branding::DISK)->get('branding/logo.png'));
        $this->assertCount(1, $this->audits());
    }

    public function test_public_address_serves_only_the_two_pictures(): void
    {
        Storage::disk(Branding::DISK)->put('branding/gizli.txt', 'x');
        Storage::disk(Branding::DISK)->put('attachments/1/kimlik.jpg', 'x');
        foreach (['/login/gizli.txt', '/login/logo.png', '/login/logo/../gizli.txt', '/login/logo?v=../gizli.txt', '/login/background?file=attachments/1/kimlik.jpg', '/storage/branding/gizli.txt', '/storage/attachments/1/kimlik.jpg'] as $path) {
            $this->assertContains($this->get($path)->status(), [302, 403, 404], $path);
        }
    }

    public function test_logo_on_home_and_printed_documents(): void
    {
        $this->actingAs($this->admin());
        $this->get('/')->assertOk()->assertSee('data-home-watermark', false)->assertSee('data-brand-mark', false);
        $this->get(route('reservations.navigator'))->assertOk()->assertSee('data-brand-mark', false)->assertDontSee('data-home-watermark', false);
        $this->get(route('password.edit'))->assertOk()->assertSee('data-login-background', false);
        $layout = fn (array $x) => view('layouts.print', $x)->render();
        $this->assertStringContainsString('img/brand/logo.svg" alt="" data-doc-logo', $layout([]));
        $mail = $layout(['standalone' => true]);   // e-posta eki: sunucuya istek yok
        $this->assertStringContainsString('src="data:image/svg+xml;base64,', $mail);
        $this->assertStringNotContainsString('http', preg_replace('/data:[^"]+/', '', $mail));
        $this->save(['logo' => UploadedFile::fake()->image('logo.png', 300, 400)]);
        $this->assertStringContainsString('src="data:image/png;base64,', $layout(['standalone' => true]));
        $this->assertStringContainsString('/login/logo?v=', $layout([]));
    }
}
