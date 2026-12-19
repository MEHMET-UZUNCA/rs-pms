<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Services\RateGuardrailService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19/3d: fiyat sınırı — tanım ekranı, en belirgin satır, elle fiyatta (kart, gece fiyatı) red, amir onayı + neden + denetim kaydı. */
class RateGuardrailTest extends DomainTestCase
{
    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function amounts(Reservation $r): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    public function test_guardrail_blocks_manual_rates_outside_limits_until_a_supervisor_approves(): void
    {
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $admin = $this->user('ADMIN', 'admin');
        $fom = $this->user('MUDUR', 'FOM');
        $fos = $this->user('SEF', 'FOS');   // gece fiyatı değiştirebilir, sınır onayı yok
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $base = DB::table('pms_properties')->where('id', $this->property)->value('base_currency');
        DB::table('pms_rate_codes')->where('id', $r->rate_code_id)->update(['currency_code' => $base]);

        // Tanım ekranı
        $this->actingAs($this->user('KATIP', 'FOA'))->get('/settings/rate-guardrails')->assertForbidden();
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['floor_price' => '', 'ceiling_price' => '', 'days' => range(0, 6)])->assertSessionHasErrors('floor_price');
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['floor_price' => '5.000', 'ceiling_price' => '1.000', 'days' => range(0, 6)])->assertSessionHasErrors('ceiling_price');
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['floor_price' => '1.000,00', 'ceiling_price' => '20.000', 'days' => range(0, 6), 'is_active' => 1])->assertSessionHas('status');
        $general = (int) DB::table('pms_rate_guardrails')->value('id');
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'rate_guardrail')->where('action', 'created')->count());
        $this->actingAs($admin)->get('/settings/rate-guardrails')->assertOk()->assertSee('1.000,00');

        // En belirgin satır: fiyat kodu + oda tipi, yalnız cumartesi, alt sınır 300
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['rate_code_id' => $r->rate_code_id, 'room_type_id' => $r->room_type_id, 'floor_price' => '300',
            'days' => [5], 'is_active' => 1])->assertSessionHas('status');
        $svc = app(RateGuardrailService::class);
        $this->assertNotSame($general, (int) $svc->rule($this->property, $r->room_type_id, $r->rate_code_id, CarbonImmutable::parse('2026-12-05'))->id);   // cumartesi
        $this->assertSame($general, (int) $svc->rule($this->property, $r->room_type_id, $r->rate_code_id, CarbonImmutable::parse('2026-12-04'))->id);
        $this->assertSame([], $svc->violations($this->property, $r->room_type_id, $r->rate_code_id, ['2026-12-05' => 500.0]));
        $this->assertCount(1, $svc->violations($this->property, $r->room_type_id, $r->rate_code_id, ['2026-12-04' => 500.0]));
        // genel satır yabancı para birimli fiyat koduna uygulanmaz
        $eur = $this->rateCode('EURX', ['currency_code' => 'EUR']);
        $this->assertNull($svc->rule($this->property, $r->room_type_id, $eur, CarbonImmutable::parse('2026-12-04')));

        // Gece bazlı fiyat değişikliği
        $url = "/reservations/{$r->id}/night-prices";
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'rate_override')->where('code', 'NEG')->value('id');
        $first = $r->nightRows()->orderBy('stay_date')->first()->stay_date->toDateString();
        $before = $this->amounts($r);
        $this->actingAs($fos)->post($url, ['prices' => [$first => '500'], 'reason_code_id' => $reason, 'guardrail_override' => 1, 'guardrail_reason' => 'deneme'])
            ->assertSessionHas('guardrail', 'nights')->assertSessionHas('error');
        $this->assertSame($before, $this->amounts($r));
        $this->actingAs($fos)->get("/reservations/{$r->id}")->assertSee('data-guardrail-blocked', false);
        $this->actingAs($fom)->post($url, ['prices' => [$first => '500'], 'reason_code_id' => $reason])->assertSessionHas('guardrail', 'nights');
        $this->actingAs($fom)->get("/reservations/{$r->id}")->assertSee('data-guardrail-override="nights"', false);
        $this->actingAs($fom)->post($url, ['prices' => [$first => '500'], 'reason_code_id' => $reason, 'guardrail_override' => 1])->assertSessionHasErrors('guardrail_reason');
        $this->assertSame($before, $this->amounts($r));
        $this->actingAs($fom)->post($url, ['prices' => [$first => '500'], 'reason_code_id' => $reason, 'guardrail_override' => 1, 'guardrail_reason' => 'Müdür onayı'])
            ->assertSessionHas('status');
        $this->assertSame(500.0, $this->amounts($r)[0]);
        $log = DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'rate_guardrail_override')->first();
        $this->assertSame('Müdür onayı', $log->note);
        $this->assertSame(500.0, (float) json_decode($log->new_values, true)['nights'][$first]['amount']);

        // Kart: elle fiyat
        $r = $r->fresh();
        $put = fn (array $extra) => $this->put("/reservations/{$r->id}", [
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults, 'children' => $r->children,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none',
            'manual_reason_code_id' => $this->rateReason(),
        ] + $extra);
        $before = $this->amounts($r);
        $this->actingAs($fom);
        $put(['manual_amount' => '25000'])->assertSessionHas('guardrail', 'card')->assertSessionHasErrors('reservation');
        $this->assertSame($before, $this->amounts($r));
        $put(['manual_amount' => '2500'])->assertSessionHasNoErrors();   // sınır içinde
        $put(['manual_amount' => '25000', 'guardrail_override' => 1, 'guardrail_reason' => 'Etkinlik'])->assertSessionHasNoErrors();
        $this->assertSame(25000.0, $this->amounts($r)[0]);
        $this->assertSame(2, DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'rate_guardrail_override')->count());

        // Pasif satır uygulanmaz; silme denetim kaydına yazılır
        $this->actingAs($admin)->put("/settings/rate-guardrails/{$general}", ['floor_price' => '1000', 'days' => range(0, 6)])->assertSessionHas('status');   // is_active yok → pasif
        $this->assertSame([], $svc->violations($this->property, $r->room_type_id, $r->rate_code_id, ['2026-12-04' => 50000.0]));
        $this->actingAs($admin)->delete("/settings/rate-guardrails/{$general}")->assertSessionHas('status');
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'rate_guardrail')->where('action', 'deleted')->count());
    }

    /** HATA-138: yalnız üst sınır kaydedilir (alt sınır boşken gte çalışmaz); ikisi doluysa üst < alt yine reddedilir. Aynı kural tarih çiftlerinde. */
    public function test_ceiling_only_guardrail_and_open_start_date_pairs_save(): void
    {
        $this->withoutVite();
        $admin = $this->user('ADMIN', 'admin');
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['floor_price' => '', 'ceiling_price' => '5.000', 'days' => range(0, 6), 'is_active' => 1])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $row = DB::table('pms_rate_guardrails')->first();
        $this->assertNull($row->floor_price);
        $this->assertSame(5000.0, (float) $row->ceiling_price);
        $this->actingAs($admin)->post('/settings/rate-guardrails', ['floor_price' => '5.000', 'ceiling_price' => '1.000', 'days' => range(0, 6)])->assertSessionHasErrors('ceiling_price');
        $this->assertSame(1, DB::table('pms_rate_guardrails')->count());

        // Promosyon: yalnız bitiş tarihi kaydedilir, bitiş < başlangıç reddedilir
        $this->actingAs($admin)->post('/settings/promotions', ['code' => 'END', 'name' => 'Bitiş', 'rule_type' => 'percent', 'value' => '10',
            'stay_to' => '2026-12-31', 'booking_to' => '2026-12-20', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/settings/promotions', ['code' => 'BAD', 'name' => 'Ters', 'rule_type' => 'percent', 'value' => '10',
            'stay_from' => '2026-12-31', 'stay_to' => '2026-12-01', 'is_active' => 1])->assertSessionHasErrors('stay_to');
    }
}
