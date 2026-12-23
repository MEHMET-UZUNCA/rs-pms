<?php

namespace Tests\Feature\Migration;

use App\Console\Commands\LegacyPromote;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyGapRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Fidelio veri farkı raporu (docs/06 §6.8): yazılmayan kolonlar, değer kayıpları, ham değer, ekran, alan açma. Veriler uydurmadır. */
class LegacyGapTest extends DomainTestCase
{
    /** @return array<string, mixed> */
    private static function row(string $id, array $extra = []): array
    {
        return array_merge(['PROFILE_ID' => $id, 'NAME1' => 'DEMIR', 'NAME2' => 'ALI', 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1',
            'NATION' => 'TR', 'COUNTRY' => 'TR', 'NATION_LONGDESC' => 'Turkey', 'HOBBY' => null], $extra);
    }

    /** @param list<array<string, mixed>> $rows */
    private function import(array $rows): void
    {
        app(FidelioImporter::class)->importFrom('profiles', $this->property, $rows, 'test');
    }

    /** @return array<string, int> kolon|tür → kayıt */
    private function gaps(): array
    {
        return DB::table('pms_legacy_field_gaps')->where('property_id', $this->property)->whereNotIn('kind', ['columns'])->get()
            ->mapWithKeys(fn ($g) => [$g->column_name.'|'.$g->kind => (int) $g->non_empty])->sortKeys()->all();
    }

