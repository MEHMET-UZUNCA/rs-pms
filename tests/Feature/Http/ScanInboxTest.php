<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Services\Scan\MrzParser;
use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domain\DomainTestCase;

/** Tarama kutusu (docs/23): MRZ, klasör denetimi ve durum değişikliği, alma / ret / tekrar, öneri, otomatik eşleştirme, ekranlar. */
class ScanInboxTest extends DomainTestCase
{
    private const TD3 = "P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO7408122F1204159ZE184226B<<<<<10";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        Storage::fake('local');
        $this->dir = sys_get_temp_dir().'/rs-pms-scan-'.uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** Taranmış görüntü (her çağrıda farklı içerik); 30 sn önce yazılmış sayılır. */
    private function drop(string $name, ?int $age = 60): string
    {
        static $n = 0;
        $img = imagecreatetruecolor(4, 4);
        imagesetpixel($img, 0, 0, ++$n);
        imagepng($img, $file = $this->dir.'/'.$name);
        if ($age !== null) {
            touch($file, time() - $age);
        }

        return $file;
    }

    /** Kontrol haneleri doğru TD3 (belge no değişik). */
    private function td3(string $doc): string
    {
        $p = new MrzParser;
        $doc = str_pad($doc, 9, '<');
        $part = $doc.$p->check($doc).'UTO740812'.$p->check('740812').'F120415'.$p->check('120415').'ZE184226B<<<<<'.$p->check('ZE184226B<<<<<');
        $composite = substr($part, 0, 10).substr($part, 13, 7).substr($part, 21, 22);

        return "P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\n".$part.$p->check($composite);
    }

    private function fakeOcr(?string $text, bool $tools = true): void
    {
        Process::fake([
            '*which*' => Process::result(exitCode: $tools ? 0 : 1),
            '*--list-langs*' => Process::result("List of available languages (2):\neng\nmrz\n"),
            '*convert*' => Process::result(exitCode: 1),
            '*tesseract*' => Process::result($text ?? 'GARBAGE'),
        ]);
    }

    private function settings(array $values = []): void
    {
        ScanInboxSettings::save($this->property, $values + ['inbox_path' => $this->dir, 'enabled' => true, 'auto_link' => false], null);
    }

    private function guest(): Reservation
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // 03.12 geliş
        DB::table('pms_profiles')->where('id', $r->profile_id)->update(['birth_date' => '1974-08-12']);
        DB::table('pms_profile_identities')->insert(['profile_id' => $r->profile_id, 'document_type' => 'passport',
            'document_number' => Crypt::encryptString('L898902C3'), 'document_number_hash' => ProfileService::documentHash('L898902C3'), 'created_at' => now(), 'updated_at' => now()]);

