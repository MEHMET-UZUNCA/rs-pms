<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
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
            self::row('3', ['NATION' => 'ZZ', 'COUNTRY' => 'ZZ']),
        ];
        $this->import($rows);
        $expected = ['*|seen' => 3, 'BIRTHDATE|unparseable' => 1, 'EMAIL|multi_value' => 1, 'HOBBY|unmapped' => 2, 'NAME1|truncated' => 1, 'countries|unknown_code' => 1];
        $this->assertSame($expected, $this->gaps());   // açıklama kolonu (NATION_LONGDESC) sayılmaz
        $hobby = DB::table('pms_legacy_field_gaps')->where('column_name', 'HOBBY')->first();
        $this->assertSame([5, ['Golf', 'Dalış']], [(int) $hobby->max_length, json_decode($hobby->examples, true)]);
        $this->assertSame(['HOBBY' => 'Golf', 'EMAIL' => 'a@x.test; b@x.test'],
            json_decode(DB::table('pms_legacy_extras')->where('legacy_id', '1')->value('data'), true));
        $this->assertSame(120, mb_strlen(json_decode(DB::table('pms_legacy_extras')->where('legacy_id', '2')->value('data'), true)['NAME1']));   // ham değer tam

        // Yeniden aktarım çift saymaz; değer düzelince sayaç düşer, ham kayıt silinir
        $this->import($rows);
        $this->assertSame($expected, $this->gaps());
        $rows[0] = self::row('1');
        $this->import($rows);
        $this->assertSame(1, $this->gaps()['HOBBY|unmapped']);
        $this->assertSame(0, $this->gaps()['EMAIL|multi_value']);
        $this->assertFalse(DB::table('pms_legacy_extras')->where('legacy_id', '1')->exists());

        // Fidelio'da kolon eklenir / kalkar: şema uyarısı
        $this->app->forgetInstance(FidelioImporter::class);
        $changed = self::row('4', ['NEWCOL' => 'x']);
        unset($changed['HOBBY']);
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [$changed], 'test');
        $this->assertSame([1, 1], [$this->gaps()['NEWCOL|schema_added'], $this->gaps()['HOBBY|schema_removed']]);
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
}
