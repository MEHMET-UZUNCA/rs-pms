<?php

namespace Tests\Feature\Http;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Profiles\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\DomainTestCase;

/** Profil durumu Fidelio ACTIVE_STATUS ile aynıdır: ekranda adıyla görünür, başka alan düzenlenince değişmez. */
class ProfileStatusTest extends DomainTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin);
    }

    /** @return array<string, array{string, string, bool, string, string}> Fidelio değeri, durum, kutu işaretli mi, EN ad, TR ad */
    public static function statuses(): array
    {
        return ['aktif' => ['1', 'active', true, 'Active', 'Aktif'], 'pasif' => ['0', 'inactive', false, 'Inactive', 'Pasif'],
            'sonlandırılmış' => ['3', 'terminated', false, 'Terminated', 'Sonlandırılmış'], 'birleştirilmiş' => ['4', 'merged', false, 'Merged', 'Birleştirildi']];
    }

    #[DataProvider('statuses')]
    public function test_the_fidelio_status_is_shown_and_survives_an_edit(string $fidelio, string $status, bool $checked, string $en, string $tr): void
    {
        app(FidelioImporter::class)->importFrom('profiles', $this->property, [['PROFILE_ID' => '9001', 'NAME1' => 'DURUM', 'NAME2' => 'ORNEK', 'PROFILE_INTERNALCATEGORY' => '4',
            'ACTIVE_STATUS' => $fidelio, 'CREATIONDATE' => '2024-01-15 10:00:00']], 'test');
        $p = Profile::where('legacy_id', '9001')->firstOrFail();
        $this->assertSame($status, $p->status);

        foreach (['en' => $en, 'tr' => $tr] as $locale => $name) {
            auth()->user()->forceFill(['locale' => $locale])->save();
            app()->setLocale($locale);
            $this->assertSame($name, __('pms.prof.statuses.'.$status));
            $list = $this->get(route('profiles.index', ['name' => 'DURUM', 'inactive' => 1]))->assertOk()->getContent();
            $row = substr($list, (int) strpos($list, 'data-id="'.$p->id.'"'), 2500);
            $row = substr($row, 0, (int) strpos($row, '</tr>'));
            $status === 'active' ? $this->assertStringNotContainsString('is-inactive', $row) : $this->assertStringContainsString("<td>$name</td>", $row);
            $form = $this->get(route('profiles.edit', $p))->assertOk()->getContent();
            $this->assertSame($checked ? 1 : 0, preg_match('/id="active"[^>]*\schecked/', $form));
            in_array($status, ['terminated', 'merged'], true) ? $this->assertStringContainsString('data-profile-status="'.$status.'">'.$name.'<', $form) : $this->assertStringNotContainsString('data-profile-status', $form);
        }

        $save = fn (array $data) => $this->put(route('profiles.update', $p), $data + ['last_name' => 'DURUM', 'first_name' => 'YENI', 'blacklisted' => '0'])->assertSessionHasNoErrors();
        $save(['active' => $checked ? '1' : '0']);
        $this->assertSame([$status, 'YENI'], [$p->refresh()->status, $p->first_name], 'başka alan düzenlendi');
        $save(['active' => $checked ? '0' : '1']);
        $this->assertSame($checked ? 'inactive' : 'active', $p->refresh()->status, 'kutu bilerek değiştirildi');
        DB::table('pms_profiles')->where('id', $p->id)->update(['status' => $status]);
        $save(['active' => '0', 'blacklisted' => '1', 'blacklist_reason' => 'Neden']);
        $this->assertSame('blacklisted', $p->refresh()->status);
    }
}