        return $r;
    }

    public function test_mrz_parser_checks_digits_and_fixes_ocr_noise(): void
    {
        $p = new MrzParser;
        $this->assertSame(self::TD3, $this->td3('L898902C3'));
        $td3 = $p->find("noise\n".self::TD3."\n");
        $this->assertTrue($td3['valid']);
        $this->assertSame(['passport', 'L898902C3', 'ERIKSSON', 'ANNA MARIA', '1974-08-12', '2012-04-15', 'UTO'],
            [$td3['document_type'], $td3['document_number'], $td3['last_name'], $td3['first_name'], $td3['birth_date'], $td3['expiry_date'], $td3['nationality']]);
        $td1 = $p->find("I<UTOD231458907<<<<<<<<<<<<<<<\n7408122F1204159UTO<<<<<<<<<<<6\nERIKSSON<<ANNA<MARIA<<<<<<<<<<");
        $this->assertSame(['TD1', true, 'id_card', 'D23145890'], [$td1['format'], $td1['valid'], $td1['document_type'], $td1['document_number']]);
        // OCR: tarihte O / I karışması düzeltilir, boşluklar atılır
        $this->assertTrue($p->find("P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO74O8122F12O4159ZE184226B<<<<< 10")['valid']);
        $bad = $p->find(str_replace('7408122', '7408125', self::TD3));
        $this->assertFalse($bad['valid']);
        $this->assertFalse($bad['checks']['birth']);
        $this->assertNull($p->find('hiç MRZ yok'));
    }

    public function test_short_and_noisy_name_line_is_read(): void
    {
        $p = new MrzParser;
        [$names, $data] = explode("\n", self::TD3);
        // HATA-98: OCR ad satırının '<' dolgusunu kısa okur (32 karakter); satır yine bulunur ve geçerlidir
        $short = $p->find('P<UTOERIKSSON<<ANNA<MARIA<<<<<<<'."\n".$data);
        $this->assertSame(['TD3', true, 'ERIKSSON', 'ANNA MARIA'], [$short['format'], $short['valid'], $short['last_name'], $short['first_name']]);
        $this->assertSame(44, strlen(explode("\n", $short['raw'])[0]));
        // Dolgu içindeki çöp harfler atılır
        $this->assertSame('ANNA MARIA', $p->find('P<UTOERIKSSON<<ANNA<MARIA<<<<<<KK<<<<<<<<<'."\n".$data)['first_name']);
        $this->assertSame('BEN', $p->find('P<UTOSMITH<<BEN<<KK<<<<<<<<<<<'."\n".$data)['first_name']);
        $this->assertSame(['SMITH', ''], [($x = $p->find('P<UTOSMITH<<<<<<K<<<<<<<<<<<<<'."\n".$data))['last_name'], $x['first_name']]);
        // TD1: kısa 3. satır
        $td1 = $p->find("I<UTOD231458907<<<<<<<<<<<<<<<\n7408122F1204159UTO<<<<<<<<<<<6\nERIKSSON<<ANNA<<B");
        $this->assertSame(['TD1', true, 'ERIKSSON', 'ANNA'], [$td1['format'], $td1['valid'], $td1['last_name'], $td1['first_name']]);
        // Uzun ad satırına üst sınır (+2) uygulanır
        $this->assertNull($p->find(str_repeat('P<UTOERIKSSON<<ANNA<', 3)."\n".'hiç'));
        // Tanı metni: rakam dizileri maskeli; '<' içeren (MRZ adayı) satırlar başlık satırlarından önce, yoksa ilk 3 satır
        $this->assertSame("P<UTOERIKSSON<<ANNA<MARIA<<<\n".str_repeat('*', 34).'26B<<<<<10',
            ScanInboxService::excerpt("REPUBLIC OF UTOPIA\nPASSPORT\nP<UTOERIKSSON<<ANNA<MARIA<<<\nNationality\n".$data."\nüçüncü"));
        $this->assertSame("REPUBLIC OF UTOPIA\nPASSPORT\nNo *******789", ScanInboxService::excerpt("\nREPUBLIC OF UTOPIA\nPASSPORT\nNo L898902789\ndördüncü"));
    }

    public function test_document_number_alone_is_only_a_suggestion_and_tesseract_runs_single_threaded(): void
    {
        $r = $this->guest();
        DB::table('pms_profiles')->where('id', $r->profile_id)->update(['birth_date' => '1980-01-01']);   // ad ve doğum tutmuyor
        $this->settings(['auto_link' => true]);
        $this->fakeOcr(self::TD3);
        $this->drop('a.png');
        app(ScanInboxService::class)->poll($this->property);
        $row = DB::table('pms_scan_inbox')->first();
        $this->assertSame(['pending', 70], [$row->status, (int) $row->score]);   // HATA-99: otomatik bağlanmaz
        $this->assertTrue(json_decode($row->suggestions, true)[0]['unverified']);
        // Güvenlik G-3: MRZ veritabanında şifreli (belge no, soyad düz görünmez), ekranda okunur
        $this->assertStringNotContainsString('L898902C3', (string) $row->mrz);
        $this->assertStringNotContainsString('ERIKSSON', (string) $row->mrz);
        $this->assertSame('L898902C3', ScanInboxService::mrzOf($row)['document_number']);
        Process::assertRan(fn ($process) => is_array($process->command) && $process->command[0] === 'tesseract' && in_array('stdout', $process->command, true)
            && ($process->environment['OMP_THREAD_LIMIT'] ?? null) === '1');   // HATA-97

        $fom = $this->user('MUDUR', 'FOM');
        $this->actingAs($fom)->get('/front-office/scan-inbox')->assertOk()->assertSee('data-suggestion-unverified', false)->assertSee(__('pms.scan.unverified'));

        // Soyad tutuyorsa (doğum tutmasa da) 100
        DB::table('pms_profiles')->where('id', $r->profile_id)->update(['last_name' => 'Eriksson']);
        app(ScanInboxService::class)->recognize((int) $row->id);
        $this->assertSame(100, (int) DB::table('pms_scan_inbox')->where('id', $row->id)->value('score'));

        // Kontrol hanesi tutmayan MRZ: kimliğe ekle kutusu yok, tanı metni maskeli görünür
        $this->fakeOcr(str_replace('7408122', '7408125', self::TD3));
        $this->drop('b.png');
        app(ScanInboxService::class)->poll($this->property);
        $b = DB::table('pms_scan_inbox')->orderByDesc('id')->first();
        $this->assertSame('invalid', $b->ocr_status);
        $this->assertStringNotContainsString('L898902C3', (string) $b->ocr_excerpt);
        $this->get('/front-office/scan-inbox')->assertSee('data-no-fill-identity', false)->assertSee('data-ocr-excerpt', false);
        $this->post("/front-office/scan-inbox/{$b->id}/link", ['target' => $r->confirmation_number, 'fill_identity' => 1])
            ->assertSessionHas('status', __('pms.scan.linked').' '.__('pms.scan.fill_identity_invalid'));

        // Ayarlar: MRZ eğitim verisi kurulu (sahte listede mrz var)
        $admin = $this->user('ADMIN', 'admin');
        $this->actingAs($admin)->get('/settings/scan-inbox')->assertOk()->assertSee('data-scan-ocr-lang="mrz"', false);
    }

    public function test_path_check_settings_screen_and_state_change_audit(): void
    {
        $admin = $this->user('ADMIN', 'admin');
        $this->actingAs($admin)->get('/settings/scan-inbox')->assertOk()->assertSee('data-scan-settings', false)->assertDontSee('data-scan-path-error', false);
        $this->post('/settings/scan-inbox', ['inbox_path' => '\\\\sunucu\\paylasim', 'enabled' => 1])->assertSessionHasErrors(['inbox_path' => __('pms.scan.errors.unc')]);
        // Tester low'u: göreli yol "/ ile başlamalı" iletisini alır; yol tanımlanmamışken test "down" denetimi yazmaz
        $this->post('/settings/scan-inbox', ['inbox_path' => 'scan/inbox', 'enabled' => 1])->assertSessionHasErrors(['inbox_path' => __('pms.scan.errors.not_absolute')]);
        $this->post('/settings/scan-inbox/test', ['inbox_path' => ''])->assertSessionHas('error', __('pms.scan.test_failed', ['error' => __('pms.scan.errors.empty')]));
        $this->assertSame(0, DB::table('pms_audit_logs')->where('action', 'scan_inbox_down')->count());
        $this->assertNull(ScanInboxSettings::pathError($this->property));
        $this->post('/settings/scan-inbox/test', ['inbox_path' => $this->dir.'/yok'])->assertSessionHas('error', __('pms.scan.test_failed', ['error' => __('pms.scan.errors.missing')]));
        $this->post('/settings/scan-inbox/test', ['inbox_path' => $this->dir])->assertSessionHas('status', __('pms.scan.test_ok'));
        $this->assertDirectoryExists($this->dir.'/_rejected');
        $this->post('/settings/scan-inbox', ['inbox_path' => $this->dir.'/', 'enabled' => 1])->assertSessionHas('status');
        $this->assertSame(['inbox_path' => $this->dir, 'enabled' => true, 'auto_link' => false], ScanInboxSettings::get($this->property));   // otomatik eşleştirme varsayılan kapalı

        // Klasör kaybolunca: komut başarısız, durum değişince bir kez denetim, ekranlarda kırmızı uyarı
        File::deleteDirectory($this->dir);
        $this->artisan('pms:scan-inbox')->assertFailed();
        $this->artisan('pms:scan-inbox')->assertFailed();
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'scan_inbox_down')->count());
        $this->assertSame('missing', ScanInboxSettings::pathError($this->property));
        $this->get('/')->assertSee('data-scan-alert', false);
        $this->get('/front-office/scan-inbox')->assertOk()->assertSee('data-scan-path-error="missing"', false);
        $profile = (int) DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'individual')->value('id');
        $this->get("/profiles/{$profile}/edit")->assertOk()->assertSee('data-scan-identity="path_error"', false)->assertSee(__('pms.scan.path_error'));

        File::ensureDirectoryExists($this->dir);
        $this->fakeOcr(null);
        $this->artisan('pms:scan-inbox')->assertSuccessful();
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'scan_inbox_up')->count());
        $this->assertNull(ScanInboxSettings::pathError($this->property));
        $this->get("/profiles/{$profile}/edit")->assertSee('data-scan-identity="no_data"', false)->assertSee(__('pms.scan.no_data'));
        $this->get('/')->assertDontSee('data-scan-alert', false);
    }

    public function test_intake_rejects_duplicates_and_bad_files_and_suggests_without_auto_link(): void
    {
        $r = $this->guest();
        $this->settings();
        $this->fakeOcr(self::TD3);
        $first = $this->drop('pasaport1.png');
        copy($first, $this->dir.'/kopya.png');
        touch($this->dir.'/kopya.png', time() - 60);
        file_put_contents($this->dir.'/not.txt', 'metin');
        touch($this->dir.'/not.txt', time() - 60);
        $this->drop('yaziliyor.png', null);   // henüz yazılıyor: alınmaz

        $sum = app(ScanInboxService::class)->poll($this->property);
        $this->assertSame(['imported' => 1, 'rejected' => 2, 'linked' => 0], array_intersect_key($sum, ['imported' => 1, 'rejected' => 1, 'linked' => 1]));
        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($this->dir.'/kopya.png');
        $this->assertFileExists($this->dir.'/yaziliyor.png');
        $rejected = glob($this->dir.'/_rejected/*');
        $this->assertCount(4, $rejected);   // iki dosya + iki neden
        $reasons = collect($rejected)->filter(fn ($f) => str_ends_with($f, '.txt'))->map(fn ($f) => file_get_contents($f))->implode(' ');
        $this->assertStringContainsString('(duplicate)', $reasons);
        $this->assertStringContainsString('(type)', $reasons);

        $row = DB::table('pms_scan_inbox')->first();
        $this->assertSame(['pending', 'ok', 100], [$row->status, $row->ocr_status, (int) $row->score]);
        $this->assertSame(['profile_id' => (int) $r->profile_id, 'reservation_id' => (int) $r->id, 'score' => 100],
            array_intersect_key(json_decode($row->suggestions, true)[0], ['profile_id' => 1, 'reservation_id' => 1, 'score' => 1]));
        Storage::disk('local')->assertExists($row->file_path);
        $this->assertSame(0, DB::table('pms_attachments')->count());   // otomatik eşleştirme kapalı
    }

    /** Denetim 18: kayıt yazılamazsa (veritabanı hatası) taranan dosya silinmez; kopya geri alınır, sonraki turda yeniden denenir. */
    public function test_source_file_is_kept_when_the_row_cannot_be_written(): void
    {
        $this->fakeOcr(null);
        $file = $this->drop('kayit.png');
        $service = app(ScanInboxService::class);
        try {
            $service->ingest(999999, $file, false);   // böyle tesis yok: ekleme yabancı anahtardan düşer
            $this->fail('ekleme hatası beklenirdi');
        } catch (QueryException) {
        }
        $this->assertFileExists($file);
        $this->assertSame([], Storage::disk('local')->allFiles('scans'));

        $this->assertSame('imported', $service->ingest($this->property, $file, false));
        $this->assertFileDoesNotExist($file);
        $this->assertSame(1, DB::table('pms_scan_inbox')->count());
    }

    public function test_auto_link_only_with_valid_mrz_high_score_and_setting(): void
    {
        $r = $this->guest();
        $this->settings(['auto_link' => true]);
        $this->fakeOcr(str_replace('7408122', '7408125', self::TD3));   // kontrol hanesi tutmuyor
        $this->drop('a.png');
        app(ScanInboxService::class)->poll($this->property);
        $this->assertSame(['pending', 'invalid'], [DB::table('pms_scan_inbox')->value('status'), DB::table('pms_scan_inbox')->value('ocr_status')]);

        $this->fakeOcr(self::TD3);
        $this->drop('b.png');
        app(ScanInboxService::class)->poll($this->property);
        $row = DB::table('pms_scan_inbox')->orderByDesc('id')->first();
        $this->assertSame(['linked', 1, (int) $r->id], [$row->status, (int) $row->auto_linked, (int) $row->reservation_id]);
        $att = DB::table('pms_attachments')->where('id', $row->attachment_id)->first();
        $this->assertSame(['reservation', (int) $r->id, 'identity', $row->file_path], [$att->attachable_type, (int) $att->attachable_id, $att->category, $att->file_path]);

        // OCR kurulu değil: çökmez, okunamadı olarak kuyrukta
        $this->fakeOcr(null, false);
        $this->drop('c.png');
        app(ScanInboxService::class)->poll($this->property);
        $this->assertSame(['pending', 'unavailable'], [DB::table('pms_scan_inbox')->orderByDesc('id')->value('status'), DB::table('pms_scan_inbox')->orderByDesc('id')->value('ocr_status')]);
    }

    public function test_queue_screen_link_ignore_permissions_and_profile_field(): void
    {
        $r = $this->guest();
        $this->settings();
        $this->fakeOcr($this->td3('X12345674'));   // profilde olmayan belge no, ad da farklı: öneri yok, elle bağlanır
        $this->drop('a.png');
        $this->drop('b.png');
        app(ScanInboxService::class)->poll($this->property);
        [$a, $b] = DB::table('pms_scan_inbox')->orderBy('id')->pluck('id')->all();

        $clerk = $this->user('KATIP', 'FOA');   // hassas yetki yok
        $this->actingAs($clerk)->get('/front-office/scan-inbox')->assertForbidden();
        $this->actingAs($clerk)->get("/front-office/scan-inbox/{$a}/preview")->assertForbidden();
        $fom = $this->user('MUDUR', 'FOM');
        $this->actingAs($fom)->get('/front-office/scan-inbox')->assertOk()->assertSee('data-scan="'.$a.'"', false)->assertSee('X12345674');
        $this->get("/front-office/scan-inbox/{$a}/preview")->assertOk();
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'scan_viewed')->count());

        $this->post("/front-office/scan-inbox/{$a}/link", ['target' => 'YOK-123'])->assertSessionHas('error');
        $this->post("/front-office/scan-inbox/{$a}/link", ['target' => $r->confirmation_number, 'fill_identity' => 1])->assertSessionHas('status', __('pms.scan.linked'));
        $row = DB::table('pms_scan_inbox')->where('id', $a)->first();
        $this->assertSame(['linked', (int) $r->id, (int) $r->profile_id, (int) $fom->id], [$row->status, (int) $row->reservation_id, (int) $row->profile_id, (int) $row->linked_by]);
        $this->assertTrue(DB::table('pms_profile_identities')->where('profile_id', $r->profile_id)->where('document_number_hash', ProfileService::documentHash('X12345674'))->exists());
        $this->post("/front-office/scan-inbox/{$a}/link", ['target' => $r->confirmation_number])->assertSessionHas('error', __('pms.scan.not_pending'));

        $this->post("/front-office/scan-inbox/{$b}/ignore")->assertSessionHas('status');
        $this->assertSame('ignored', DB::table('pms_scan_inbox')->where('id', $b)->value('status'));
        $this->assertSame(2, DB::table('pms_scan_inbox')->count());   // hiçbir şey silinmez
        $this->get('/front-office/scan-inbox?status=ignored')->assertSee('data-scan="'.$b.'"', false);

        $this->get("/profiles/{$r->profile_id}/edit")->assertOk()->assertSee('data-scan-identity="data"', false)->assertSee('X12345674');
    }
}
