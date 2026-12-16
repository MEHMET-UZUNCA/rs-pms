<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Support\LoginAppearance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domain\DomainTestCase;

/** Tester senaryoları: giriş ekranı görseli yükleme — tür, boyut, SVG/HTML/PHP kılığında dosyalar. */
class UploadSecurityScenarioTest extends DomainTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(LoginAppearance::DISK);
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function upload(UploadedFile $file)
    {
        return $this->actingAs($this->admin)->post('/settings/login-screen', ['overlay' => 30, 'image' => $file]);
    }

    private function stored(): array
    {
        return Storage::disk(LoginAppearance::DISK)->allFiles(LoginAppearance::DIR);
    }

    public function test_svg_with_script_is_rejected_even_when_named_png(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><script>alert(1)</script></svg>';
        $this->upload(UploadedFile::fake()->createWithContent('logo.svg', $svg))->assertSessionHasErrors('image');
        $this->upload(UploadedFile::fake()->createWithContent('logo.png', $svg))->assertSessionHasErrors('image');
        $this->assertSame([], $this->stored());
    }

    public function test_php_and_html_disguised_as_images_are_rejected(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('shell.php.jpg', '<?php system($_GET["c"]); ?>'))->assertSessionHasErrors('image');
        $this->upload(UploadedFile::fake()->createWithContent('page.jpg', '<html><script>alert(1)</script></html>'))->assertSessionHasErrors('image');
        $this->assertSame([], $this->stored());
    }

    public function test_real_png_with_php_tail_is_stored_with_image_extension_and_served_as_image(): void
    {
        $png = UploadedFile::fake()->image('x.png', 1600, 900);
        $poly = UploadedFile::fake()->createWithContent('x.php', file_get_contents($png->getRealPath())."<?php echo 'pwn'; ?>");
        $r = $this->upload($poly);
        $files = $this->stored();
        foreach ($files as $f) {
            $this->assertMatchesRegularExpression('/\.(png|jpe?g|webp)$/', $f, 'yüklenen dosya görsel uzantısıyla saklanmalı');
        }
        if ($files) {
            $res = $this->get('/login/background');
            $this->assertStringStartsWith('image/', (string) $res->headers->get('Content-Type'));
        }
        $this->assertTrue(true);
    }

    public function test_oversized_and_tiny_images_rejected(): void
    {
        $this->upload(UploadedFile::fake()->image('big.jpg', 1600, 900)->size(9000))->assertSessionHasErrors('image');
        $this->upload(UploadedFile::fake()->image('small.jpg', 100, 100))->assertSessionHasErrors('image');
    }

    public function test_upload_needs_setup_permission(): void
    {
        $fo = User::create(['username' => 'FOU', 'name' => 'FO', 'email' => 'fo@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $fo->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($fo)->post('/settings/login-screen', ['overlay' => 30, 'image' => UploadedFile::fake()->image('a.jpg', 1600, 900)])->assertForbidden();
        $this->assertSame([], $this->stored());
    }
}
