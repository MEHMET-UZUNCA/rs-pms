<?php

namespace Tests\Feature\Domain;

use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileService;
use App\Support\PlainData;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Otel kararı: misafir verisi şifresiz (docs/27 §27.8). Göç yerinde çözer, çözülemeyeni bırakır ve sayar, yeniden çalışır. Veriler uydurmadır. */
class PlainDataTest extends DomainTestCase
{
    public function test_migration_decrypts_in_place_keeps_undecryptable_and_hash_and_is_rerunnable(): void
    {
        $profile = (int) DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'status' => 'active',
            'last_name' => 'DENEME', 'display_name' => 'DENEME', 'created_at' => now(), 'updated_at' => now()]);
        $doc = fn (string $stored, string $plain) => (int) DB::table('pms_profile_identities')->insertGetId(['profile_id' => $profile, 'document_type' => 'passport',
            'document_number' => $stored, 'document_number_hash' => ProfileService::documentHash($plain), 'created_at' => now(), 'updated_at' => now()]);
        $old = new Encrypter(random_bytes(32), 'aes-256-cbc');   // başka APP_KEY ile şifrelenmiş: çözülemez
        $a = $doc(Crypt::encryptString('U1111111'), 'U1111111');
        $b = $doc('U2222222', 'U2222222');   // zaten düz
        $lost = $old->encryptString('U3333333');
        $c = $doc($lost, 'U3333333');
        $scan = (int) DB::table('pms_scan_inbox')->insertGetId(['property_id' => $this->property, 'original_name' => 'a.png', 'file_path' => 'scans/a.png',
            'sha256' => str_repeat('a', 64), 'mime' => 'image/png', 'size' => 1, 'received_at' => now(), 'status' => 'pending',
            'mrz' => Crypt::encryptString('{"document_number":"L898902C3"}'), 'created_at' => now(), 'updated_at' => now()]);

        $report = PlainData::convert(true);
        $this->assertSame(['pms_profile_identities' => 1, 'pms_scan_inbox' => 1], $report['converted']);
        $this->assertSame(['pms_profile_identities' => [$c]], $report['undecryptable']);
        $stored = DB::table('pms_profile_identities')->orderBy('id')->pluck('document_number', 'id')->all();
        $this->assertSame([$a => 'U1111111', $b => 'U2222222', $c => $lost], $stored);   // çözülemeyen boşaltılmaz
        $this->assertSame(ProfileService::documentHash('U1111111'), DB::table('pms_profile_identities')->where('id', $a)->value('document_number_hash'));
        $this->assertSame('L898902C3', ScanInboxService::mrzOf(DB::table('pms_scan_inbox')->find($scan))['document_number']);
        $this->assertSame([$c], json_decode(DB::table('pms_settings')->where('key', PlainData::REPORT_KEY)->value('value'), true)['undecryptable']['pms_profile_identities']);

        // Yeniden çalıştırmak güvenli: düz değere dokunulmaz, rapor tek satır
        $this->assertSame(['pms_profile_identities' => 0, 'pms_scan_inbox' => 0], PlainData::convert(true)['converted']);
        $this->assertSame(1, DB::table('pms_settings')->where('key', PlainData::REPORT_KEY)->count());
        $this->assertSame('', PlainData::read($lost));
        $this->assertSame('U2222222', PlainData::read('U2222222'));

        // Ekran ve belge araması düz değerle çalışır
        $this->assertSame(['U1111111', 'U2222222', ''], array_column(app(ProfileService::class)->documents(Profile::query()->findOrFail($profile)), 'number'));

        // Geri alma yeniden şifreler (çözülemeyen yine olduğu gibi)
        PlainData::convert(false);
        $this->assertSame('U1111111', Crypt::decryptString(DB::table('pms_profile_identities')->where('id', $a)->value('document_number')));
        $this->assertSame($lost, DB::table('pms_profile_identities')->where('id', $c)->value('document_number'));
        $this->assertTrue(PlainData::isEncrypted(DB::table('pms_scan_inbox')->where('id', $scan)->value('mrz')));
    }
}
