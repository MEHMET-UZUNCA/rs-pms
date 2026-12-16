<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Paket B profil ekleri: HATA-60, HATA-61, EKSIK-62, HATA-63, SORU-12, SORU-15, SORU-16. */
class ProfileExtrasPackageBTest extends DomainTestCase
{
    private User $user;

    private Profile $guest;

    private Profile $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->makeUser('admin');
        $this->guest = Profile::where('property_id', $this->property)->where('display_name', 'Yılmaz, Ahmet')->firstOrFail();
        $this->company = Profile::where('property_id', $this->property)->where('display_name', 'Örnek Holding A.Ş.')->firstOrFail();
    }

    private function makeUser(string $role): User
    {
        $user = User::create(['username' => 'U'.$role, 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function ext(Profile $p, string $kind): string
    {
        return "/profiles/{$p->id}/extras/{$kind}";
    }

    private function type(): int
    {
        return (int) (DB::table('pms_membership_types')->where('property_id', $this->property)->value('id')
            ?? DB::table('pms_membership_types')->insertGetId(['property_id' => $this->property, 'code' => 'LOY', 'name' => 'Loyalty', 'role' => 'loyalty']));
    }

    /** HATA-63: numara normalleşir, tipte tekil (diğer profil adıyla hata); süre iş gününe göre kırmızı */
    public function test_membership_numbers_are_normalized_unique_and_expiry_follows_business_date(): void
    {
        $as = $this->actingAs($this->user);
        $type = $this->type();
        $as->post($this->ext($this->guest, 'membership'), ['membership_type_id' => $type, 'number' => ' tk 123 456 '])->assertSessionHas('status');
        $this->assertSame('TK123456', DB::table('pms_profile_memberships')->where('profile_id', $this->guest->id)->value('number'));
        $as->post($this->ext($this->guest, 'membership'), ['membership_type_id' => $type, 'number' => 'TK123456'])->assertSessionHas('error', __('pms.pext.err_duplicate'));
        $other = Profile::where('property_id', $this->property)->where('type', 'individual')->where('id', '!=', $this->guest->id)->firstOrFail();
        $as->post($this->ext($other, 'membership'), ['membership_type_id' => $type, 'number' => 'tk123456'])
            ->assertSessionHas('error', __('pms.pext.err_membership_taken', ['number' => 'TK123456', 'profile' => $this->guest->display_name.' (#'.$this->guest->id.')']));

        // İş günü takvimin önünde/gerisinde olabilir: süre iş gününe göre
        $bd = \Illuminate\Support\Carbon::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        DB::table('pms_profile_memberships')->where('profile_id', $this->guest->id)->update(['valid_until' => $bd->copy()->subDay()->toDateString()]);
        $as->get("/profiles/{$this->guest->id}/edit?sekme=membership")->assertSee('title="'.__('pms.pext.expired').'"', false);
        DB::table('pms_profile_memberships')->where('profile_id', $this->guest->id)->update(['valid_until' => $bd->toDateString()]);
        $as->get("/profiles/{$this->guest->id}/edit?sekme=membership")->assertDontSee('title="'.__('pms.pext.expired').'"', false);
    }

    /** HATA-60: birleştirmede tercih / üyelik yinelenmez; kalan profilin çakışan anlaşmalı fiyatı korunur, düşeninki denetime yazılır */
    public function test_merge_does_not_duplicate_preferences_memberships_or_negotiated_rates(): void
    {
        $as = $this->actingAs($this->user);
        $dup = Profile::create(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Örnek Holding', 'display_name' => 'Örnek Holding']);
        $special = (int) DB::table('pms_special_requests')->where('property_id', $this->property)->value('id');
        $type = $this->type();
        $bar = $this->id('pms_rate_codes', 'BAR');
        foreach ([$this->company, $dup] as $i => $p) {
            $as->post($this->ext($p, 'preference'), ['special_request_id' => $special, 'note' => 'not '.$i])->assertSessionHas('status');
            $as->post($this->ext($p, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => $i ? '01.06.2026' : '01.01.2026', 'valid_to' => '31.12.2026'])->assertSessionHas('status');
        }
        $as->post($this->ext($dup, 'membership'), ['membership_type_id' => $type, 'number' => 'C-77'])->assertSessionHas('status');
        $as->post($this->ext($dup, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2027', 'valid_to' => ''])->assertSessionHas('status');
        $dropped = DB::table('pms_profile_negotiated_rates')->where('profile_id', $dup->id)->where('valid_from', '2026-06-01')->value('id');

        app(ProfileMergeService::class)->merge($this->company, $dup, $this->user->id);

        $this->assertSame(1, DB::table('pms_profile_preferences')->where('profile_id', $this->company->id)->where('special_request_id', $special)->count());
        $this->assertSame('not 0', DB::table('pms_profile_preferences')->where('profile_id', $this->company->id)->value('note'));
        $this->assertSame(['C-77'], DB::table('pms_profile_memberships')->where('profile_id', $this->company->id)->pluck('number')->all());
        $ranges = DB::table('pms_profile_negotiated_rates')->where('profile_id', $this->company->id)->orderBy('valid_from')->get(['valid_from', 'valid_to'])
            ->map(fn ($r) => substr((string) $r->valid_from, 0, 10).'/'.substr((string) $r->valid_to, 0, 10))->all();
        $this->assertSame(['2026-01-01/2026-12-31', '2027-01-01/'], $ranges);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $this->company->id)
            ->where('action', 'negotiated_rate_removed')->where('old_values', 'like', '%"id":'.$dropped.'%')->exists());
        // Veritabanı da yinelemeyi reddeder
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('pms_profile_preferences')->insert(['profile_id' => $this->company->id, 'special_request_id' => $special, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** HATA-61 + SORU-12: kart için JSON uç: profiller + geliş tarihine göre, sıraya göre */
    public function test_negotiated_endpoint_follows_arrival_and_sort(): void
    {
        $as = $this->actingAs($this->user);
        $bar = $this->id('pms_rate_codes', 'BAR');
        $other = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('id', '!=', $bar)->whereNull('deleted_at')->value('id');
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $bar, 'valid_from' => '01.01.2030', 'valid_to' => '31.12.2030', 'sort' => 5])->assertSessionHas('status');
        $as->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $other, 'valid_from' => '01.06.2030', 'valid_to' => '30.06.2030', 'sort' => 1])->assertSessionHas('status');
        $url = fn (string $arrival) => '/reservations/negotiated-rates?'.http_build_query(['profiles' => [$this->company->id, $this->guest->id], 'arrival' => $arrival]);

        $as->getJson($url('15.06.2030'))->assertOk()->assertExactJson([(string) $this->company->id => [$other, $bar]]);
        $as->getJson($url('2030-03-01'))->assertOk()->assertExactJson([(string) $this->company->id => [$bar]]);
        $as->getJson($url('01.01.2031'))->assertOk()->assertExactJson([]);
        // Sıra değişince öneri sırası değişir
        $id = (int) DB::table('pms_profile_negotiated_rates')->where('profile_id', $this->company->id)->where('rate_code_id', $other)->value('id');
        $as->post($this->ext($this->company, 'negotiated_sort'), ['id' => $id, 'sort' => 9])->assertSessionHas('status');
        $as->getJson($url('15.06.2030'))->assertExactJson([(string) $this->company->id => [$bar, $other]]);
        // Kart: uç adresi ve yeni kartın misafir alanı
        $as->get('/reservations/new')->assertOk()->assertSee('data-negotiated-url="'.route('reservations.negotiated').'"', false)->assertSee('data-profile-id', false);
    }

    /** EKSIK-62: fiyat kodu formunda "Yalnız anlaşmalı" */
    public function test_rate_code_form_sets_negotiated_only(): void
    {
        $bar = $this->id('pms_rate_codes', 'BAR');
        $html = $this->actingAs($this->user)->get("/settings/rate-codes/{$bar}/edit")->assertOk()->assertSee('name="is_negotiated"', false)->getContent();
        $this->assertStringContainsString('Negotiated only', $html);
    }

    /** SORU-16: anlaşmalı fiyat ayrı yetki; profiles.edit olan roller varsayılan olarak alır */
    public function test_negotiated_rates_permission_defaults_to_profile_editors(): void
    {
        $editors = DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->where('p.code', 'profiles.edit')->pluck('rp.role_id')->sort()->values()->all();
        $granted = DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->where('p.code', 'profiles.negotiated_rates')->pluck('rp.role_id')->sort()->values()->all();
        $this->assertNotEmpty($editors);
        $this->assertSame($editors, array_values(array_intersect($granted, $editors)));

        $fom = $this->makeUser('FOM');
        DB::table('pms_role_permissions')->where('role_id', DB::table('pms_roles')->where('code', 'FOM')->value('id'))
            ->where('permission_id', DB::table('pms_permissions')->where('code', 'profiles.negotiated_rates')->value('id'))->delete();
        $this->actingAs($fom)->post($this->ext($this->company, 'negotiated'), ['rate_code_id' => $this->id('pms_rate_codes', 'BAR')])->assertForbidden();
        $this->actingAs($fom)->get("/profiles/{$this->company->id}/edit?sekme=negotiated")->assertOk()->assertSee(__('pms.pext.negotiated_no_permission'));
    }

    /** SORU-15: sekme kısayolları Alt+1..n */
    public function test_tab_shortcuts_use_alt(): void
    {
        $as = $this->actingAs($this->user);
        $as->get("/profiles/{$this->company->id}/edit")->assertSee('data-hotkey="alt+2"', false)->assertDontSee('data-hotkey="ctrl+2"', false);
        $as->get('/reservations/new')->assertSee('data-hotkey="alt+5"', false)->assertSee('Alt+9')->assertDontSee('data-hotkey="ctrl+1"', false);
    }

    /** SORU-12: CSV aktarımı (Geçiş Merkezi) — yeniden yüklenebilir */
    public function test_negotiated_rates_csv_import(): void
    {
        $this->company->update(['legacy_id' => '5001']);
        $as = $this->actingAs($this->user);
        $csv = "PROFILE_ID;RATECODE;BEGIN;END;ORDER\n5001;bar;2026-01-01;31.12.2026;2\n9999;BAR;;;1\n5001;NOPE;;;1\n5001;BAR;01.06.2026;;1\n5001;BAR;2027-13-01;;1\n";
        $file = function () use (&$csv) {
            return UploadedFile::fake()->createWithContent('neg.csv', $csv);
        };
        $as->post('/settings/migration-center/negotiated-rates', ['file' => $file()])
            ->assertSessionHas('status', __('pms.migration.neg_done', ['imported' => 1, 'updated' => 0, 'skipped' => 4]))->assertSessionHas('error');
        $row = DB::table('pms_profile_negotiated_rates')->where('profile_id', $this->company->id)->first();
        $this->assertSame(['2026-01-01', '2026-12-31', 2], [substr((string) $row->valid_from, 0, 10), substr((string) $row->valid_to, 0, 10), (int) $row->sort]);
        // Yeniden yükleme: kopya yok; sıra değişirse güncellenir
        $csv = "5001,BAR,2026-01-01,2026-12-31,7\n";
        $as->post('/settings/migration-center/negotiated-rates', ['file' => $file()])->assertSessionHas('status', __('pms.migration.neg_done', ['imported' => 0, 'updated' => 1, 'skipped' => 0]));
        $this->assertSame([1, 7], [DB::table('pms_profile_negotiated_rates')->where('profile_id', $this->company->id)->count(), (int) DB::table('pms_profile_negotiated_rates')->where('profile_id', $this->company->id)->value('sort')]);
        $as->get('/settings/migration-center')->assertSee('data-migration-negotiated', false);
    }
}
