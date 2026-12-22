<?php

namespace Tests\Feature\Api;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class WebApiTest extends DomainTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        Artisan::call('pms:api-client', ['name' => 'Web sitesi']);
        preg_match('/(rspms_\w+)/', Artisan::output(), $m);
        $this->token = $m[1];

        // 27IND online: 2027 tüm yıl YMF/YMT, 1 kişi 620, 2 kişi 640, CA2 100
        $rate = RateCode::where('code', '27IND')->firstOrFail();
        $rate->update(['is_public' => true, 'valid_from' => '2026-01-01', 'valid_to' => '2027-12-31', 'min_los' => 2]);
        $id = DB::table('pms_rate_amounts')->insertGetId(['rate_code_id' => $rate->id, 'date_from' => '2026-12-01', 'date_to' => '2027-12-31', 'weekdays' => 127,
            'price_1' => 620, 'price_2' => 640, 'child_band_2' => 100, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['YMF', 'YMT'] as $code) {
            DB::table('pms_rate_amount_room_types')->insert(['rate_amount_id' => $id, 'room_type_id' => DB::table('pms_room_types')->where('code', $code)->value('id')]);
        }
    }

    private function api(string $uri)
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/api/v1'.$uri);
    }

    public function test_requires_valid_key(): void
    {
        $this->getJson('/api/v1/room-types')->assertUnauthorized()->assertJson(['error' => 'unauthorized']);
        $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/v1/room-types')->assertUnauthorized();
        $this->assertNotNull(DB::table('pms_api_clients')->value('token_hash'));
        $this->assertStringNotContainsString($this->token, (string) DB::table('pms_api_clients')->value('token_hash'));   // anahtar açık saklanmaz

        Artisan::call('pms:api-client', ['--revoke' => DB::table('pms_api_clients')->value('id')]);
        $this->api('/room-types')->assertUnauthorized();
    }

    /** Güvenlik G-5: anahtar varsayılan 365 gün geçerli; süresi dolan anahtar 401 alır; --days=0 süresiz. */
    public function test_key_expires(): void
    {
        $expires = DB::table('pms_api_clients')->value('expires_at');
        $this->assertSame(now()->addDays(365)->toDateString(), substr((string) $expires, 0, 10));
        $this->api('/room-types')->assertOk();
        $this->travelTo(now()->addDays(366));
        $this->api('/room-types')->assertStatus(401);
        $this->travelBack();
        Artisan::call('pms:api-client', ['name' => 'Kanal', '--days' => 0]);
        $this->assertNull(DB::table('pms_api_clients')->where('name', 'Kanal')->value('expires_at'));
        $this->assertSame(1, Artisan::call('pms:api-client', ['name' => 'Kötü', '--days' => -5]));
    }

    public function test_room_types_and_online_rate_codes(): void
    {
        $this->api('/room-types')->assertOk()->assertJsonFragment(['code' => 'YMF'])->assertJsonPath('data.0.code', 'EMF');
        $codes = collect($this->api('/rate-codes')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame(['27IND'], $codes);   // yalnız Online / Web işaretli
    }

    public function test_availability_with_prices_like_pms(): void
    {
        $res = $this->api('/availability?arrival=2026-12-10&departure=2026-12-13&adults=1&children=9')->assertOk();
        $res->assertJsonPath('nights', 3)->assertJsonPath('children', [9]);
        $types = collect($res->json('data'));
        $this->assertEqualsCanonicalizing(['YMT', 'YMF'], $types->pluck('room_type')->all());   // fiyatı olan tipler
        $ymf = $types->firstWhere('room_type', 'YMF');
        $this->assertGreaterThan(0, $ymf['available']);
        $this->assertSame('27IND', $ymf['rates'][0]['rate_code']);
        $this->assertEquals(3 * 720, $ymf['rates'][0]['total']);                // 1 yetişkin 620 + CA2 100
        $this->assertCount(3, $ymf['rates'][0]['nightly']);

        $this->assertSame([], $this->api('/availability?arrival=2026-12-10&departure=2026-12-13&adults=2&children=9')->json('data'));   // 3 kişi 2 kişilik odaya sığmaz
        $this->api('/availability?arrival=2026-12-10&departure=2026-12-11&adults=2')->assertOk()->assertJsonPath('data', []);   // en az 2 gece
        $this->api('/availability?arrival=2026-11-01&departure=2026-11-03&adults=2')->assertStatus(422);
        $this->api('/availability?arrival=2026-12-10&departure=2026-12-09&adults=2')->assertStatus(422);
    }

    public function test_foreign_currency_rate_returns_base_currency_total(): void
    {
        app(ExchangeRateService::class)->fetch($this->property, file_get_contents(base_path('tests/Fixtures/tcmb-today.xml')));
        RateCode::where('code', '27IND')->update(['currency_code' => 'EUR']);
        $rate = $this->api('/availability?arrival=2026-12-10&departure=2026-12-12&adults=1&room_type=YMF')->assertOk()->json('data.0.rates.0');
        $this->assertSame('EUR', $rate['currency']);
        $this->assertEquals(1240, $rate['total']);
        $this->assertEqualsWithDelta(1240 * 55.3967, $rate['total_base_currency'], 0.05);
        $this->assertSame('TRY', $rate['base_currency']);
    }

    public function test_web_reservation_create_idempotent_status_and_cancel(): void
    {
        $post = fn (array $body) => $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/api/v1/reservations', $body);
        $body = ['external_reference' => 'W-1001', 'arrival' => '2027-03-10', 'departure' => '2027-03-13', 'adults' => 2, 'room_type' => 'YMF', 'rate_code' => '27IND',
            'guest' => ['last_name' => 'Weber', 'first_name' => 'Anna', 'email' => 'Anna@Example.com', 'phone' => '+49 151 000 000', 'nationality' => 'DE'], 'comments' => 'Sea view if possible', 'eta' => '18:30'];

        // Ayar yokken kapalı
        $post($body)->assertStatus(503);
        ReservationOptions::save($this->property, ['web_reservation_type' => 'GTD', 'web_market' => 'IND', 'web_source' => 'DIR'], null);

        $res = $post($body)->assertCreated()->json('data');
        $this->assertSame(['confirmed', 'YMF', '27IND', 3, 'W-1001', 'Weber, Anna'], [$res['status'], $res['room_type'], $res['rate_code'], $res['nights'], $res['external_reference'], $res['guest']]);
        $this->assertEqualsWithDelta(3 * 640, $res['total'], 0.01);   // fiyat PMS'te hesaplanır
        $r = Reservation::where('confirmation_number', $res['confirmation_number'])->firstOrFail();
        $this->assertSame(['WEB:W-1001', 'Sea view if possible', '18:30'], [$r->external_reference, $r->guest_comments, substr((string) $r->eta, 0, 5)]);
        $this->assertSame('anna@example.com', DB::table('pms_profile_communications')->where('profile_id', $r->profile_id)->where('type', 'email')->value('value_normalized'));

        // Aynı referans: aynı rezervasyon (tekrar oluşmaz); aynı e-posta: aynı profil
        $again = $post($body)->assertOk()->json();
        $this->assertTrue($again['duplicate']);
        $this->assertSame($res['confirmation_number'], $again['data']['confirmation_number']);
        $second = $post(array_merge($body, ['external_reference' => 'W-1002', 'arrival' => '2027-04-01', 'departure' => '2027-04-03']))->assertCreated()->json('data');
        $this->assertSame((int) $r->profile_id, (int) Reservation::where('confirmation_number', $second['confirmation_number'])->value('profile_id'));

        // Kurallar
        $post(array_merge($body, ['external_reference' => 'X1', 'room_type' => 'ESU']))->assertStatus(409);   // fiyatı yok
        $post(array_merge($body, ['external_reference' => 'X2', 'rate_code' => 'TA-HB']))->assertStatus(422);   // online değil
        // HATA-27: fiyat kodunun en az gece kuralı web müsaitliğindeki gibi uygulanır
        DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', '27IND')->update(['min_los' => 5]);
        $post(array_merge($body, ['external_reference' => 'X3']))->assertStatus(409)->assertJson(['error' => 'not_sellable']);
        DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', '27IND')->update(['min_los' => null]);
        $post(array_merge($body, ['external_reference' => 'X3', 'arrival' => '2026-11-01', 'departure' => '2026-11-03']))->assertStatus(422);
        $post(['external_reference' => 'X4'])->assertStatus(422);

        // Durum ve iptal (soyadla)
        $get = fn (string $no, string $last) => $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson("/api/v1/reservations/{$no}?last_name={$last}");
        $get($res['confirmation_number'], 'weber')->assertOk()->assertJsonPath('data.status', 'confirmed');
        $get($res['confirmation_number'], 'other')->assertNotFound();
        $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson("/api/v1/reservations/{$res['confirmation_number']}/cancel", ['last_name' => 'Weber'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNotNull($r->fresh()->cancellation_number);

        // Ön büroda Web görünümü
        $user = User::create(['username' => 'ON', 'name' => 'Ön', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->withoutVite();
        $this->actingAs($user)->get('/reservations?f=web')->assertOk()->assertSee('Weber, Anna');
    }

    public function test_web_cancel_posts_policy_penalty(): void
    {
        ReservationOptions::save($this->property, ['web_reservation_type' => 'GTD', 'web_market' => 'IND', 'web_source' => 'DIR'], null);
        $policy = DB::table('pms_cancellation_policies')->insertGetId(['property_id' => $this->property, 'code' => 'WEB1', 'name' => '1 gece', 'created_at' => now(), 'updated_at' => now()]);
        // Gelişten 200 gün önceye kadar ücretsiz değil: her iptalde ilk gece
        DB::table('pms_cancellation_policy_rules')->insert(['policy_id' => $policy, 'days_before_arrival' => 200, 'penalty_type' => 'nights', 'penalty_value' => 1, 'applies_to_no_show' => false]);
        DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', '27IND')->update(['cancellation_policy_id' => $policy]);
        // HATA-145: ceza kodu "vergi hariç" olsa da ceza gecenin vergi dahil tutarıdır (vergi ikinci kez eklenmez)
        app(\App\Domain\Reservations\Services\CancellationPenaltyService::class)->code($this->property)->update(['is_tax_inclusive' => false]);
        $cancel = fn (string $no) => $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson("/api/v1/reservations/{$no}/cancel", ['last_name' => 'Weber']);
        $book = fn (string $ref, string $from, string $to) => $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/api/v1/reservations', ['external_reference' => $ref,
            'arrival' => $from, 'departure' => $to, 'adults' => 2, 'room_type' => 'YMF', 'rate_code' => '27IND', 'guest' => ['last_name' => 'Weber', 'first_name' => 'Anna', 'email' => 'anna@example.com', 'phone' => '+49 151 000 000', 'nationality' => 'DE']])
            ->assertCreated()->json('data.confirmation_number');

        $no = $book('W-2001', '2027-03-10', '2027-03-13');
        $r = Reservation::where('confirmation_number', $no)->firstOrFail();
        $first = (float) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->value('amount');
        $json = $cancel($no)->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.penalty_currency', DB::table('pms_properties')->where('id', $this->property)->value('base_currency'))->json('data');
        $this->assertEquals($first, $json['penalty_amount']);
        $posting = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r->id)
            ->where('p.source', 'cancellation_penalty')->sole(['p.amount', 'p.note', 'f.window']);
        $this->assertSame([$first, 'via api', 1], [(float) $posting->amount, $posting->note, (int) $posting->window]);
        $audit = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'cancellation_penalty')->sole();
        $this->assertSame('api', json_decode($audit->new_values, true)['via']);
        // Tekrar iptal: 409 already_cancelled, ceza yeniden yazılmaz
        $cancel($no)->assertStatus(409)->assertJson(['error' => 'already_cancelled', 'cancellation_number' => $r->fresh()->cancellation_number]);
        $this->assertSame(1, DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r->id)
            ->where('p.source', 'cancellation_penalty')->count());

        // Politika kuralı geçerli değilse ceza 0 ve kayıt yok
        DB::table('pms_cancellation_policy_rules')->where('policy_id', $policy)->update(['days_before_arrival' => 1]);
        $no2 = $book('W-2002', '2027-04-01', '2027-04-03');
        $cancel($no2)->assertOk()->assertJsonPath('data.penalty_amount', 0)->assertJsonPath('data.penalty_currency', null);
        $r2 = Reservation::where('confirmation_number', $no2)->firstOrFail();
        $this->assertFalse(DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r2->id)->exists());

        // Vergi hariç ceza kodu: bildirilen tutar folyoya yazılan (vergili) tutardır
        DB::table('pms_cancellation_policy_rules')->where('policy_id', $policy)->update(['days_before_arrival' => 200]);
        DB::table('pms_transaction_codes')->where('id', app(CancellationPenaltyService::class)->code($this->property)->id)->update(['is_tax_inclusive' => false]);
        $no3 = $book('W-2003', '2027-05-01', '2027-05-03');
        $told = (float) $cancel($no3)->assertOk()->json('data.penalty_amount');
        $r3 = Reservation::where('confirmation_number', $no3)->firstOrFail();
        $posted = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $r3->id)->where('p.source', 'cancellation_penalty')->sole(['p.amount', 'p.tax_amount']);
        $this->assertGreaterThan(0.0, (float) $posted->tax_amount);
        $this->assertSame((float) $posted->amount, $told);
    }
}
