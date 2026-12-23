<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyCodeBackfill;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Eksik kod sonradan açılınca (canlı: VIP 16, 15, 12, 14) önceden aktarılmış profil ve rezervasyonların boş VIP / kanal alanı Fidelio'ya
 * gitmeden ham kayıttan tamamlanır: yalnız boş alan, personelin değiştirdiği kayıt / alan korunur, denetim izi aktarım kaynaklı, eslesme.json
 * çevirisi (eksik kod satırındaki Fidelio kodu) uyulur. Kod bu düzeltmeden önce açılmış ya da elle tanımlanmış olsa da çalışır. Veriler uydurmadır.
 */
class LegacyCodeBackfillTest extends DomainTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        LegacyCodeBackfill::$budgetSeconds = 0;   // bir çalıştırma bir parti
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    protected function tearDown(): void
    {
        LegacyCodeBackfill::$budgetSeconds = 15.0;
        parent::tearDown();
    }

    private static function profile(string $id, ?string $vip, array $extra = []): array
    {
        return ['PROFILE_ID' => $id, 'NAME1' => 'AD'.$id, 'NAME2' => 'SOYAD', 'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR', 'ACTIVE_STATUS' => '1',
            'CREATIONDATE' => '2024-01-15 10:00:00', 'VIPCODE' => $vip] + $extra;
    }

    private function d(int $days): string
    {
        $bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);

        return date('Y-m-d', strtotime($bd." {$days} day"));
    }

    private function fidelioRows(string $id, ?string $vip, ?string $channel, int $rooms = 1): array
    {
        return [['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100, 'DETAIL_DATE' => $this->d(5), 'ARRIVALDATE' => $this->d(5), 'DEPARTUREDATE' => $this->d(6),
            'ROOMTYPE' => 'YMT', 'RATEROOMTYPE' => 'YMT', 'NOOFROOMS' => $rooms, 'NOOFADULTS' => 2, 'CHILDREN' => 0, 'RATECODE' => '27PRO', 'MARKETCODE' => 'AGI',
            'SOURCECODE' => 'DIR', 'CURRENCY' => 'TRL', 'EXCHANGERATE' => '1', 'RATECODEAMOUNT' => '4500', 'PROFILE_ID' => 1001, 'RESERVATIONSTATUS' => 1,
            'CALCULATEDSTATUS' => 0, 'VIPCODE' => $vip, 'CHANNELCODE' => $channel, 'GUARANTEECODE' => 'Not selected']];
    }

    private function vip(?int $id): ?string
    {
        return $id === null ? null : (string) DB::table('pms_vip_levels')->where('id', $id)->value('code');
    }

    private function profileVip(string $legacy): ?string
    {
        return $this->vip(DB::table('pms_profiles')->where('property_id', $this->property)->where('legacy_id', $legacy)->value('vip_level_id'));
    }

    /** @return array<string, mixed> bitene dek (en çok 20 çalıştırma) */
    private function runUntilDone(): array
    {
        for ($i = 0; $i < 20; $i++) {
            $s = app(LegacyCodeBackfill::class)->run($this->property);
            if ($s === null || $s['status'] !== 'running') {
                return (array) $s;
            }
        }
        $this->fail('tamamlama bitmedi');
    }

    public function test_opening_a_missing_vip_code_completes_earlier_profiles_and_reservations_from_the_raw_record(): void
    {
        $importer = app(FidelioImporter::class);
        $importer->importFrom('profiles', $this->property, [self::profile('1001', '16'), self::profile('1002', '16'), self::profile('1003', '2'),
            self::profile('1004', null), self::profile('1005', '15'), self::profile('1006', '16')], 'test:profiles');
        $importer->importFrom('reservations', $this->property, array_merge($this->fidelioRows('901', '16', 'XC'), $this->fidelioRows('902', '16', null, 2),
            $this->fidelioRows('903', '16', null)), 'test', ['from' => $this->d(-60)]);
        // Ham kayıt Fidelio'nun değerini saklar (VIPCODE, CHANNELCODE); alan boş kaldı
        $this->assertSame('16', LegacyRawRecords::get($this->property, 'profiles', '1001')['common']['VIPCODE']);
        $this->assertSame('XC', LegacyRawRecords::get($this->property, 'reservations', '901')['common']['CHANNELCODE']);
        $this->assertSame([null, '2'], [$this->profileVip('1001'), $this->profileVip('1003')]);
        $pending = LegacyMissingCodes::pending($this->property)->keyBy(fn ($m) => $m->kind.':'.$m->code);
        $this->assertEqualsCanonicalizing(['vip_levels:16', 'vip_levels:15', 'channel_codes:XC'], $pending->keys()->all());

        // Personel 1002'nin telefonunu değiştirdi (aktarım bu profile artık yazmaz; boş VIP yine dolar), 1006'nın VIP'ini ve 903'ünkini elle boşalttı
        $res = fn (string $legacy) => DB::table('pms_reservations')->where('property_id', $this->property)->where('legacy_id', $legacy)->first();
        $pid = fn (string $legacy) => (int) DB::table('pms_profiles')->where('property_id', $this->property)->where('legacy_id', $legacy)->value('id');
        DB::table('pms_audit_logs')->insert(['property_id' => $this->property, 'user_id' => $this->admin->id, 'auditable_type' => 'profile', 'source' => 'manual',
            'auditable_id' => $pid('1002'), 'action' => 'updated', 'old_values' => '{"phone":"+90 532 000 00 01"}', 'new_values' => '{"phone":"+90 532 000 00 02"}', 'created_at' => now()]);
        DB::table('pms_audit_logs')->insert(['property_id' => $this->property, 'user_id' => $this->admin->id, 'auditable_type' => 'profile', 'source' => 'manual',
            'auditable_id' => $pid('1006'), 'action' => 'updated', 'old_values' => '{"vip_level_id":3}', 'new_values' => '{"vip_level_id":null}', 'created_at' => now()]);
        DB::table('pms_audit_logs')->insert(['property_id' => $this->property, 'user_id' => $this->admin->id, 'auditable_type' => 'reservation', 'source' => 'manual',
            'auditable_id' => $res('903')->id, 'action' => 'updated', 'old_values' => '{"vip_level_id":5}', 'new_values' => '{"vip_level_id":null}', 'created_at' => now()]);
        $cursors = DB::table('pms_fidelio_sync_cursors')->orderBy('id')->get()->toArray();

        // Kod açılır: tur başlar (istek içinde tarama yok), tamamlama zamanlayıcıda
        $this->actingAs($this->admin)->post(route('setup.migration.missing.open', $pending['vip_levels:16']->id))->assertSessionHas('status');
        $this->assertSame(['running', 0, null], [LegacyCodeBackfill::state($this->property)['status'], LegacyCodeBackfill::state($this->property)['last_id'], $this->profileVip('1001')]);
        $this->actingAs($this->admin)->get(route('setup.migration'))->assertOk()->assertSee('data-missing-backfill data-state="running"', false);

        // Aktarım kilidi meşgulse okumaz, yazmaz; ekranda "sırada" (hata değil), bir parti işlenince kalkar
        $lock = Cache::lock(FidelioSyncService::lockKey($this->property), 60);
        $lock->get();
        $this->assertNull(app(LegacyCodeBackfill::class)->run($this->property));
        $lock->release();
        $this->assertNull($this->profileVip('1001'));
        $this->assertNotNull(LegacyCodeBackfill::state($this->property)['waiting_since']);
        $page = $this->actingAs($this->admin)->get(route('setup.migration'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<div[^>]*data-missing-backfill data-state="running">.*?<\/form>/s', $page, $block));
        $this->assertStringContainsString('data-missing-backfill-waiting', $block[0]);
        $this->assertStringNotContainsString('text-danger', $block[0], 'bekleme hata gibi görünmez');

        $s = $this->runUntilDone();
        $this->assertSame('done', $s['status'], (string) $s['last_error']);
        $this->assertNull(LegacyCodeBackfill::state($this->property)['waiting_since']);
        $this->assertSame(['16', '16', '2', null, null, null], array_map(fn ($l) => $this->profileVip($l), ['1001', '1002', '1003', '1004', '1005', '1006']));
        $this->assertSame(['16', '16', '16', null], [$this->vip($res('901')->vip_level_id), $this->vip($res('902')->vip_level_id), $this->vip($res('902-2')->vip_level_id),
            $this->vip($res('903')->vip_level_id)]);
        $this->assertNull($res('901')->channel_code_id, 'kanal kodu henüz yok');
        $this->assertSame([['profiles' => 2, 'reservations' => 3], ['profiles' => 1, 'reservations' => 1]], [$s['filled'], $s['kept']]);
        // Denetim izi aktarım kaynaklı: aktarımın "RS PMS'te elle değişti" kuralını tetiklemez, yeniden okuma profile yazar
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', DB::table('pms_profiles')->where('legacy_id', '1001')->value('id'))
            ->where('action', 'updated')->first();
        $this->assertSame('fidelio_import', $log->source);
        $this->assertSame(['vip_level_id' => null], json_decode((string) $log->old_values, true));
        $stats = $importer->importFrom('profiles', $this->property, [self::profile('1001', '16', ['NAME2' => 'YENI'])], 'test:profiles');
        $this->assertSame(0, $stats['skipped'], json_encode($stats));
        $this->assertSame('16', $this->profileVip('1001'));
        // 1002'de aktarımın elle değişiklik koruması aynı: yeniden okuma yine yazmaz (telefon ve VIP kalır)
        $stats = $importer->importFrom('profiles', $this->property, [self::profile('1002', null, ['TELEPHONE' => '+90 532 000 00 09'])], 'test:profiles');
        $this->assertSame(1, $stats['skipped_reasons']['changed_in_rs_pms'] ?? 0, json_encode($stats));
        $this->assertSame('16', $this->profileVip('1002'));
        $this->assertEquals($cursors, DB::table('pms_fidelio_sync_cursors')->orderBy('id')->get()->toArray(), 'aktarım imleci ve sayaçları değişmez');

        // Elle tanımlanan kanal kodu (Ayarlar → Kod tabloları) ve bu düzeltmeden önce açılmış VIP 15: zamanlayıcı görür, tur yeniden
        DB::table('pms_channel_codes')->insert(['property_id' => $this->property, 'code' => 'XC', 'name' => 'Kanal', 'type' => 'other', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_vip_levels')->insert(['property_id' => $this->property, 'code' => '15', 'name' => 'VIP 15', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('pms:fidelio-code-backfill', ['--property' => DB::table('pms_properties')->where('id', $this->property)->value('code')])->assertSuccessful();
        $s = $this->runUntilDone();
        $this->assertSame(['done', 1, 1], [$s['status'], $s['filled']['profiles'], $s['filled']['reservations']], (string) $s['last_error']);
        $this->assertSame('15', $this->profileVip('1005'));
        $this->assertSame('XC', DB::table('pms_channel_codes')->where('id', $res('901')->channel_code_id)->value('code'));
        // İşlenmiş kodla yeni tur açılmaz; "yeniden tara" baştan alır, dolu alana dokunmaz
        $this->assertSame('done', LegacyCodeBackfill::check($this->property)['status']);
        $this->actingAs($this->admin)->post(route('setup.migration.missing.backfill'))->assertSessionHas('status', __('pms.migration.missing.backfill.queued'));
        $s = $this->runUntilDone();
        $this->assertSame([0, 0], [$s['filled']['profiles'], $s['filled']['reservations']]);
        // Her doldurulan kayıt için bir denetim kaydı (5 + 2), korunanlara ve dolu alana yok
        $this->assertSame(7, DB::table('pms_audit_logs')->where('source', 'fidelio_import')->where('note', __('pms.migration.missing.backfill.audit'))->count());
    }

    /** eslesme.json ile çevrilmiş kod: eksik kod satırı Fidelio kodunu (17) RS PMS koduna (V17) çeviriyor; ham kayıttaki 17 V17 olur. */
    public function test_mapped_code_follows_the_missing_code_translation(): void
    {
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [self::profile('2001', '17')], 'test:profiles');
        DB::table('pms_legacy_missing_codes')->where('kind', 'vip_levels')->delete();
        LegacyMissingCodes::record($this->property, ['vip_levels' => ['V17' => ['count' => 1, 'source' => '17']]]);
        DB::table('pms_vip_levels')->insert(['property_id' => $this->property, 'code' => '17', 'name' => 'Yanlış', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        LegacyMissingCodes::open($this->property, (int) DB::table('pms_legacy_missing_codes')->where('code', 'V17')->value('id'), null);
        LegacyCodeBackfill::check($this->property);
        $this->assertSame('done', $this->runUntilDone()['status']);
        $this->assertSame('V17', $this->profileVip('2001'));
    }
}
