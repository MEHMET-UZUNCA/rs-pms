<?php

namespace Tests\Feature\Api;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Parti 7: oda otomasyonu / KNX için MUR / DND API'si (docs/11-web-api.md §11.6) — kapsamlı anahtar, idempotent, kaynak "api". */
class RoomServiceFlagApiTest extends DomainTestCase
{
    private string $rooms;

    private string $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->rooms = $this->key('KNX gateway', 'rooms');
        $this->web = $this->key('Web sitesi', null);
    }

    private function key(string $name, ?string $scope): string
    {
        Artisan::call('pms:api-client', array_filter(['name' => $name, '--scope' => $scope]));
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);

        return $m[1];
    }

    private function flag(string $room, array $body, ?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->rooms))->postJson('/api/v1/rooms/'.$room.'/service-flags', $body);
    }

    public function test_sets_and_clears_flags_idempotently_with_api_source(): void
    {
        $this->flag('1102', ['flag' => 'MUR', 'state' => 'on'])->assertOk()
            ->assertJson(['data' => ['room' => '1102', 'flag' => 'MUR', 'source' => 'api', 'source_name' => 'KNX gateway'], 'changed' => true]);
        $this->flag('1102', ['flag' => 'mur', 'state' => 'on'])->assertOk()->assertJson(['changed' => false]);   // tekrar
        $this->flag('1102', ['flag' => 'DND', 'state' => 'on'])->assertOk()->assertJson(['data' => ['flag' => 'DND'], 'changed' => true]);   // DND, MUR'u kapatır
        $this->flag('1102', ['flag' => 'MUR', 'state' => 'off'])->assertOk()->assertJson(['data' => ['flag' => 'DND'], 'changed' => false]);   // MUR zaten kapalı

        $this->withHeader('Authorization', 'Bearer '.$this->rooms)->getJson('/api/v1/rooms/service-flags')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.room', '1102')->assertJsonPath('data.0.flag', 'DND');
        $this->flag('1102', ['flag' => 'DND', 'state' => 'off'])->assertOk()->assertJson(['data' => ['flag' => null], 'changed' => true]);
        $this->withHeader('Authorization', 'Bearer '.$this->rooms)->getJson('/api/v1/rooms/service-flags')->assertOk()->assertJsonCount(0, 'data');

        $room = DB::table('pms_rooms')->where('number', '1102')->value('id');
        $logs = DB::table('pms_room_service_flag_logs')->where('room_id', $room)->orderBy('id')->get();
        $this->assertSame(['mur:on', 'mur:off', 'dnd:on', 'dnd:off'], $logs->map(fn ($l) => $l->flag.':'.$l->state)->all());
        $this->assertSame(['api'], $logs->pluck('source')->unique()->values()->all());
        $this->assertSame('KNX gateway', $logs->first()->source_name);
        $this->assertNotNull($logs->first()->api_client_id);
        $audit = DB::table('pms_audit_logs')->where('auditable_type', 'room')->where('auditable_id', $room)->where('action', 'service_flag')->first();
        $this->assertSame('api', $audit->source);
        $this->assertStringContainsString('KNX gateway', $audit->note);
    }

    public function test_validation_unknown_room_and_scopes(): void
    {
        $this->flag('1102', ['flag' => 'XYZ', 'state' => 'on'])->assertUnprocessable()->assertJsonValidationErrors('flag');
        // QA (f): bütün API hataları tek biçimde {error, message[, errors]}
        $this->flag('1102', ['flag' => 'XYZ', 'state' => 'on'])->assertJsonStructure(['error', 'message', 'errors' => ['flag']])->assertJson(['error' => 'validation']);
        $this->withHeader('Authorization', 'Bearer '.$this->rooms)->getJson('/api/v1/no-such-endpoint')->assertNotFound()
            ->assertJsonStructure(['error', 'message'])->assertJson(['error' => 'not_found']);
        $this->withHeader('Authorization', 'Bearer '.$this->rooms)->getJson('/api/v1/rooms/1102/service-flags')->assertStatus(405)->assertJson(['error' => 'method_not_allowed']);
        $this->flag('1102', ['flag' => 'MUR', 'state' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('state');
        $this->flag('9999', ['flag' => 'MUR', 'state' => 'on'])->assertNotFound()->assertJson(['error' => 'not_found']);
        $this->flushHeaders()->postJson('/api/v1/rooms/1102/service-flags', ['flag' => 'MUR', 'state' => 'on'])->assertUnauthorized();

        // Web sitesi anahtarı oda işaretine, oda otomasyonu anahtarı rezervasyona / fiyata erişemez
        $this->flag('1102', ['flag' => 'MUR', 'state' => 'on'], $this->web)->assertForbidden()->assertJson(['error' => 'forbidden']);
        $this->withHeader('Authorization', 'Bearer '.$this->rooms)->getJson('/api/v1/room-types')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$this->web)->getJson('/api/v1/room-types')->assertOk();
        $this->assertSame('web', DB::table('pms_api_clients')->where('name', 'Web sitesi')->value('scopes'));
        DB::table('pms_api_clients')->where('name', 'Web sitesi')->update(['scopes' => null]);   // kapsamdan önce açılmış anahtar = web
        $this->withHeader('Authorization', 'Bearer '.$this->web)->getJson('/api/v1/room-types')->assertOk();
        $this->assertSame('rooms', DB::table('pms_api_clients')->where('name', 'KNX gateway')->value('scopes'));
        $this->assertSame(1, Artisan::call('pms:api-client', ['name' => 'X', '--scope' => 'admin']));   // bilinmeyen kapsam
    }

    /** QA low (1): bozuk JSON gövde alan hatası (422) değil 400 invalid_json alır; geçerli JSON ve GET etkilenmez. */
    public function test_malformed_json_body_gets_400_invalid_json(): void
    {
        $raw = fn (string $method, string $uri, string $body, string $token, string $type = 'application/json') => $this->call($method, $uri, [], [], [],
            ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], $body);

        $raw('POST', '/api/v1/rooms/1102/service-flags', '{"flag": "MUR", "state": ', $this->rooms)->assertStatus(400)
            ->assertExactJson(['error' => 'invalid_json', 'message' => 'Request body is not valid JSON: Syntax error']);
        $raw('POST', '/api/v1/rooms/1102/service-flags', '"MUR"', $this->rooms)->assertStatus(400)->assertJson(['error' => 'invalid_json']);   // nesne değil
        $raw('POST', '/api/v1/reservations', "{'arrival': '2027-03-10'}", $this->web)->assertStatus(400)->assertJson(['error' => 'invalid_json']);
        $this->assertNull(DB::table('pms_rooms')->where('number', '1102')->value('service_flag'));

        // geçerli gövde ve JSON olmayan içerik türü eskisi gibi
        $raw('POST', '/api/v1/rooms/1102/service-flags', '{"flag": "MUR", "state": "on"}', $this->rooms)->assertOk();
        $raw('POST', '/api/v1/rooms/1102/service-flags', '{}', $this->rooms)->assertUnprocessable()->assertJson(['error' => 'validation']);
        $raw('GET', '/api/v1/rooms/service-flags', '{bozuk', $this->rooms)->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->rooms, 'Accept' => 'application/json'])->post('/api/v1/rooms/1102/service-flags', ['flag' => 'MUR', 'state' => 'off'])->assertOk();   // form gövdesi
    }
}
