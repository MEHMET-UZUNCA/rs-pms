<?php

namespace Tests\Feature\Http;

use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\OccupancyRateService;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Parti 6: doluluğa göre fiyat (Suite8 occupancy based rates) — eşik, öncelik (en yüksek eşik, oda tipine özel), tutar / yüzde / fiyat
 * koduna geçiş, fiyat sınırı, ayar (Varsayılan (Suite8): rezervasyonda sabit), tanım ekranı, fiyat sorgulama ve hızlı rezervasyon işareti.
 */
class OccupancyRateTest extends DomainTestCase
{
    private int $type;

    private int $bar;

    private int $high;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->type = $this->roomType('OCC', 4);
        $this->bar = $this->rateCode('OBAR');
        $this->high = $this->rateCode('OHIGH');
        foreach ([$this->bar => 1000, $this->high => 1500] as $rate => $price) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $this->type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_2' => $price]);
        }
    }

    private function book(string $arrival, string $departure): int
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Doluluk, Misafir', 'nationality_code' => 'TR']);

        return app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'rate_code_id' => $this->bar, 'arrival_date' => $arrival,
            'departure_date' => $departure, 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ])->id;
    }

    private function rule(array $row): int
    {
        return DB::table('pms_occupancy_rate_rules')->insertGetId($row + ['property_id' => $this->property, 'rate_code_id' => $this->bar, 'basis' => 'room_type',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function price(string $date): array
    {
        $q = (new RateCalculator)->quote(RateCode::findOrFail($this->bar), $this->type, CarbonImmutable::parse($date), 2);

        return [$q->amount, $q->occupancyRuleId];
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    public function test_rules_follow_occupancy_priority_guardrail_and_setting_and_stay_fixed_on_the_reservation(): void
    {
        $res = $this->book('2026-12-05', '2026-12-06');   // 4 odanın 1'i dolu: oda tipi doluluğu %25
        $svc = app(OccupancyRateService::class);
        $this->assertSame(25.0, $svc->occupancy($this->property, CarbonImmutable::parse('2026-12-05'), $this->type));
        $this->assertGreaterThan(0.0, $svc->occupancy($this->property, CarbonImmutable::parse('2026-12-05')));
        $this->assertSame(0.0, $svc->occupancy($this->property, CarbonImmutable::parse('2026-12-06'), $this->type));
        $this->assertSame([1000.0, null], $this->price('2026-12-05'));   // kural yok

        // Otel doluluğu > 0 → %10
        $house = $this->rule(['basis' => 'house', 'occupancy_from_pct' => 0.01, 'action' => 'percent', 'value' => 10]);
        $this->assertSame([1100.0, $house], $this->price('2026-12-05'));
        $this->assertSame([1000.0, null], $this->price('2026-12-06'));   // boş gece

        // En yüksek eşik geçerli: oda tipi %25 → +200
        $amount = $this->rule(['occupancy_from_pct' => 25, 'action' => 'amount', 'value' => 200]);
        $this->assertSame([1200.0, $amount], $this->price('2026-12-05'));
        // Eşik tutmazsa (%50) uygulanmaz
        $this->rule(['occupancy_from_pct' => 50, 'action' => 'amount', 'value' => 900]);
        $this->assertSame([1200.0, $amount], $this->price('2026-12-05'));

        // Aynı eşikte oda tipine özel kural önce: fiyat seviyesine (OHIGH) geçiş
        $level = $this->rule(['room_type_id' => $this->type, 'occupancy_from_pct' => 25, 'action' => 'rate_code', 'target_rate_code_id' => $this->high]);
        $this->assertSame([1500.0, $level], $this->price('2026-12-05'));

        // Fiyat sınırı: üst sınır 1.300 → kural fiyatı sınırı aşamaz
        DB::table('pms_rate_guardrails')->insert(['property_id' => $this->property, 'rate_code_id' => $this->bar, 'ceiling_price' => 1300, 'weekdays' => 127, 'is_active' => true]);
        $this->assertSame([1300.0, $level], $this->price('2026-12-05'));

        // Varsayılan (Suite8): rezervasyon yapıldığı andaki fiyat gecede sabit kalır
        $this->assertSame(1000.0, (float) DB::table('pms_reservation_nights')->where('reservation_id', $res)->value('amount'));
        // Yeni rezervasyon kuralla fiyatlanır
        $next = $this->book('2026-12-05', '2026-12-06');
        $this->assertSame(1300.0, (float) DB::table('pms_reservation_nights')->where('reservation_id', $next)->value('amount'));

        // Ayar kapalı → kurallar uygulanmaz
        GlobalSettings::save($this->property, 'rates', ['occupancy_rate_mode' => 'off'], null);
        $this->assertSame([1000.0, null], $this->price('2026-12-05'));
    }

    public function test_setup_screen_validates_saves_audits_and_marks_rate_query_and_quick_reservation(): void
    {
        $fom = $this->user('MUDUR', 'FOM');
        $this->actingAs($this->user('KATIP', 'FOA'))->get('/settings/occupancy-rates')->assertForbidden();
        $this->actingAs($fom)->get('/settings/occupancy-rates')->assertOk()->assertSee('data-catalog="occupancy-rates"', false);

        $base = ['rate_code_id' => $this->bar, 'basis' => 'room_type', 'occupancy_from_pct' => '20', 'is_active' => 1];
        $this->actingAs($fom)->post('/settings/occupancy-rates', $base + ['action' => 'percent', 'value' => ''])->assertSessionHasErrors(['value' => __('pms.occrate.err_value')]);
        $this->actingAs($fom)->post('/settings/occupancy-rates', $base + ['action' => 'rate_code'])->assertSessionHasErrors(['target_rate_code_id' => __('pms.occrate.err_target')]);
        $eur = $this->rateCode('OEUR', ['currency_code' => 'EUR']);
        $this->actingAs($fom)->post('/settings/occupancy-rates', $base + ['action' => 'rate_code', 'target_rate_code_id' => $eur])->assertSessionHasErrors('target_rate_code_id');
        $this->actingAs($fom)->post('/settings/occupancy-rates', ['occupancy_from_pct' => '120'] + $base + ['action' => 'percent', 'value' => '5'])->assertSessionHasErrors('occupancy_from_pct');
        $this->assertSame(0, DB::table('pms_occupancy_rate_rules')->count());

        $this->actingAs($fom)->post('/settings/occupancy-rates', $base + ['action' => 'percent', 'value' => '12,50'])->assertSessionHas('status', __('pms.occrate.saved'));
        $rule = DB::table('pms_occupancy_rate_rules')->sole();
        $this->assertSame([12.5, 20.0, 'percent', null], [(float) $rule->value, (float) $rule->occupancy_from_pct, $rule->action, $rule->target_rate_code_id]);
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'occupancy_rate_rule')->where('action', 'created')->count());
        $this->actingAs($fom)->put('/settings/occupancy-rates/'.$rule->id, $base + ['action' => 'rate_code', 'target_rate_code_id' => $this->high, 'value' => '9'])->assertSessionHas('status');
        $rule = DB::table('pms_occupancy_rate_rules')->sole();
        $this->assertSame(['rate_code', (int) $this->high, null], [$rule->action, (int) $rule->target_rate_code_id, $rule->value]);
        $this->actingAs($fom)->get('/settings/occupancy-rates')->assertOk()->assertSee('20,00');

        // Fiyat sorgulama ve hızlı rezervasyon: %25 doluluk → OHIGH fiyatı (1.500), işaretli
        $this->book('2026-12-05', '2026-12-06');
        $admin = $this->user('ADMIN', 'admin');
        $quick = $this->actingAs($admin)->get('/quick-reservation?arrival=05.12.2026&nights=1&adults=2&rate='.$this->bar)->assertOk()->getContent();
        $this->assertStringContainsString('data-quick-occupancy="OCC"', $quick);
        $this->assertStringContainsString('1.500,00', $quick);
        $query = $this->actingAs($admin)->get('/rate-query?arrival=05.12.2026&nights=1&adults=2')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-cell="OBAR\/OCC"[^>]*data-occupancy-rate/', $query);
        $this->assertDoesNotMatchRegularExpression('/data-cell="OHIGH\/OCC"[^>]*data-occupancy-rate/', $query);
        $this->assertStringNotContainsString('data-quick-occupancy', $this->actingAs($admin)->get('/quick-reservation?arrival=06.12.2026&nights=1&adults=2&rate='.$this->bar)->getContent());

        // Ayar sekmesi (Genel ayarlar → Fiyat) ve kapalıyken ekrandaki uyarı
        $this->actingAs($admin)->get('/settings/general?tab=rates')->assertOk()->assertSee(__('pms.global.o.occupancy_rate_mode.booking'));
        $this->actingAs($admin)->post('/settings/general/rates', ['occupancy_rate_mode' => 'off'])->assertRedirect();
        $this->assertSame('off', GlobalSettings::value($this->property, 'rates', 'occupancy_rate_mode'));
        $this->actingAs($fom)->get('/settings/occupancy-rates')->assertSee('data-occupancy-off', false);
        $this->assertStringNotContainsString('data-quick-occupancy', $this->actingAs($admin)->get('/quick-reservation?arrival=05.12.2026&nights=1&adults=2&rate='.$this->bar)->getContent());

        $this->actingAs($fom)->delete('/settings/occupancy-rates/'.$rule->id)->assertSessionHas('status', __('pms.occrate.deleted'));
        $this->assertSame(0, DB::table('pms_occupancy_rate_rules')->count());
    }
}
