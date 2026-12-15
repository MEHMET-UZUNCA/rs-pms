<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * HATA-9: iki kullanıcı aynı kaydı aynı anda kaydedince ilkinin değişikliği sessizce kayboluyordu. İyimser kilit (Suite8 "record changed by
 * another user"): form açıldığındaki parmak izi farklıysa kaydedilmez, uyarıyla forma dönülür.
 */
class RecordLockTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function lockFrom(string $html): string
    {
        $this->assertMatchesRegularExpression('/name="_lock" value="([0-9a-f]{32})"/', $html);
        preg_match('/name="_lock" value="([0-9a-f]{32})"/', $html, $m);

        return $m[1];
    }

    public function test_reservation_card_rejects_stale_save_and_keeps_other_users_change(): void
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $payload = fn (array $extra) => array_merge([
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults, 'children' => $r->children,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => $r->guarantee_type ?? 'none',
        ], $extra);
        // İki kullanıcı kartı aynı anda açar
        $tokenA = $this->lockFrom($this->actingAs($this->user)->get("/rezervasyon/{$r->id}")->assertOk()->getContent());
        $tokenB = $this->lockFrom($this->actingAs($this->user)->get("/rezervasyon/{$r->id}")->getContent());
        $this->assertSame($tokenA, $tokenB);

        // B önce kaydeder (yetişkin 3)
        $this->put("/rezervasyon/{$r->id}", $payload(['adults' => 3, '_lock' => $tokenB]))->assertSessionHasNoErrors();
        $this->assertSame(3, (int) $r->fresh()->adults);

        // A eski formla kaydetmeye çalışır (yetişkin 1): reddedilir, B'nin değişikliği kalır
        $this->from("/rezervasyon/{$r->id}")->put("/rezervasyon/{$r->id}", $payload(['adults' => 1, '_lock' => $tokenA]))
            ->assertRedirect("/rezervasyon/{$r->id}")->assertSessionHasErrors(['_lock' => 'Record was changed by another user, reload.'])->assertSessionHasInput('adults', 1);
        $this->assertSame(3, (int) $r->fresh()->adults);

        // Yeniden yükleyip kaydeder: geçer
        $fresh = $this->lockFrom($this->get("/rezervasyon/{$r->id}")->getContent());
        $this->assertNotSame($tokenA, $fresh);
        $this->put("/rezervasyon/{$r->id}", $payload(['adults' => 1, '_lock' => $fresh]))->assertSessionHasNoErrors();
        $this->assertSame(1, (int) $r->fresh()->adults);

        // Alan gönderilmeyen istek (API, eski form) eskisi gibi
        $this->put("/rezervasyon/{$r->id}", $payload(['adults' => 2]))->assertSessionHasNoErrors();
    }

    public function test_profile_and_rate_code_forms_have_the_same_lock(): void
    {
        $p = Profile::where('property_id', $this->property)->where('last_name', 'Yılmaz')->firstOrFail();
        $token = $this->lockFrom($this->actingAs($this->user)->get("/profiller/{$p->id}/duzenle")->assertOk()->getContent());
        DB::table('pms_profiles')->where('id', $p->id)->update(['first_name' => 'Başkası']);
        $this->put("/profiller/{$p->id}", ['last_name' => 'Yılmaz', 'first_name' => 'Ben', '_lock' => $token])->assertSessionHasErrors('_lock');
        $this->assertSame('Başkası', $p->fresh()->first_name);

        $rate = DB::table('pms_rate_codes')->where('property_id', $this->property)->orderBy('id')->first();
        $html = $this->get("/ayarlar/fiyat-kodlari/{$rate->id}/duzenle")->assertOk()->getContent();
        $token = $this->lockFrom($html);
        DB::table('pms_rate_codes')->where('id', $rate->id)->update(['description' => 'Başka kullanıcı']);
        $this->put("/ayarlar/fiyat-kodlari/{$rate->id}", ['code' => $rate->code, 'description' => 'Ben', '_lock' => $token])->assertSessionHasErrors('_lock');
        $this->assertSame('Başka kullanıcı', DB::table('pms_rate_codes')->where('id', $rate->id)->value('description'));
    }
}
