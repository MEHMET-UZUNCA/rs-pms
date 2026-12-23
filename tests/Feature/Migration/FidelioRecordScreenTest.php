<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioColumns;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\LegacyGapRecorder;
use App\Domain\Migration\LegacyRawRecords;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * "Fidelio kaydı" ekranı (profil / rezervasyon kartı, salt okunur) ve veri farkı raporunun "Fidelio'da dolu, RS PMS'te kullanılmıyor" grubu.
 */
class FidelioRecordScreenTest extends DomainTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('ADMIN', 'admin');
    }

    private function user(string $name, string $role, array $permissions = []): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $roleId = DB::table('pms_roles')->where('code', $role)->value('id') ?? DB::table('pms_roles')->insertGetId(['code' => $role, 'name' => $role]);
        foreach ($permissions as $code) {
            DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => DB::table('pms_permissions')->where('code', $code)->value('id')]);
        }
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $roleId]);

        return $u;
    }

    private function profileRow(string $id, array $extra = []): array
    {
        return $extra + ['PROFILE_ID' => $id, 'NAME1' => 'KAYA', 'NAME2' => 'AYSE', 'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR', 'ACTIVE_STATUS' => '1',
            'CREATIONDATE' => '2024-01-15 10:00:00', 'EMAIL' => 'ayse@example.test'];
    }

    private function importProfiles(array $rows): void
    {
        app(FidelioImporter::class)->importFrom('profiles', $this->property, $rows, 'test:profiles');
    }

    public function test_column_map_is_the_mapping_document(): void
    {
        $doc = (string) file_get_contents(base_path('docs/fidelio/kolon-kolon.md'));
        foreach (FidelioColumns::MAP as $view => $map) {
            $section = explode("\n## ", explode('## '.$view, $doc)[1])[0];
            preg_match_all('/^\| \d+ \| (\S+) \| (.*) \|$/m', $section, $m);
            $this->assertSame(array_combine($m[1], $m[2]), $map, $view.': docs/fidelio/kolon-kolon.md ile FidelioColumns ayrıştı');
        }
    }

    public function test_profile_card_shows_the_fidelio_record_masked_with_targets_and_unused_columns_and_hides_it_when_anonymized(): void
    {
        // Kullanılmayan iki kolon: biri kart numarası (maskeli), biri Fidelio'ya özel
        $this->importProfiles([$this->profileRow('1002', ['XNOTE_CARD' => 'kart 4111 1111 1111 1111', 'ROOMVIEW' => 'SEA'])]);
        $id = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');

        $this->actingAs($this->admin)->get(route('profiles.edit', $id))->assertOk()->assertSee('data-legacy-record-link', false);
        $page = $this->actingAs($this->admin)->get(route('profiles.fidelio', $id))->assertOk()
            ->assertSee('data-legacy-record="PRO_ISV_PROFILEINFO"', false)
            ->assertSee('data-legacy-column="NAME1"', false)->assertSee('pms_profiles.last_name')
            ->assertSee('ayse@example.test')
            ->assertSee('••••••••••••1111')->assertDontSee('4111 1111 1111 1111');
        $html = $page->getContent();
        $row = fn (string $c) => (string) preg_replace('/^.*?(<tr data-legacy-column="'.$c.'">.*?<\/tr>).*$/s', '$1', $html);
        $this->assertStringContainsString('data-legacy-unused', $row('ROOMVIEW'));
        $this->assertStringContainsString(__('pms.legacy_record.unknown_target'), $row('ROOMVIEW'));
        $this->assertStringNotContainsString('data-legacy-unused', $row('NAME1'));   // aktarım okudu
        $this->assertStringContainsString('data-legacy-unused-count="2"', $html);

        // Yetki kartınki: profili görüp düzenleyemeyen (kartı açamayan) Fidelio kaydını da göremez
        $viewer = $this->user('GOR', 'profile_view', ['profiles.view']);
        $this->actingAs($viewer)->get(route('profiles.fidelio', $id))->assertForbidden();

        // KVKK: anonim profilde yok
        DB::table('pms_profiles')->where('id', $id)->update(['anonymized_at' => now()]);
        $this->actingAs($this->admin)->get(route('profiles.edit', $id))->assertOk()->assertDontSee('data-legacy-record-link', false);
        $this->actingAs($this->admin)->get(route('profiles.fidelio', $id))->assertNotFound();
        // Ham kaydı olmayan (RS PMS'te açılmış) profil
        $own = (int) DB::table('pms_profiles')->whereNull('legacy_id')->value('id');
        if ($own) {
            $this->actingAs($this->admin)->get(route('profiles.fidelio', $own))->assertNotFound();
        }
    }

    /** SORU-38: profile bağlı view'ların ham kaydı ayrı bölüm; kaydı olmayan view'ın bölümü yok. İngilizce ekranda açıklamalar İngilizce. */
    public function test_every_raw_view_of_the_profile_and_reservation_is_a_section_and_descriptions_follow_the_language(): void
    {
        $this->importProfiles([$this->profileRow('1002'), $this->profileRow('1003')]);
        $id = (int) DB::table('pms_profiles')->where('legacy_id', '1002')->value('id');
        LegacyRawRecords::store($this->property, 'identities', 'PRO_GIYKIMBIL', '1002', [
            ['PROFILE_ID' => '1002', 'BABAADI' => 'MEHMET', 'GELISTARIHI' => '2024-05-01', 'SIRANO' => '1'], ['PROFILE_ID' => '1002', 'BABAADI' => 'MEHMET', 'GELISTARIHI' => '2023-01-01', 'SIRANO' => '2']]);
        LegacyRawRecords::store($this->property, 'cards', 'PRO_ISV_MEMBERCARDINFO', '1002', [['PROFILE_ID' => '1002', 'CARDROLE' => '4', 'CARDVALUE' => 'SADIK-77']]);
        LegacyRawRecords::store($this->property, 'links', 'PRO_ISV_IND_FAM_LINKS', '1003', [['PROFILE_ID' => '1003', 'LINKED_PROFILE_ID' => '1002', 'LINK_TYPE' => 'SPOUSE']]);   // başka profilin
        $views = function (string $url): array {
            preg_match_all('/data-legacy-record="(\w+)"/', $this->actingAs($this->admin)->get($url)->assertOk()->getContent(), $m);

            return $m[1];
        };
        app()->setLocale('en');
        $url = route('profiles.fidelio', $id);
        $this->assertSame(['PRO_ISV_PROFILEINFO', 'PRO_GIYKIMBIL', 'PRO_ISV_MEMBERCARDINFO'], $views($url));
        $this->actingAs($this->admin)->get($url)->assertSee('Identity notification')->assertSee('Changing row by row (2 rows)')->assertSee('SADIK-77')
            ->assertSee('Derived (checked_in_at)')->assertSee('Not used (list row number)')->assertDontSee('Türetilir')->assertDontSee('Kullanılmaz')
            ->assertDontSee('Linked profiles');

        // Yalnız bağlı view'ın ham kaydı olan profilde de açılır
        DB::table('pms_legacy_raw_records')->where('legacy_id', '1003')->where('entity', 'profiles')->delete();
        $this->assertSame(['PRO_ISV_IND_FAM_LINKS'], $views(route('profiles.fidelio', DB::table('pms_profiles')->where('legacy_id', '1003')->value('id'))));

        $res = $this->reservation($this->roomType(), $this->rateCode(), '2026-12-01', 2);
        DB::table('pms_reservations')->where('id', $res)->update(['legacy_system' => 'fidelio', 'legacy_id' => '900-2']);
        LegacyRawRecords::store($this->property, 'reservations', 'PRO_ISV_RESERVATIONINFO', '900', [['RESERVATION_ID' => '900', 'GUESTNAME' => 'Kaya']]);
        $this->assertSame(['PRO_ISV_RESERVATIONINFO'], $views(route('reservations.fidelio', $res)));
        LegacyRawRecords::store($this->property, 'guests', 'PRO_ISV_MULTIGUEST_LIST', '900', [['RESERVATION_ID' => '900', 'MULTIGUEST_PROFILE_ID' => '1003']]);
        $this->assertSame(['PRO_ISV_RESERVATIONINFO', 'PRO_ISV_MULTIGUEST_LIST'], $views(route('reservations.fidelio', $res)));
    }

    public function test_every_column_description_has_an_english_text(): void
    {
        foreach (FidelioColumns::MAP as $view => $map) {
            foreach ($map as $column => $target) {
                $this->assertSame($target, FidelioColumns::label($target, 'tr'));
                $this->assertDoesNotMatchRegularExpression('/[çğıöşüÇĞİÖŞÜ]|\b(ham|yoksa|kendisi|gece|toplam|kadar|tek|harf)\b/ui', (string) FidelioColumns::label($target, 'en'),
                    "{$view}.{$column}: FidelioColumns::EN'e İngilizcesi eklenmeli");
            }
        }
        $this->assertNull(FidelioColumns::label(null, 'en'));
    }

    public function test_reservation_card_shows_common_columns_and_night_by_night_changes_for_every_room(): void
    {
        $this->importProfiles([$this->profileRow('1002')]);
        $type = DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'YMT')->value('code');
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        $rows = [];
        foreach ([['27PRO', 'AGI', '4000'], ['27IND', 'IND', '4200']] as $i => [$rate, $market, $amount]) {
            $rows[] = ['RESERVATION_ID' => '851', 'DETAIL_ID' => 85100 + $i, 'DETAIL_DATE' => $bd->addDays(5 + $i)->toDateString(), 'ARRIVALDATE' => $bd->addDays(5)->toDateString(),
                'DEPARTUREDATE' => $bd->addDays(7)->toDateString(), 'ROOMTYPE' => $type, 'RATEROOMTYPE' => $type, 'NOOFROOMS' => 2, 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                'RATECODE' => $rate, 'MARKETCODE' => $market, 'SOURCECODE' => 'DIR', 'CURRENCY' => 'TRL', 'EXCHANGERATE' => '1', 'RATECODEAMOUNT' => $amount,
                'PROFILE_ID' => '1002', 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 0, 'GUESTNAME' => 'Kaya, Ayse'];
        }
        app(FidelioImporter::class)->importFrom('reservations', $this->property, $rows, 'test', ['from' => $bd->subDays(60)->toDateString()]);
        $ids = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->orderBy('id')->pluck('id', 'legacy_id')->mapWithKeys(fn ($v, $k) => ['R'.$k => $v]);
        $this->assertSame(['R851', 'R851-2'], $ids->keys()->all());

        foreach ($ids as $id) {   // iki oda: ikisinde de ana RESERVATION_ID'nin ham kaydı
            $this->actingAs($this->admin)->get(route('reservations.edit', $id))->assertOk()->assertSee('data-legacy-record-link', false);
            $html = $this->actingAs($this->admin)->get(route('reservations.fidelio', $id))->assertOk()
                ->assertSee('data-legacy-record="PRO_ISV_RESERVATIONINFO"', false)->assertSee('Kaya, Ayse')
                ->assertSee('data-legacy-night="2"', false)->assertDontSee('data-legacy-night="3"', false)->getContent();
            $this->assertMatchesRegularExpression('/<th class="font-mono" data-legacy-column="RATECODE">/', $html);   // gece gece değişen
            $this->assertMatchesRegularExpression('/<tr data-legacy-column="CURRENCY">.*?TRL.*?pms_reservation_nights\.currency_code/s', $html);
        }
        $this->actingAs($this->user('GOR', 'res_view', ['reservations.view']))->get(route('reservations.fidelio', $ids['R851']))->assertForbidden();

        // SORU-45: folyo arşivinde hareketi olan rezervasyonda "Folyo hareketleri" (her odada ana RESERVATION_ID'ninki); arşivde yoksa bağlantı yok
        $this->actingAs($this->admin)->get(route('reservations.fidelio', $ids['R851']))->assertDontSee('data-legacy-folio-link', false);
        $this->actingAs($this->admin)->get(route('reservations.fidelio-folio', $ids['R851']))->assertNotFound();
        LegacyFolio::storePostings($this->property, [['POSTING_ID' => '901', 'POSTING_RES_ID' => '851', 'POSTING_DATE' => $bd->toDateString(),
            'POSTING_DC_DESCRIPTION' => 'Oda', 'POSTING_SUMUPAMOUNT' => '4000', 'BASECURRENCY' => 'TRL']]);
        foreach ($ids as $id) {
            $this->actingAs($this->admin)->get(route('reservations.fidelio', $id))->assertSee('href="'.route('reservations.fidelio-folio', $id).'" data-legacy-folio-link', false);
            $this->actingAs($this->admin)->get(route('reservations.fidelio-folio', $id))->assertOk()->assertSee('data-legacy-posting="901"', false)
                ->assertSee('href="'.route('reservations.fidelio', $id).'"', false);
        }
        // SORU-44: salt okunur sayfa için görme + folyo görme yeter (düzenleme gerekmez); biri eksikse yasak
        $this->actingAs($this->user('FOLYO', 'res_folio', ['reservations.view', 'cashiering.billing']))->get(route('reservations.fidelio-folio', $ids['R851']))->assertOk()
            ->assertSee('data-legacy-posting="901"', false)->assertSee('href="'.route('reservations.navigator').'"', false);
        $this->actingAs($this->user('GOR2', 'res_view', ['reservations.view']))->get(route('reservations.fidelio-folio', $ids['R851']))->assertForbidden();
        $this->actingAs($this->user('KASA', 'billing_only', ['cashiering.billing']))->get(route('reservations.fidelio-folio', $ids['R851']))->assertForbidden();
        // Yetki rota başına: profili görmek rezervasyon yolunu açmaz
        $this->actingAs($this->user('PROF', 'prof_folio', ['profiles.view', 'cashiering.billing']))->get(route('reservations.fidelio-folio', $ids['R851']))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reservations.fidelio', $ids['R851']))->assertOk();

        DB::table('pms_profiles')->where('legacy_id', '1002')->update(['anonymized_at' => now()]);   // misafiri anonim: yok
        $this->actingAs($this->admin)->get(route('reservations.fidelio', $ids['R851']))->assertNotFound();
        $this->actingAs($this->admin)->get(route('reservations.fidelio-folio', $ids['R851']))->assertNotFound();
        $this->actingAs($this->admin)->get(route('reservations.edit', $ids['R851']))->assertOk()->assertDontSee('data-legacy-record-link', false);
    }

    public function test_gap_report_lists_filled_but_unused_columns_on_top_without_personal_examples(): void
    {
        $this->importProfiles([
            $this->profileRow('1002', ['ROOMVIEW' => 'SEA', 'PRIVATE_REMARK' => 'Eşi Mehmet, alerjisi var']),
            $this->profileRow('1003', ['ROOMVIEW' => 'GARDEN']),
            $this->profileRow('1004', ['ROOMVIEW' => 'SEA', 'PRIVATE_REMARK' => 'VIP karşılama']),
        ]);
        $this->assertTrue(LegacyGapRecorder::personal('PRIVATE_REMARK'));
        $this->assertTrue(LegacyGapRecorder::personal('GUESTNAME'));
        $this->assertTrue(LegacyGapRecorder::personal('MOBILETELEPHONE'));
        $this->assertFalse(LegacyGapRecorder::personal('ROOMVIEW'));
        $this->assertFalse(LegacyGapRecorder::personal('AGENTNAME_ID'));

        $html = $this->actingAs($this->admin)->get(route('setup.fidelio-sync.gaps'))->assertOk()->assertSee(__('pms.fidelio_gaps.unused_title'))->getContent();
        $group = explode('data-gap-filters', $html)[0];   // üstteki grup, filtrelerden önce
        preg_match('/<tr data-gap-unused-column="PRO_ISV_PROFILEINFO\.ROOMVIEW">(.*?)<\/tr>/s', $group, $view);
        preg_match('/<tr data-gap-unused-column="PRO_ISV_PROFILEINFO\.PRIVATE_REMARK">(.*?)<\/tr>/s', $group, $remark);
        $this->assertNotEmpty($view);
        $this->assertNotEmpty($remark);
        $this->assertMatchesRegularExpression('/text-right">3<\/td>/', $view[1]);   // 3 kayıtta dolu
        $this->assertStringContainsString('SEA', $view[1]);
        $this->assertMatchesRegularExpression('/text-right">2<\/td>/', $remark[1]);
        $this->assertStringContainsString('data-gap-private', $remark[1]);
        $this->assertStringNotContainsString('Mehmet', $group);
        $this->assertStringNotContainsString('VIP karşılama', $group);
    }
}
