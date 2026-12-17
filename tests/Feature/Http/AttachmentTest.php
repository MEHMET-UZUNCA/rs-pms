<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19/5: ekler — içerikten tür, sahte MIME, boyut, yetki (görme / ekleme / hassas), başka tesis 404, soft delete, KVKK silme. */
class AttachmentTest extends DomainTestCase
{
    private const PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1F\x15\xC4\x89\0\0\0\rIDATx\x9Cc\xF8\x0F\0\0\x01\x01\0\x05\x18\xD8N\0\0\0\0IEND\xAEB`\x82";

    private Reservation $res;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $this->admin = $this->user('ADMIN', 'admin');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function upload(User $u, UploadedFile $file, string $category = 'other', string $type = 'reservations', ?int $id = null)
    {
        return $this->actingAs($u)->from("/{$type}/".($id ?? $this->res->id).'/attachments')
            ->post("/{$type}/".($id ?? $this->res->id).'/attachments', ['file' => $file, 'category' => $category, 'description' => 'Not']);
    }

    public function test_upload_download_and_soft_delete(): void
    {
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('../../Pasa"port<x>.png', self::PNG))->assertSessionHas('status');
        $a = DB::table('pms_attachments')->sole();
        $this->assertSame(['reservation', 'image/png', 'Pasa port x.png'], [$a->attachable_type, $a->mime, $a->file_name]);
        $this->assertMatchesRegularExpression('#^attachments/\d+/\d{4}/\d{2}/[0-9a-f-]{36}\.png$#', $a->file_path);
        Storage::disk('local')->assertExists($a->file_path);

        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}/attachments")->assertOk()->assertSee('data-attachment="'.$a->id.'"', false);
        $this->actingAs($this->admin)->get("/reservations/{$this->res->id}")->assertOk()->assertSee('data-attachments-link', false);
        $d = $this->actingAs($this->admin)->get("/attachments/{$a->id}/download")->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $d->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $d->headers->get('X-Content-Type-Options'));
        $this->assertSame('image/png', $d->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', (string) $this->actingAs($this->admin)->get("/attachments/{$a->id}/preview")->headers->get('Content-Disposition'));

        $this->actingAs($this->admin)->delete("/attachments/{$a->id}")->assertSessionHas('status');
        $this->assertNotNull(DB::table('pms_attachments')->where('id', $a->id)->value('deleted_at'));
        Storage::disk('local')->assertExists($a->file_path);   // soft delete: dosya kalır
        $this->actingAs($this->admin)->get("/attachments/{$a->id}/download")->assertNotFound();
        $this->assertSame(['attachment_added', 'attachment_deleted'], DB::table('pms_audit_logs')->where('auditable_type', 'attachment')->orderBy('id')->pluck('action')->all());
    }

    public function test_forbidden_type_fake_mime_and_size_limit(): void
    {
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))
            ->assertSessionHasErrors(['file' => __('pms.attach.err_type')]);
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('x.html', '<html><body>x</body></html>'))->assertSessionHasErrors('file');
        // Sahte tür: uzantısı ve istemci MIME'ı PDF, içerik HTML
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('fatura.pdf', '<html><script>alert(1)</script></html>')->mimeType('application/pdf'))
            ->assertSessionHasErrors(['file' => __('pms.attach.err_type')]);
        // İçerik PNG, uzantı PDF: uyuşmazlık
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('resim.pdf', self::PNG))
            ->assertSessionHasErrors(['file' => __('pms.attach.err_mismatch', ['kind' => 'PNG'])]);
        // 10 MB sınırı
        $this->upload($this->admin, UploadedFile::fake()->create('buyuk.pdf', 10241, 'application/pdf'))->assertSessionHasErrors('file');
        $this->assertSame(0, DB::table('pms_attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_permissions_sensitive_category_and_other_property(): void
    {
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('pasaport.png', self::PNG), 'identity')->assertSessionHas('status');
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('sozlesme.png', self::PNG), 'contract')->assertSessionHas('status');
        [$identity, $contract] = DB::table('pms_attachments')->orderBy('id')->pluck('id')->all();

        // Yetkisiz (kat görevlisi): her şey 403
        $hk = $this->user('KAT', 'HKA');
        $this->actingAs($hk)->get("/attachments/{$contract}/download")->assertForbidden();
        $this->actingAs($hk)->get("/reservations/{$this->res->id}/attachments")->assertForbidden();
        $this->upload($hk, UploadedFile::fake()->createWithContent('a.png', self::PNG))->assertForbidden();

        // Ön büro (FOA): görür ve ekler, kimlik ekini göremez / ekleyemez
        $foa = $this->user('RESEPSIYON', 'FOA');
        $this->actingAs($foa)->get("/attachments/{$contract}/download")->assertOk();
        $this->actingAs($foa)->get("/attachments/{$identity}/download")->assertForbidden();
        $this->actingAs($foa)->get("/reservations/{$this->res->id}/attachments")->assertOk()->assertSee('data-attachments-hidden', false)
            ->assertDontSee('data-attachment="'.$identity.'"', false);
        $this->upload($foa, UploadedFile::fake()->createWithContent('kimlik.png', self::PNG), 'identity')->assertForbidden();
        $this->actingAs($foa)->delete("/attachments/{$identity}")->assertForbidden();

        // Ön büro şefi (FOS): kimlik ekini görür, görüntüleme denetime yazılır
        $fos = $this->user('SEF', 'FOS');
        $this->actingAs($fos)->get("/attachments/{$identity}/preview")->assertOk();
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'attachment')->where('auditable_id', $identity)->where('action', 'attachment_viewed')->exists());

        // Başka tesisin eki ve rezervasyonu: 404
        $other = DB::table('pms_properties')->insertGetId(['code' => 'OTH', 'name' => 'Other', 'country_code' => 'CY', 'base_currency' => 'TRY', 'current_business_date' => '2026-12-01']);
        DB::table('pms_attachments')->where('id', $contract)->update(['property_id' => $other]);
        $this->actingAs($this->admin)->get("/attachments/{$contract}/download")->assertNotFound();
        $this->actingAs($this->admin)->delete("/attachments/{$contract}")->assertNotFound();
        $this->actingAs($this->admin)->get('/reservations/999999/attachments')->assertNotFound();
    }

    public function test_profile_attachment_and_identity_retention_purge(): void
    {
        $profile = (int) $this->res->profile_id;
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('kimlik.png', self::PNG), 'identity')->assertSessionHas('status');
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('profil-kimlik.png', self::PNG), 'identity', 'profiles', $profile)->assertSessionHas('status');
        $this->upload($this->admin, UploadedFile::fake()->createWithContent('diger.png', self::PNG), 'other')->assertSessionHas('status');
        $this->actingAs($this->admin)->get("/profiles/{$profile}/attachments")->assertOk()->assertSee('profil-kimlik.png');
        [$resId, $profId, $otherId] = DB::table('pms_attachments')->orderBy('id')->pluck('id')->all();

        // Ayar kapalı (varsayılan): hiçbir şey silinmez
        $this->artisan('pms:purge-attachments')->assertSuccessful();
        $this->assertSame(0, DB::table('pms_attachments')->whereNotNull('purged_at')->count());

        // Ayar 30 gün; rezervasyon kapanmış ve çıkış 30 günden eski
        $this->actingAs($this->admin)->put('/settings/reservation-options', array_filter(array_merge(ReservationOptions::get($this->property),
            ['identity_attachment_retention_days' => '30']), fn ($v) => $v !== null && $v !== false))->assertSessionHasNoErrors();
        $this->assertSame(30, (int) ReservationOptions::get($this->property)['identity_attachment_retention_days']);
        DB::table('pms_reservations')->where('profile_id', $profile)->update(['status' => 'checked_out', 'departure_date' => '2026-10-01']);
        $this->artisan('pms:purge-attachments', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('pms_attachments')->whereNotNull('purged_at')->count());
        $paths = DB::table('pms_attachments')->pluck('file_path', 'id');
        $this->artisan('pms:purge-attachments')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$resId, $profId], DB::table('pms_attachments')->whereNotNull('purged_at')->pluck('id')->all());
        Storage::disk('local')->assertMissing($paths[$resId]);
        Storage::disk('local')->assertMissing($paths[$profId]);
        Storage::disk('local')->assertExists($paths[$otherId]);
        $this->assertSame(2, DB::table('pms_audit_logs')->where('action', 'attachment_purged')->count());
    }
}
