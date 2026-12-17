<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\NightPriceService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19 / 7: gece bazlı fiyat değişikliği — yetki, neden zorunlu, denetim kaydı, gece kapanışı o gecenin fiyatını yazar. */
class NightPriceChangeTest extends DomainTestCase
{
    private Reservation $res;

    private int $reason;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $type = $this->roomType('DBL', 2);
        $rate = $this->rateCode('BAR2');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_2' => 5000]);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Gece, Fiyat', 'nationality_code' => 'TR']);
        $this->res = app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $type, 'rate_code_id' => $rate, 'arrival_date' => '2026-12-01',
            'departure_date' => '2026-12-04', 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ]);
        $this->reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'rate_override')->where('code', 'NEG')->value('id');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function amounts(): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    }

    public function test_night_price_change_needs_permission_and_reason_and_is_posted_by_night_audit(): void
    {
        $this->assertGreaterThan(0, $this->reason);
        $clerk = $this->user('KATIP', 'FOA');
        $fom = $this->user('MUDUR', 'FOM');
        $url = "/reservations/{$this->res->id}/night-prices";

        $this->actingAs($clerk)->get("/reservations/{$this->res->id}")->assertOk()->assertDontSee('data-night-price', false);
        $this->actingAs($clerk)->post($url, ['prices' => ['2026-12-02' => '4000'], 'reason_code_id' => $this->reason])->assertForbidden();
        $this->actingAs($fom)->get("/reservations/{$this->res->id}")->assertOk()->assertSee('data-night-price', false);
        $this->actingAs($fom)->post($url, ['prices' => ['2026-12-02' => '4000']])->assertSessionHasErrors('reason_code_id');
        $this->assertSame([5000.0, 5000.0, 5000.0], $this->amounts());

        $this->actingAs($fom)->post($url, ['prices' => ['2026-12-01' => '5.000,00', '2026-12-02' => '4.250,50'], 'reason_code_id' => $this->reason])
            ->assertSessionHas('status', __('pms.nprice.saved', ['count' => 1]));
        $this->assertSame([5000.0, 4250.5, 5000.0], $this->amounts());
        $night = DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-02')->first();
        $this->assertSame([true, $this->reason, 4250.5], [(bool) $night->is_overridden, (int) $night->override_reason_code_id, (float) $night->manual_amount]);
        $this->assertSame(14250.5, (float) $this->res->fresh()->total_room_amount);
        $log = DB::table('pms_audit_logs')->where('auditable_id', $this->res->id)->where('action', 'night_price_changed')->sole();
        $this->assertSame([['2026-12-02' => 5000], ['2026-12-02' => 4250.5, 'reason_code_id' => $this->reason], $fom->id],
            [json_decode($log->old_values, true), json_decode($log->new_values, true), (int) $log->user_id]);

        // Tarih değişikliğinde elle fiyat ve nedeni korunur
        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-12-01', '2026-12-05', $fom->id);
        $night = DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-02')->first();
        $this->assertSame([4250.5, $this->reason], [(float) $night->amount, (int) $night->override_reason_code_id]);

        // Gece kapanışı o gecenin fiyatını yazar; yazılmış gece değiştirilemez
        $room = Room::query()->where('number', 'DBL1')->firstOrFail();
        $svc = app(ReservationService::class);
        $svc->assignRoom($this->res->fresh(), $room);
        $svc->checkIn($this->res->fresh());
        $this->actingAs($fom)->post($url, ['prices' => ['2026-12-01' => '3000'], 'reason_code_id' => $this->reason])->assertSessionHas('status');
        app(NightAuditService::class)->run($this->property);
        $folio = Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
        $this->assertSame(3000.0, (float) $folio->fresh()->balance);
        $this->actingAs($fom)->post($url, ['prices' => ['2026-12-01' => '2000'], 'reason_code_id' => $this->reason])->assertSessionHas('error');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'Europe/Nicosia'));
        app(NightAuditService::class)->run($this->property);
        $this->assertSame(7250.5, (float) $folio->fresh()->balance);
    }

    /** HATA-92: tek gecenin elle fiyatı tarih değişince bütün konaklamaya yayılmaz (uzatma, kaydırma, kısaltma). */
    public function test_single_night_override_is_kept_only_for_that_night_on_date_change(): void
    {
        $service = app(ReservationService::class);
        app(NightPriceService::class)->change($this->res, ['2026-12-02' => 1000], $this->reason);
        $this->assertSame([5000.0, 1000.0, 5000.0], $this->amounts());

        $r = $service->update($this->res->fresh(), ['departure_date' => '2026-12-05']);   // uzatma
        $this->assertSame([5000.0, 1000.0, 5000.0, 5000.0], $this->amounts());
        $this->assertSame(16000.0, (float) $r->total_room_amount);
        $this->assertNull($service->lastFixedExtension);
        $night = DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-02')->first();
        $this->assertSame([1, $this->reason], [(int) $night->is_overridden, (int) $night->override_reason_code_id]);
        $this->assertSame(1, DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('is_overridden', true)->count());

        $service->update($this->res->fresh(), ['arrival_date' => '2026-12-02', 'departure_date' => '2026-12-06']);   // kaydırma
        $this->assertSame([1000.0, 5000.0, 5000.0, 5000.0], $this->amounts());

        $r = $service->update($this->res->fresh(), ['departure_date' => '2026-12-04']);   // kısaltma
        $this->assertSame([1000.0, 5000.0], $this->amounts());
        $this->assertSame(6000.0, (float) $r->total_room_amount);

        $this->artisan('pms:check-night-overrides', ['--dry-run' => true])->expectsOutputToContain('Şüpheli gece: 0')->assertSuccessful();
        DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-03')
            ->update(['is_overridden' => true, 'manual_amount' => 5000, 'override_source' => 'legacy']);   // HATA-95 öncesi nedensiz, denetimsiz elle gece (HATA-92 izi)
        $this->artisan('pms:check-night-overrides', ['--dry-run' => true])->expectsOutputToContain('Şüpheli gece: 1 (1 rezervasyon)')
            ->assertSuccessful();
    }

    /** HATA-95: kart elle fiyatı yalnız yetki ve nedenle; geceler kart kaynaklı ve nedenli, denetim kaydı; sabit fiyat uzatması kaynağa bakar. */
    public function test_card_manual_rate_needs_permission_and_reason(): void
    {
        $clerk = $this->user('KATIP', 'FOA');
        $fom = $this->user('MUDUR', 'FOM');
        $r = $this->res;
        $put = fn (array $extra) => $this->put("/reservations/{$r->id}", [
            'arrival_date' => '01.12.2026', 'departure_date' => '04.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none',
        ] + $extra);

        $this->actingAs($clerk)->get("/reservations/{$r->id}")->assertOk()->assertDontSee('data-manual-amount', false);
        $this->actingAs($clerk);
        $put(['manual_amount' => '1'])->assertSessionHasErrors('manual_amount');
        $this->assertSame([5000.0, 5000.0, 5000.0], $this->amounts());
        $put(['manual_amount' => '5000'])->assertSessionHasNoErrors();   // değer değişmiyor: sessizce yok sayılır
        $this->assertSame(0, DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('is_overridden', true)->count());

        $this->actingAs($fom)->get("/reservations/{$r->id}")->assertSee('data-manual-amount', false);
        $this->actingAs($fom);
        $put(['manual_amount' => '4000'])->assertSessionHasErrors('manual_reason_code_id');
        $put(['manual_amount' => '4000', 'manual_reason_code_id' => $this->reason])->assertSessionHasNoErrors();
        $this->assertSame([4000.0, 4000.0, 4000.0], $this->amounts());
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->get();
        $this->assertSame(['card'], $nights->pluck('override_source')->unique()->values()->all());
        $this->assertSame([$this->reason], $nights->pluck('override_reason_code_id')->map(fn ($x) => (int) $x)->unique()->values()->all());
        $log = DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'manual_price_set')->first();
        $this->assertSame(['2026-12-01' => 5000, '2026-12-02' => 5000, '2026-12-03' => 5000], json_decode($log->old_values, true));
        $this->assertSame(['manual_amount' => 4000, 'reason_code_id' => $this->reason], array_intersect_key(json_decode($log->new_values, true), ['manual_amount' => 1, 'reason_code_id' => 1]));

        // Kart fiyatlı konaklama nedenli olsa da sabit fiyatla uzar (kaynak "card"); uzayan gece "fixed" kaynaklı ve aynı nedenle
        $service = app(ReservationService::class);
        $service->update($r->fresh(), ['departure_date' => '2026-12-05']);
        $this->assertSame([4000.0, 4000.0, 4000.0, 4000.0], $this->amounts());
        $this->assertSame(['nights' => 1, 'total' => 16000.0], $service->lastFixedExtension);
        $new = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '2026-12-04')->first();
        $this->assertSame(['fixed', $this->reason], [$new->override_source, (int) $new->override_reason_code_id]);

        // Kart fiyatı üstüne tek gece değişikliği: sabit fiyat sürer, o gece "night" olarak korunur
        app(NightPriceService::class)->change($r->fresh(), ['2026-12-02' => 3000], $this->reason);
        $service->update($r->fresh(), ['departure_date' => '2026-12-06']);
        $this->assertSame([4000.0, 3000.0, 4000.0, 4000.0, 4000.0], $this->amounts());
        $this->assertSame('night', DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('stay_date', '2026-12-02')->value('override_source'));
    }
}
