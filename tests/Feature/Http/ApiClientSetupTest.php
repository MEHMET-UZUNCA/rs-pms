<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** H2-11: Ayarlar → Web API anahtarları (liste, yeni, ad / sınır, iptal); anahtar bir kez görünür, hiçbir yere yazılmaz. */
class ApiClientSetupTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = $this->user('ADMIN', 'admin');
    }

    private function user(string $name, string $role): User
    {
        $user = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    /** @return array{0: string, 1: object} anahtar ve satırı */
    private function create(array $data = []): array
    {
        $this->actingAs($this->user)->post('/settings/api-clients', $data + ['name' => 'Web sitesi', 'scopes' => ['web'], 'days' => 365])
            ->assertSessionHasNoErrors()->assertRedirect('/settings/api-clients');
        $sealed = session('api_token');
        $page = $this->get('/settings/api-clients')->assertOk()->assertSee('data-api-token', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame(1, preg_match('/value="(rspms_\w{40})"/', $page->getContent(), $m));
        $this->assertStringNotContainsString($m[1], $sealed);   // oturum tablosunda açık durmaz

        return [$m[1], DB::table('pms_api_clients')->where('token_hash', hash('sha256', $m[1]))->sole()];
    }

    private function apiStatus(string $token, string $uri = '/api/v1/room-types'): int
    {
        return $this->withHeader('Authorization', 'Bearer '.$token)->getJson($uri)->status();
    }

    public function test_key_is_shown_once_works_and_leaves_no_trace(): void
    {
        [$token, $row] = $this->create(['read_per_minute' => 200]);
        $this->assertSame(['web', 200, null, (int) $this->property], [$row->scopes, (int) $row->read_per_minute, $row->write_per_minute, (int) $row->property_id]);
        $this->assertSame(now()->addDays(365)->toDateString(), substr((string) $row->expires_at, 0, 10));
        $this->get('/settings/api-clients')->assertOk()->assertDontSee($token)->assertDontSee($row->token_hash)->assertDontSee('data-api-token', false);

        $this->assertNull($row->last_used_at);
        $this->assertSame(200, $this->apiStatus($token));
        $this->assertNotNull(DB::table('pms_api_clients')->where('id', $row->id)->value('last_used_at'));

        $log = DB::table('pms_audit_logs')->where('auditable_type', 'api_client')->where('auditable_id', $row->id)->sole();
        $this->assertSame(['created', $this->user->id], [$log->action, (int) $log->user_id]);
        foreach ([$token, $row->token_hash] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($log));
        }
    }

    public function test_name_and_limits_change_and_revoke_closes_the_key_for_good(): void
    {
        [$token, $row] = $this->create();
        $this->put("/settings/api-clients/{$row->id}", ['name' => 'Yeni ad', 'read_per_minute' => '2', 'write_per_minute' => ''])->assertSessionHasNoErrors();
        $this->put("/settings/api-clients/{$row->id}", ['name' => 'Yeni ad', 'read_per_minute' => '2', 'write_per_minute' => ''])->assertSessionHasNoErrors();   // değişmedi: iz yok
        $this->assertSame([200, 200, 429], [$this->apiStatus($token), $this->apiStatus($token), $this->apiStatus($token)]);   // sınır hemen geçerli
        $this->travel(2)->minutes();

        $this->post("/settings/api-clients/{$row->id}/revoke")->assertRedirect('/settings/api-clients');
        $this->post("/settings/api-clients/{$row->id}/revoke");
        $this->assertSame(401, $this->apiStatus($token));
        $this->get('/settings/api-clients')->assertSee('data-state="revoked"', false);   // satır silinmez
        $this->put("/settings/api-clients/{$row->id}", ['name' => 'Tekrar'])->assertNotFound();
        $this->assertSame(['created', 'updated', 'revoked'],
            DB::table('pms_audit_logs')->where('auditable_type', 'api_client')->orderBy('id')->pluck('action')->all());
        $this->assertSame(['read_per_minute' => 2, 'name' => 'Yeni ad'], array_reverse((array) json_decode(
            DB::table('pms_audit_logs')->where('auditable_type', 'api_client')->where('action', 'updated')->value('new_values'), true)));
    }

    public function test_validation_permission_and_other_property(): void
    {
        $this->actingAs($this->user);
        foreach ([['scopes' => ['admin']], ['scopes' => []], ['days' => 4000], ['days' => -1], ['name' => ''], ['read_per_minute' => 0]] as $bad) {
            $this->post('/settings/api-clients', $bad + ['name' => 'X', 'scopes' => ['web'], 'days' => 365])->assertSessionHasErrors();
        }
        $this->assertSame(0, DB::table('pms_api_clients')->count());

        Artisan::call('pms:api-client', ['name' => 'Gecit-9', '--scope' => 'rooms', '--days' => 0]);   // komutun açtığı anahtar da listede ve kayıtta
        $id = (int) DB::table('pms_api_clients')->value('id');
        $this->get('/settings/api-clients')->assertSee('Gecit-9');
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'api_client')->where('action', 'created')->count());

        $other = DB::table('pms_properties')->insertGetId(['code' => 'OTH'] + collect((array) DB::table('pms_properties')->where('id', $this->property)->first())->except('id')->all());
        DB::table('pms_api_clients')->where('id', $id)->update(['property_id' => $other]);
        $this->get('/settings/api-clients')->assertDontSee('Gecit-9');
        $this->post("/settings/api-clients/{$id}/revoke")->assertNotFound();

        $this->actingAs($this->user('RESEPSIYON', 'FOA'))->get('/settings/api-clients')->assertForbidden();
        $this->post('/settings/api-clients', ['name' => 'X', 'scopes' => ['web'], 'days' => 1])->assertForbidden();
    }
}
