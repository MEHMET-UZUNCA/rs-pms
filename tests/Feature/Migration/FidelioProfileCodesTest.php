<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Database\ColumnLengths;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Profil ADAY'ı, otelin Fidelio kodları: tek harfli dil (T/E/R/G/F/I), KKTC uyruğu (KK), belge türü IDC / PAS (uyruğa göre KKTC / TC
 * kimliği, TCIDNO ile çift yazılmaz), cinsiyet 3 (bilinmiyor). Bilinmeyen kod boş kalır ve eksik kod raporlanır; kod eklenip yeniden
 * okununca personel değiştirmediyse dolar. Veriler uydurmadır.
 */
class FidelioProfileCodesTest extends DomainTestCase
{
    private const TC = '10000000146';   // sağlaması geçerli örnek TC numarası

    private function row(string $id, array $extra = []): array
    {
        return array_merge(['PROFILE_ID' => $id, 'NAME1' => 'AD'.$id, 'NAME2' => 'TEST', 'PROFILE_INTERNALCATEGORY' => '4',
            'CREATIONDATE' => '2024-01-15 10:00:00', 'NATION' => 'TR', 'COUNTRY' => 'TR', 'ACTIVE_STATUS' => '1'], $extra);
    }

    private function import(array $rows): array
    {
        return app(FidelioImporter::class)->importFrom('profiles', $this->property, $rows, 'test:profiles');
    }

    private function profile(string $id): object
    {
        return DB::table('pms_profiles')->where('legacy_system', 'fidelio')->where('legacy_id', $id)->first();
    }

    /** @return array<string, string> numara → tür */
    private function documents(string $id): array
    {
        return DB::table('pms_profile_identities')->where('profile_id', $this->profile($id)->id)->pluck('document_type', 'document_number')->all();
    }

    public function test_single_letter_languages_and_unknown_codes_are_reported(): void
    {
        $result = $this->import([
            $this->row('1', ['PROFILELANGUAGE' => 'T']), $this->row('2', ['PROFILELANGUAGE' => 'E']), $this->row('3', ['PROFILELANGUAGE' => 'R']),
            $this->row('4', ['PROFILELANGUAGE' => 'G']), $this->row('5', ['PROFILELANGUAGE' => 'F']), $this->row('6', ['PROFILELANGUAGE' => 'I']),
            $this->row('7', ['PROFILELANGUAGE' => 'GER']), $this->row('8', ['PROFILELANGUAGE' => 'XYZ']), $this->row('9', ['PROFILELANGUAGE' => 'QQ']),
            $this->row('10', ['PROFILELANGUAGE' => 'de']),
        ]);
        $this->assertSame(['tr', 'en', 'ru', 'de', 'fr', 'it', 'de', null, null, 'de'],
            array_map(fn ($i) => $this->profile((string) $i)->language_code, range(1, 10)));
        $this->assertSame(['XYZ' => 1, 'QQ' => 1], $result['missing_codes']['languages']);
    }

    public function test_kktc_nationality_and_id_card_types(): void
    {
        $this->assertSame('KK', DB::table('pms_countries')->where('fidelio_code', 'KK')->value('code'), 'KKTC satırı (KK)');
        $this->assertNull(DB::table('pms_countries')->where('code', 'KK')->value('iso3'));
        $this->import([
            $this->row('1', ['NATION' => 'KK', 'COUNTRY' => 'KK', 'PERSONAL_DOC_TYPE' => 'IDC', 'PERSONAL_DOC_NUMBER' => '123456']),
            $this->row('2', ['NATION' => 'TR', 'PERSONAL_DOC_TYPE' => 'IDC', 'PERSONAL_DOC_NUMBER' => self::TC, 'TCIDNO' => self::TC]),
            $this->row('3', ['NATION' => 'TR', 'PERSONAL_DOC_TYPE' => 'IDC', 'PERSONAL_DOC_NUMBER' => '12345678901']),   // sağlama tutmuyor
            $this->row('4', ['NATION' => 'DE', 'PERSONAL_DOC_TYPE' => 'PAS', 'PERSONAL_DOC_NUMBER' => 'C01X00T47']),
            $this->row('5', ['NATION' => 'DE', 'PERSONAL_DOC_TYPE' => 'IDC', 'PERSONAL_DOC_NUMBER' => 'L01X00T47', 'SEX' => '3']),
        ]);
        $this->assertSame('KK', $this->profile('1')->nationality_code);
        $this->assertSame('KK', DB::table('pms_profile_addresses')->where('profile_id', $this->profile('1')->id)->value('country_code'));
        $this->assertSame(['123456' => 'kktc_id'], $this->documents('1'));
        $this->assertSame('KK', DB::table('pms_profile_identities')->where('profile_id', $this->profile('1')->id)->value('issuing_country'));
        $this->assertSame([self::TC => 'tc_id'], $this->documents('2'), 'IDC ile TCIDNO aynı numara: tek TC kimliği');
        $this->assertSame(['12345678901' => 'id_card'], $this->documents('3'));
        $this->assertSame(['C01X00T47' => 'passport'], $this->documents('4'));
        $this->assertSame(['L01X00T47' => 'id_card'], $this->documents('5'));
        $this->assertNull($this->profile('5')->gender, 'SEX 3: bilinmiyor');
        $this->assertTrue(FidelioImporter::validTc(self::TC));
    }