    public function test_gaps_are_counted_once_per_record_and_raw_values_kept(): void
    {
        $rows = [
            self::row('1', ['HOBBY' => 'Golf', 'EMAIL' => 'a@x.test; b@x.test']),
            self::row('2', ['HOBBY' => 'Dalış', 'NAME1' => str_repeat('UZUN', 30), 'BIRTHDATE' => 'bilinmiyor']),
            self::row('3', ['NATION' => 'ZZ', 'COUNTRY' => 'ZZ', 'BIRTHDATE' => '31.02.1980']),   // takvimde olmayan gün kaymaz, veri farkında (QA as)
            self::row('4', ['BIRTHDATE' => '15.03.15']),   // yüzyılı belirsiz doğum yılı: boş, veri farkında
            self::row('5', ['BIRTHDATE' => '15.03.80']),   // 2080 olamaz: 1980
        ];
        $this->import($rows);
        $expected = ['*|seen' => 5, 'BIRTHDATE|unparseable' => 3, 'EMAIL|multi_value' => 1, 'HOBBY|unmapped' => 2, 'NAME1|truncated' => 1, 'countries|unknown_code' => 1];
        $this->assertSame($expected, $this->gaps());   // açıklama kolonu (NATION_LONGDESC) sayılmaz
        $this->assertSame([null, null, '1980-03-15'], DB::table('pms_profiles')->whereIn('legacy_id', ['3', '4', '5'])->orderBy('legacy_id')->pluck('birth_date')
            ->map(fn ($d) => $d === null ? null : substr((string) $d, 0, 10))->all());
        $hobby = DB::table('pms_legacy_field_gaps')->where('column_name', 'HOBBY')->first();
        $this->assertSame([5, ['Golf', 'Dalış']], [(int) $hobby->max_length, json_decode($hobby->examples, true)]);
        $this->assertSame(['HOBBY' => 'Golf', 'EMAIL' => 'a@x.test; b@x.test'],
            json_decode(DB::table('pms_legacy_extras')->where('legacy_id', '1')->value('data'), true));
        $this->assertSame(120, mb_strlen(json_decode(DB::table('pms_legacy_extras')->where('legacy_id', '2')->value('data'), true)['NAME1']));   // ham değer tam

        // Yeniden aktarım çift saymaz; değer düzelince sayaç düşer, ham değer silinir ("görüldü" izi boş kalır)
        $this->import($rows);
        $this->assertSame($expected, $this->gaps());
        $rows[0] = self::row('1');
        $this->import($rows);
        $this->assertSame(1, $this->gaps()['HOBBY|unmapped']);
        $this->assertSame(0, $this->gaps()['EMAIL|multi_value']);
        $this->assertSame(['{}', '[]'], array_values((array) DB::table('pms_legacy_extras')->where('legacy_id', '1')->first(['data', 'issues'])));

        // Fidelio'da kolon eklenir / kalkar: şema uyarısı
        $this->app->forgetInstance(FidelioImporter::class);
        $changed = self::row('4', ['NEWCOL' => 'x']);
        unset($changed['HOBBY']);
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [$changed], 'test');
        $this->assertSame([1, 1], [$this->gaps()['NEWCOL|schema_added'], $this->gaps()['HOBBY|schema_removed']]);
    }

    /** eslesme.json ile çevrilen bilinmeyen kodda ham kayda Fidelio'nun ham değeri yazılır; "AAA → BBB" yalnız rapor / ekran (Yazılımcı 3 bulgu 2). */
    public function test_mapped_unknown_code_keeps_the_raw_fidelio_value_in_the_raw_record(): void
    {
        $dir = sys_get_temp_dir().'/fidelio-gap-map-'.uniqid();
        mkdir($dir);
        $row = self::row('1', ['NATION' => 'ZZ', 'COUNTRY' => 'ZZ']);
        $h = fopen($dir.'/PRO_ISV_PROFILEINFO.csv', 'w');
        fputcsv($h, array_keys($row), ';', '"', '');
        fputcsv($h, array_map(fn ($v) => (string) $v, array_values($row)), ';', '"', '');
        fclose($h);
        file_put_contents($dir.'/eslesme.json', json_encode(['countries' => ['ZZ' => 'QQ']]));
        try {
            $report = app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
        $this->assertSame(['ZZ → QQ'], array_keys($report['missing_codes']['countries'] ?? []));
        $this->assertSame('ZZ', json_decode((string) DB::table('pms_legacy_extras')->where('legacy_id', '1')->value('data'), true)['countries'] ?? null);
        $this->assertSame(['ZZ'], json_decode((string) DB::table('pms_legacy_field_gaps')->where('column_name', 'countries')->value('examples'), true));
    }

    /**
     * Test bulgusu ae: tanınmayan belge türü (XX) sessizce kimlik kartı olmaz: kayıt yine yazılır, veri farkına "tanınmayan kod" olarak
     * ham koduyla düşer; eslesme.json `document_types` ile eşlenince yeniden okumada belge doğru türe geçer, fark kalkar.
     */
    public function test_unknown_document_type_is_kept_and_logged_then_fixed_after_mapping(): void
    {
        $row = self::row('1', ['PERSONAL_DOC_TYPE' => 'XX', 'PERSONAL_DOC_NUMBER' => 'P1234567']);
        $type = fn () => DB::table('pms_profile_identities')->where('profile_id', DB::table('pms_profiles')->where('legacy_id', '1')->value('id'))->pluck('document_type')->all();
        $this->import([$row, self::row('2', ['PERSONAL_DOC_TYPE' => 'PAS', 'PERSONAL_DOC_NUMBER' => 'U7654321'])]);
        $this->assertSame(['id_card'], $type());
        $this->assertSame(1, $this->gaps()['PERSONAL_DOC_TYPE|unknown_code'] ?? null);
        $this->assertSame(['XX'], json_decode((string) DB::table('pms_legacy_field_gaps')->where('column_name', 'PERSONAL_DOC_TYPE')->value('examples'), true));
        $this->assertSame('XX', json_decode((string) DB::table('pms_legacy_extras')->where('legacy_id', '1')->value('data'), true)['PERSONAL_DOC_TYPE'] ?? null);

        // Kod eşlendi (XX → PAS): yeniden okumada belge pasaport olur, çift belge açılmaz, fark kalkar
        $dir = sys_get_temp_dir().'/fidelio-doc-map-'.uniqid();
        mkdir($dir);
        $h = fopen($dir.'/PRO_ISV_PROFILEINFO.csv', 'w');
        fputcsv($h, array_keys($row), ';', '"', '');
        fputcsv($h, array_map(fn ($v) => (string) $v, array_values($row)), ';', '"', '');
        fclose($h);
        file_put_contents($dir.'/eslesme.json', json_encode(['document_types' => ['XX' => 'PAS']]));
        try {
            app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
        $this->assertSame(['passport'], $type());
        $this->assertSame(0, $this->gaps()['PERSONAL_DOC_TYPE|unknown_code']);
    }

    public function test_screen_csv_decision_and_promote(): void
    {
        $this->import([self::row('1', ['HOBBY' => 'Golf']), self::row('2', ['HOBBY' => 'Yelken']), self::row('3')]);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);

        $this->get(route('setup.fidelio-sync.gaps'))->assertOk()->assertSee('HOBBY')->assertSee('Golf')->assertSee('66,7 %')->assertSee('data-fidelio-tabs', false);
        $this->get(route('setup.fidelio-sync'))->assertOk()->assertSee(route('setup.fidelio-sync.gaps'), false);
        $csv = $this->get(route('setup.fidelio-sync.gaps.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('profiles;PRO_ISV_PROFILEINFO;HOBBY;unmapped;2;3;66.7;6;"Golf | Yelken"', $csv);

        $id = (int) DB::table('pms_legacy_field_gaps')->where('column_name', 'HOBBY')->value('id');
        $this->post(route('setup.fidelio-sync.gaps.decide', $id), ['decision' => 'ignore'])->assertRedirect();
        $this->get(route('setup.fidelio-sync.gaps'))->assertDontSee('data-gap="PRO_ISV_PROFILEINFO.HOBBY.unmapped"', false);
        $this->get(route('setup.fidelio-sync.gaps', ['show' => 'all']))->assertSee('data-gap="PRO_ISV_PROFILEINFO.HOBBY.unmapped"', false);
        $this->post(route('setup.fidelio-sync.gaps.decide', $id), ['decision' => 'bogus'])->assertSessionHasErrors('decision');

        // Alan açıldı: ham değer boş alana taşınır, RS PMS'te girilmiş değer ezilmez, korunan kolona yazılmaz
        $p2 = DB::table('pms_profiles')->where('legacy_id', '2')->value('id');
        DB::table('pms_profiles')->where('id', $p2)->update(['position' => 'Elle girildi']);
        $this->artisan('pms:legacy-promote', ['--field' => 'position', '--from' => 'HOBBY', '--dry-run' => true])->assertSuccessful();
        $this->assertNull(DB::table('pms_profiles')->where('legacy_id', '1')->value('position'));
        $this->artisan('pms:legacy-promote', ['--field' => 'position', '--from' => 'hobby'])->assertSuccessful();
        $this->assertSame(['Golf', 'Elle girildi'], [DB::table('pms_profiles')->where('legacy_id', '1')->value('position'), DB::table('pms_profiles')->where('id', $p2)->value('position')]);
        $this->assertSame('open', DB::table('pms_legacy_field_gaps')->where('id', $id)->value('decision'));
        $this->artisan('pms:legacy-promote', ['--field' => 'legacy_id', '--from' => 'HOBBY'])->assertFailed();
        $this->artisan('pms:legacy-promote', ['--field' => 'no_such_column', '--from' => 'HOBBY'])->assertFailed();
    }

    public function test_card_numbers_masked_csv_cells_neutralised_and_promote_skips_unfit_values(): void
    {
        $this->import([self::row('1', ['HOBBY' => '=HYPERLINK("x")', 'NOTE1' => 'kart 4111 1111 1111 1111 tel 05331234567']),
            self::row('2', ['HOBBY' => 'Golf', 'NOTE1' => '5500000000000004', 'WEDDING' => '12.06.2001', 'SCORE' => 'çok']),
            self::row('3', ['WEDDING' => 'bilinmiyor', 'SCORE' => '42'])]);
        $raw = DB::table('pms_legacy_extras')->pluck('data')->implode(' ');
        $this->assertStringNotContainsString('4111 1111 1111 1111', $raw);
        $this->assertStringNotContainsString('5500000000000004', $raw);
        $this->assertSame('kart ••••••••••••1111 tel 05331234567', json_decode(DB::table('pms_legacy_extras')->where('legacy_id', '1')->value('data'), true)['NOTE1']);
        $this->assertStringContainsString('••••••••••••0004', (string) DB::table('pms_legacy_field_gaps')->where('column_name', 'NOTE1')->value('examples'));

        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $csv = $this->actingAs($user)->get(route('setup.fidelio-sync.gaps.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString(";\"'=HYPERLINK(\"\"x\"\") | Golf\";", $csv);
        $this->assertStringNotContainsString('5500000000000004', $csv);

        // Kişisel veri olabilecek kolon (NOTE1, NAME1 kesildi): örnek ana tabloda ve CSV'de gösterilmez, saklanan örnek değişmez (Yazılımcı 1 bulgu 3)
        $this->assertStringNotContainsString('0004', $csv);
        $this->assertStringContainsString('PRO_ISV_PROFILEINFO;NOTE1;unmapped;2;3;66.7;', $csv);
        $this->assertStringContainsString(__('pms.fidelio_gaps.unused_private'), $csv);
        $page = $this->get(route('setup.fidelio-sync.gaps', ['show' => 'all']))->assertOk()->assertSee('data-gap-private', false)->assertSee('HYPERLINK');
        $this->assertStringNotContainsString('0004', (string) $page->getContent());
        $this->assertStringNotContainsString('05331234567', (string) $page->getContent());
        $this->assertStringContainsString('0004', (string) DB::table('pms_legacy_field_gaps')->where('column_name', 'NOTE1')->value('examples'));
        // Maske listesi: HES kodu, medeni hal, serbest metin gerekçe, iletişim değeri yedek adı (Yazılımcı 3 bulgu 5)
        foreach (['HES_CODE', 'MEDENIHALI', 'RATEDIFFREASON', 'pms_profile_communications.value'] as $column) {
            $this->assertTrue(LegacyGapRecorder::personal($column), $column);
        }
        $this->assertFalse(LegacyGapRecorder::personal('RATECODE'));

        // Tarih kolonu: çevrilir; okunamayan atlanır. Sayı kolonu: sayı olmayan atlanır. Komut yarıda durmaz.
        $this->artisan('pms:legacy-promote', ['--field' => 'wedding_date', '--from' => 'WEDDING'])->assertSuccessful()->expectsOutputToContain('bilinmiyor');
        $this->assertSame(['2001-06-12', null], [substr((string) DB::table('pms_profiles')->where('legacy_id', '2')->value('wedding_date'), 0, 10),
            DB::table('pms_profiles')->where('legacy_id', '3')->value('wedding_date')]);
        $this->artisan('pms:legacy-promote', ['--field' => 'commission_pct', '--from' => 'SCORE'])->assertSuccessful();
        $this->assertSame([null, 42.0], [DB::table('pms_profiles')->where('legacy_id', '2')->value('commission_pct'),
            (float) DB::table('pms_profiles')->where('legacy_id', '3')->value('commission_pct')]);
        // Uzunluk sınırı (yalnız uzunluğu bilinen veritabanında: MariaDB varchar)
        $this->assertSame(['xxxxx', 'uzun (5 > 3)'], LegacyPromote::fit('xxxxx', ['type_name' => 'varchar', 'type' => 'varchar(3)']));
        $this->assertSame(['abc', null], LegacyPromote::fit('abc', ['type_name' => 'varchar', 'type' => 'varchar(3)']));
    }
}