    public function test_added_code_fills_on_reimport_unless_staff_changed_it(): void
    {
        $first = $this->import([$this->row('1', ['NATION' => 'QZ']), $this->row('2', ['NATION' => 'QZ'])]);
        $this->assertSame(['QZ' => 2], $first['missing_codes']['countries']);
        $this->assertNull($this->profile('1')->nationality_code);

        // Personel 2'nin uyruğunu elle girdi
        $this->actingAs(User::create(['username' => 'FO1', 'name' => 'Ön büro', 'email' => 'fo1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]));
        $id = (int) $this->profile('2')->id;
        DB::table('pms_profiles')->where('id', $id)->update(['nationality_code' => 'DE']);
        Audit::record('profile', $id, 'updated', ['nationality_code' => null], ['nationality_code' => 'DE'], null, $this->property);

        // Kod eklenir (uydurma QZ), yeniden okunur
        DB::table('pms_countries')->updateOrInsert(['code' => 'QZ'], ['name_tr' => 'Deneme', 'name_en' => 'Test', 'fidelio_code' => 'QZ']);
        $again = $this->import([$this->row('1', ['NATION' => 'QZ']), $this->row('2', ['NATION' => 'QZ'])]);
        $this->assertArrayNotHasKey('countries', $again['missing_codes']);
        $this->assertSame('QZ', $this->profile('1')->nationality_code);
        $this->assertSame('DE', $this->profile('2')->nationality_code, 'personelin değişikliği korunur');
    }

    /** Uzunluk: sessiz kısaltma yok. Görünen ad alanı aşarsa kesilir ve "kesildi" raporlanır; kart kodu / adı / numarası kesilir ve sayılır. */
    public function test_long_display_name_and_card_fields_are_cut_and_reported(): void
    {
        if (DB::getDriverName() === 'sqlite') {   // SQLite uzunluk saklamaz: MariaDB uzunlukları
            ColumnLengths::fake(['pms_profiles' => ['display_name' => 200, 'last_name' => 100, 'company_name' => 150]]);
        }
        try {
            $this->import([$this->row('1', ['NAME1' => str_repeat('Ç', 90), 'NAME2' => str_repeat('Ş', 300)])]);
            $this->assertSame(ColumnLengths::of('pms_profiles')['display_name'], mb_strlen($this->profile('1')->display_name));   // MariaDB 250
            $this->assertSame(1, DB::table('pms_legacy_field_gaps')->where('kind', 'truncated')->where('column_name', 'pms_profiles.display_name')->value('non_empty'));
        } finally {
            ColumnLengths::fake(null);
        }

        $cards = app(FidelioImporter::class)->importFrom('cards', $this->property, [
            ['PROFILE_ID' => '1', 'CARDROLE' => '4', 'SHORTDESC' => 'LOYALTY', 'LONGDESC' => str_repeat('Sadakat ', 20), 'CARDVALUE' => str_repeat('7', 120)],
        ], 'test:cards');
        $this->assertSame(['SHORTDESC' => 1, 'LONGDESC' => 1, 'CARDVALUE' => 1], $cards['truncated']);
        $this->assertSame('LOY', DB::table('pms_membership_types')->where('property_id', $this->property)->where('role', 'loyalty')->value('code'));
        $this->assertSame(100, mb_strlen((string) DB::table('pms_profile_memberships')->where('profile_id', $this->profile('1')->id)->value('number')));
    }

    /** Fidelio'da pasif VIP 11 ve 13 eski kayıtlarda var: pasif satır olarak bulunur, eksik kod olmaz; yeni seçimde (etkin liste) çıkmaz. */
    public function test_legacy_vip_codes_11_and_13_are_found(): void
    {
        $result = $this->import([$this->row('1', ['VIPCODE' => '11']), $this->row('2', ['VIPCODE' => '13']), $this->row('3', ['VIPCODE' => '12'])]);
        $vip = fn (string $id) => DB::table('pms_vip_levels')->where('id', $this->profile($id)->vip_level_id)->value('name');
        $this->assertSame(['VIP 11', 'VIP 13', null], [$vip('1'), $vip('2'), $vip('3')]);
        $this->assertSame(['12' => 1], $result['missing_codes']['vip_levels']);
        $this->assertSame(0, DB::table('pms_vip_levels')->where('property_id', $this->property)->whereIn('code', ['11', '13'])->where('is_active', true)->count());
    }

    /**
     * Profil ham kaydı: 52 kolonun dolu olanları düz JSON (boş yazılmaz), kart numarasına benzeyen maskeli; RS PMS'te değişen ve
     * yazılmayan kayıtta da yeniden okumada güncellenir; veri farkı sayacı bozulmaz; anonimleştirme siler.
     */
    public function test_profile_raw_record_is_kept_updated_and_anonymized(): void
    {
        $row = $this->row('1', ['NAME1' => 'DEMIR', 'NAME2' => 'ALI', 'OCCUPATION' => '', 'PROFILELANGUAGE' => 'NULL', 'ANAADI' => 'AYSE',
            'COMMENTS' => 'kart 4111 1111 1111 1111 ile ödedi', 'EMAIL' => 'demir@example.test']);
        $this->import([$row]);
        $raw = LegacyRawRecords::get($this->property, 'profiles', '1');
        $this->assertSame('PRO_ISV_PROFILEINFO', $raw['view']);
        $this->assertArrayNotHasKey('rows', $raw);
        $this->assertSame(['DEMIR', 'AYSE'], [$raw['common']['NAME1'], $raw['common']['ANAADI']]);
        $this->assertArrayNotHasKey('OCCUPATION', $raw['common']);
        $this->assertArrayNotHasKey('PROFILELANGUAGE', $raw['common']);
        $this->assertSame('kart ••••••••••••1111 ile ödedi', $raw['common']['COMMENTS']);
        $seen = fn () => (int) DB::table('pms_legacy_field_gaps')->where('column_name', '*')->where('kind', 'seen')->value('non_empty');
        $this->assertSame(1, $seen());

        // Personel profili değiştirdi: kayıt yazılmaz, ham kayıt güncellenir; sayaç çift saymaz
        $this->actingAs(User::create(['username' => 'FO1', 'name' => 'Ön büro', 'email' => 'fo1@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]));
        $id = (int) $this->profile('1')->id;
        DB::table('pms_profiles')->where('id', $id)->update(['display_name' => 'DEMIR, ALİ']);
        Audit::record('profile', $id, 'updated', ['display_name' => 'DEMIR, ALI'], ['display_name' => 'DEMIR, ALİ'], null, $this->property);
        $this->import([array_merge($row, ['NAME2' => 'ALI RIZA'])]);
        $this->assertSame('DEMIR, ALİ', $this->profile('1')->display_name);
        $this->assertSame('ALI RIZA', LegacyRawRecords::get($this->property, 'profiles', '1')['common']['NAME2']);
        $this->assertSame(1, $seen());

        app(ProfileAnonymizer::class)->anonymize(Profile::query()->findOrFail($id), null);
        $this->assertNull(LegacyRawRecords::get($this->property, 'profiles', '1'));
        $this->import([$row]);   // anonim profil yeniden okunmaz
        $this->assertNull(LegacyRawRecords::get($this->property, 'profiles', '1'));
    }

    /** Çok satırlı kayıt (rezervasyon geceleri): ortak kolonlar bir kez, değişenler gece başına. */
    public function test_raw_record_keeps_common_columns_once_and_varying_ones_per_row(): void
    {
        $raw = LegacyRawRecords::compose('PRO_ISV_RESERVATIONINFO', [
            ['RESERVATION_ID' => '7', 'RATECODE' => 'BAR', 'RESDETAIL_DATE' => '2025-01-01', 'PRICE' => '100', 'NOTE' => ''],
            ['RESERVATION_ID' => '7', 'RATECODE' => 'BAR', 'RESDETAIL_DATE' => '2025-01-02', 'PRICE' => '120', 'NOTE' => ' '],
        ]);
        $this->assertSame(['RESERVATION_ID' => '7', 'RATECODE' => 'BAR'], $raw['common']);
        $this->assertSame([['RESDETAIL_DATE' => '2025-01-01', 'PRICE' => '100'], ['RESDETAIL_DATE' => '2025-01-02', 'PRICE' => '120']], $raw['rows']);
    }
}
