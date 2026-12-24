<?php

namespace Tests\Feature\Http;

use App\Domain\Migration\Center\SyncContext;
use App\Domain\Migration\FidelioColumns;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Var olan bireysel rezervasyonu bloğa bağlama / bloktan çıkarma (kart): 2 odalı DBL, 10–12.12.2026. */
class BlockAttachTest extends ReservationFixtureTestCase
{
    private function block(int $rooms, array $x = []): Block
    {
        $id = fn (string $table) => (int) DB::table($table)->where('property_id', $this->property)->value('id');
        $agent = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'travel_agent', 'display_name' => 'Tur']);

        return app(BlockService::class)->save($this->property, $x + ['code' => 'KONGRE', 'name' => 'Kongre', 'type' => 'group', 'block_status' => 'DEF', 'status' => 'definite', 'profile_id' => $agent,
            'start_date' => '2026-12-10', 'end_date' => '2026-12-12', 'rate_code_id' => $this->rate, 'market_segment_id' => $id('pms_market_segments'), 'source_code_id' => $id('pms_source_codes')],
            [$this->type => $rooms], null, null);
    }

    /** @return list<int> 10.12 gecesi: [müsait, alınan, bırakılan] */
    private function state(Block $block, string $date = '2026-12-10'): array
    {
        $row = DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $this->type)->where('date', $date)->first();

        return [(int) $this->inventory($date)->available, (int) $row->picked_up, (int) $row->released];
    }

    public function test_attach_takes_the_room_from_the_allotment_and_keeps_the_price(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-10', '2026-12-12');
        $block = $this->block(1);
        $this->assertSame([0, 0, 0], $this->state($block), 'iki kez düşülmüş: rezervasyon + blok');
        DB::table('pms_block_inventory')->where('block_id', $block->id)->update(['rate_override' => 700]);

        $this->get("/reservations/{$r->id}")->assertOk()->assertSee('data-block-attach', false)->assertSee('KONGRE · Kongre · 10.12.2026–12.12.2026');
        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error')->assertSessionHas('status');
        $this->assertSame([], session('warning'));
        $r = $r->fresh();
        $this->assertSame([$block->id, (int) $block->group_profile_id, 2000.0], [(int) $r->block_id, (int) $r->group_profile_id, (float) $r->total_room_amount]);
        $this->assertSame([1, 1, 0], $this->state($block));
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'block_attached')->first();
        $this->assertSame(['block' => 'KONGRE'], json_decode($log->new_values, true));
        $this->assertNotNull($log->user_id);

        // İkinci kez bağlanamaz; bloktan çıkınca kota geri döner, fiyat aynı kalır
        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionHas('error');
        $this->get("/reservations/{$r->id}")->assertOk()->assertSee('data-block-detach', false)->assertDontSee('data-block-attach', false)->assertSee('On the block rate');
        $this->delete("/reservations/{$r->id}/block")->assertSessionMissing('error')->assertSessionHas('status');
        $r = $r->fresh();
        $this->assertSame([null, null, 2000.0], [$r->block_id, $r->group_profile_id, (float) $r->total_room_amount]);
        $this->assertSame([0, 0, 0], $this->state($block));
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'block_detached')->count());
        $this->delete("/reservations/{$r->id}/block")->assertSessionHas('error');
    }

    public function test_block_rate_is_used_only_when_asked(): void
    {
        $this->actingAs($this->user());
        $own = $this->rateCode('KENDI');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $own, 'room_type_id' => $this->type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 1500, 'price_2' => 1500]);
        DB::table('pms_rooms')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'number' => 'DBL3']);
        [$keep, $take, $same] = [$this->book('2026-12-10', '2026-12-11', ['rate_code_id' => $own]), $this->book('2026-12-10', '2026-12-12', ['rate_code_id' => $own]), $this->book('2026-12-11', '2026-12-12')];
        $block = $this->block(2, ['status' => 'tentative', 'block_status' => 'TEN']);
        DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '2026-12-11')->update(['rate_override' => 700]);

        $this->post("/reservations/{$keep->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        $this->assertSame([$own, 1500.0], [(int) $keep->fresh()->rate_code_id, (float) $keep->fresh()->total_room_amount]);
        // Kendi fiyat kodunu koruyan üye uzayınca da blok gece fiyatını almaz
        $this->svc->changeDates($keep->fresh(), '2026-12-10', '2026-12-12');
        $this->assertSame(3000.0, (float) $keep->fresh()->total_room_amount);
        $this->svc->changeDates($keep->fresh(), '2026-12-10', '2026-12-11');

        $this->post("/reservations/{$take->id}/block", ['block_id' => $block->id, 'use_block_rate' => 1])->assertSessionMissing('error');
        $this->assertSame([$this->rate, 1700.0], [(int) $take->fresh()->rate_code_id, (float) $take->fresh()->total_room_amount]);   // 1000 + blok gece fiyatı 700
        // Fiyat kodu aynı: işaretlenirse blok gece fiyatı yine uygulanır
        $this->post("/reservations/{$same->id}/block", ['block_id' => $block->id, 'use_block_rate' => 1])->assertSessionMissing('error');
        $this->assertSame(700.0, (float) $same->fresh()->total_room_amount);
    }

    /** Blok fiyatında olma bilgisi fiyat kodundan tahmin edilmez: bloğun fiyat kodu değişse de üye anlaşmalı fiyatta kalır, işaretsiz bağlanan hiç geçmez. */
    public function test_block_rate_membership_is_kept_both_ways(): void
    {
        $this->actingAs($this->user());
        DB::table('pms_rooms')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'number' => 'DBL3']);
        [$with, $without] = [$this->book('2026-12-10', '2026-12-11'), $this->book('2026-12-10', '2026-12-11')];   // fiyat kodu bloğunkiyle aynı
        $block = $this->block(3, ['status' => 'tentative', 'block_status' => 'TEN']);
        DB::table('pms_block_inventory')->where('block_id', $block->id)->update(['rate_override' => 700]);
        $this->post("/reservations/{$with->id}/block", ['block_id' => $block->id, 'use_block_rate' => 1])->assertSessionMissing('error');
        $this->post("/reservations/{$without->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        app(BlockService::class)->pickUp($block->fresh(), $this->type, 1, [], ['reservation_type_id' => $with->reservation_type_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-11'], null);
        $picked = Reservation::query()->where('block_id', $block->id)->whereNotIn('id', [$with->id, $without->id])->firstOrFail();
        $this->assertSame([true, false, true], [(bool) $with->fresh()->uses_block_rate, (bool) $without->fresh()->uses_block_rate, (bool) $picked->uses_block_rate]);

        DB::table('pms_blocks')->where('id', $block->id)->update(['rate_code_id' => $this->rateCode('YENI')]);
        foreach ([$with, $without, $picked] as $r) {
            $this->svc->changeDates($r->fresh(), '2026-12-10', '2026-12-12');
            $this->svc->update($r->fresh(), ['adults' => 1]);
        }
        $this->assertSame([1400.0, 1600.0, 1400.0], array_map(fn ($r) => (float) $r->fresh()->total_room_amount, [$with, $without, $picked]));   // 2 × 700 · 2 × 800 (tek kişi) · 2 × 700

        // Çıkıp işaretleyerek yeniden bağlanınca blok fiyatına geçer
        DB::table('pms_blocks')->where('id', $block->id)->update(['rate_code_id' => $this->rate]);
        $this->delete("/reservations/{$without->id}/block")->assertSessionMissing('error');
        $this->assertSame(1600.0, (float) $without->fresh()->total_room_amount);
        $this->post("/reservations/{$without->id}/block", ['block_id' => $block->id, 'use_block_rate' => 1])->assertSessionMissing('error');
        $this->assertSame(1400.0, (float) $without->fresh()->total_room_amount);
    }

    /** HATA-149 + HATA-150: blok fiyatlı Fidelio üyesi uzayıp kısalınca geceler yerinde kalır, yeni gece blok fiyatını alır, kota izler. */
    public function test_extending_a_block_rate_member_keeps_its_nights_and_uses_the_block_rate(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-10', '2026-12-11');
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        DB::table('pms_block_inventory')->where('block_id', $block->id)->update(['rate_override' => 700]);
        $promo = DB::table('pms_promotions')->insertGetId(['property_id' => $this->property, 'code' => 'FID', 'name' => 'FID', 'rule_type' => 'percent', 'value' => 0, 'is_active' => false]);
        $night = (int) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->value('id');
        DB::table('pms_reservation_nights')->where('id', $night)->update(['legacy_id' => '800001']);
        DB::table('pms_reservation_night_promotions')->insert(['reservation_night_id' => $night, 'promotion_id' => $promo, 'amount' => 245, 'legacy_system' => 'fidelio']);
        $rows = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->get()->map(fn ($n) => [(int) $n->id, $n->legacy_id, (float) $n->amount])->all();

        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id, 'use_block_rate' => 1])->assertSessionMissing('error');
        $this->assertSame([[$night, '800001', 700.0]], $rows());
        $this->svc->changeDates($r->fresh(), '2026-12-10', '2026-12-12');
        $this->assertSame([$night, '800001', 700.0], $rows()[0]);
        $this->assertSame([null, 700.0], array_slice($rows()[1], 1));
        $this->assertSame([1400.0, 1, 1], [(float) $r->fresh()->total_room_amount, $this->state($block)[1], $this->state($block, '2026-12-11')[1]]);

        $this->svc->changeDates($r->fresh(), '2026-12-10', '2026-12-11');
        $this->assertSame([[$night, '800001', 700.0]], $rows());
        $this->assertSame([700.0, 0], [(float) $r->fresh()->total_room_amount, $this->state($block, '2026-12-11')[1]]);
        $this->assertSame([245.0], DB::table('pms_reservation_night_promotions')->where('reservation_night_id', $night)->pluck('amount')->map(fn ($v) => (float) $v)->all());
    }

    public function test_short_allotment_warns_and_saves(): void
    {
        $this->actingAs($this->user());
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-11')];
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        $this->post("/reservations/{$a->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        $this->get("/reservations/{$b->id}")->assertOk()->assertSee('0 left');
        $this->post("/reservations/{$b->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        $this->assertStringContainsString('10.12.2026', implode(' ', session('warning')));
        $this->assertStringNotContainsString('11.12.2026', implode(' ', session('warning')));
        $this->assertSame([$block->id, [0, 2, 0]], [(int) $b->fresh()->block_id, $this->state($block)]);
        $this->assertSame(['2026-12-10'], json_decode(DB::table('pms_audit_logs')->where('auditable_id', $b->id)->where('action', 'block_attached')->value('new_values'), true)['over_quota']);
        // Kota aşılmışken üyenin başka değişikliği ve kesine çevirme engellenmez; kotadan alım yine reddedilir
        $this->svc->update($b->fresh(), ['adults' => 1]);
        $this->assertRefused(fn () => app(BlockService::class)->pickUp($block->fresh(), $this->type, 1, [], ['reservation_type_id' => $a->reservation_type_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-11'], null), '0');
        $this->delete("/reservations/{$b->id}/block")->assertSessionMissing('error');
        $this->assertSame([0, 1, 0], $this->state($block));
    }

    public function test_only_fitting_blocks_and_open_reservations(): void
    {
        $this->actingAs($this->user());
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        $long = $this->book('2026-12-09', '2026-12-11');   // blok tarihinin dışına taşar
        $other = $this->roomType('TPL', 1);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $other, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => 1, 'price_2' => 1]);
        $type = $this->book('2026-12-10', '2026-12-11', ['room_type_id' => $other]);
        $waiting = $this->book('2026-12-10', '2026-12-11', ['status' => 'waitlist']);
        $day = $this->book('2026-12-10', '2026-12-10', ['is_day_use' => true]);
        foreach ([$long, $type, $waiting, $day] as $r) {
            $this->get("/reservations/{$r->id}")->assertOk()->assertDontSee('data-block-attach', false);
            $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionHas('error');
            $this->assertNull($r->fresh()->block_id);
        }
        $ok = $this->book('2026-12-10', '2026-12-11');
        DB::table('pms_block_statuses')->where('code', 'TEN')->update(['open_for_pickup' => false]);   // durum alıma kapalı
        $this->post("/reservations/{$ok->id}/block", ['block_id' => $block->id])->assertSessionHas('error');
        $this->post("/reservations/{$ok->id}/block", [])->assertSessionHasErrors('block_id');
    }

    public function test_tentative_guest_becomes_confirmed_in_a_definite_block(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-10', '2026-12-12', ['status' => 'tentative']);
        $block = $this->block(2);
        $this->assertSame([0, 0, 0], $this->state($block));
        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        $this->assertSame(['confirmed', [0, 1, 0]], [$r->fresh()->status, $this->state($block)]);
        $this->assertSame(1, DB::table('pms_reservation_status_logs')->where('reservation_id', $r->id)->where('from_status', 'tentative')->where('to_status', 'confirmed')->count());
    }

    /** Çıkarılınca oda kesin bloğa geri ayrılır, otel bir oda daha tutar: yer yoksa yetkili "yine de" ile geçer. Bırakılmış gecede oda otele döner. */
    public function test_detach_checks_capacity_and_routing_and_released_nights(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-10', '2026-12-12');
        $block = $this->block(1);
        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        app(BlockService::class)->routeToMaster($block->fresh(), [$r->id], null);
        $this->book('2026-12-10', '2026-12-12');   // son oda
        $this->from("/reservations/{$r->id}")->delete("/reservations/{$r->id}/block")->assertSessionHas('error')->assertSessionHas('overbook_method', 'DELETE');
        $this->assertSame([$block->id, 1], [(int) $r->fresh()->block_id, DB::table('pms_routing_rules')->where('source_reservation_id', $r->id)->count()], 'reddedilince hiçbir şey değişmez');
        $this->delete("/reservations/{$r->id}/block", ['overbook' => 1])->assertSessionMissing('error');
        $this->assertSame([null, 0, [-1, 0, 0]], [$r->fresh()->block_id, DB::table('pms_routing_rules')->where('source_reservation_id', $r->id)->count(), $this->state($block)]);

        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        DB::table('pms_blocks')->where('id', $block->id)->update(['cutoff_date' => '2026-11-30']);   // opsiyon geçti: boşalan oda otele
        $this->delete("/reservations/{$r->id}/block")->assertSessionMissing('error');
        $this->assertSame([0, 0, 1], $this->state($block));
    }

    /** SORU-42: uzatmada kota yetmezse uyarır, kaydeder; HATA-149: blok bitişini aşan geceler uyarılır, kotaya yazılmaz, sonraki kayıtta tekrar uyarmaz. */
    public function test_extension_over_the_allotment_or_block_end_warns_and_saves(): void
    {
        $this->actingAs($this->user());
        DB::table('pms_rooms')->insert(['property_id' => $this->property, 'room_type_id' => $this->type, 'number' => 'DBL3']);
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-11')];
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '2026-12-10')->update(['allotted' => 2]);
        foreach ([$a, $b] as $r) {
            $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
            $this->assertSame([], session('warning'));
        }
        // 11.12 gecesinde kota 1, dolu; 12.12 gecesi blok dışında
        $this->put(route('reservations.update', $b), $this->cardPayload($b->fresh(), ['departure_date' => '13.12.2026']))->assertSessionHasNoErrors();
        $this->assertSame([__('pms.block.stay_outside', ['block' => 'KONGRE', 'from' => '10.12.2026', 'to' => '12.12.2026', 'dates' => '12.12.2026']),
            __('pms.block.stay_over', ['block' => 'KONGRE', 'dates' => '11.12.2026'])], session('warning'));
        $this->assertSame(['2026-12-13', 2, 2], [$b->fresh()->departure_date->toDateString(), $this->state($block, '2026-12-11')[1],
            DB::table('pms_block_inventory')->where('block_id', $block->id)->count()]);
        $this->put(route('reservations.update', $b), $this->cardPayload($b->fresh(), ['adults' => 1]))->assertSessionHasNoErrors()->assertSessionHas('warning', []);

        // Elle fiyatlı tarih değişikliğinde aynı kural
        $this->svc->changeDates($b->fresh(), '2026-12-10', '2026-12-11');
        $this->svc->update($b->fresh(), ['departure_date' => '2026-12-13', 'manual_amount' => 500]);
        $this->assertCount(2, $this->svc->takeWarnings());

        // Otel toplamı overbooking kuralı değişmez: otelde oda yoksa uzatma reddedilir, kota da değişmez
        $this->svc->changeDates($b->fresh(), '2026-12-10', '2026-12-11');
        $this->book('2026-12-11', '2026-12-12');
        $this->book('2026-12-11', '2026-12-12');
        $this->from('/x')->put(route('reservations.update', $b), $this->cardPayload($b->fresh(), ['departure_date' => '12.12.2026']))->assertSessionHasErrors('reservation');
        $this->assertSame(['2026-12-11', 1], [$b->fresh()->departure_date->toDateString(), $this->state($block, '2026-12-11')[1]]);

        // Kota alınanın altına indirilemez (HATA-107)
        $this->assertRefused(fn () => app(BlockService::class)->saveInventory($block->fresh(), [$this->type => ['2026-12-10' => 1]]), '10.12.2026');
    }

    /** HATA-149: tarih dışı üyesi olan blok düzenlenir ve kesine çevrilir; tarih daraltma reddedilir; kesinleşen üyenin blok dışı gecesi otelden düşer. */
    public function test_block_with_a_member_beyond_its_dates_can_be_edited_but_not_narrowed(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-10', '2026-12-12', ['status' => 'tentative']);
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        $this->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertSessionMissing('error');
        $this->svc->changeDates($r->fresh(), '2026-12-10', '2026-12-13');
        $data = fn (array $x = []) => $x + ['code' => 'KONGRE', 'name' => 'Kongre', 'type' => 'group', 'block_status' => 'TEN', 'profile_id' => $block->profile_id, 'start_date' => '10.12.2026',
            'end_date' => '12.12.2026', 'rate_code_id' => $this->rate, 'market_segment_id' => $block->market_segment_id, 'source_code_id' => $block->source_code_id, 'rooms' => [$this->type => 1]];
        $url = "/blocks/{$block->id}";

        $this->put($url, $data(['name' => 'Yeni']))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('Yeni', $block->fresh()->name);
        foreach ([['end_date' => '11.12.2026'], ['start_date' => '11.12.2026']] as $narrow) {
            $this->from($url)->put($url, $data($narrow))->assertSessionHas('error', __('pms.err.block_outside'));
        }
        // Kesine çevirme: blok dışı gecede otel doluysa blok kapasitesiyle aynı onay istenir
        $this->book('2026-12-12', '2026-12-13');
        $this->book('2026-12-12', '2026-12-13');
        $this->from($url)->put($url, $data(['block_status' => 'DEF']))->assertSessionHas('error', fn ($m) => str_contains($m, '12.12.2026 DBL: requested 1, available 0'));
        $this->assertSame(['tentative', 'tentative'], [$block->fresh()->status, $r->fresh()->status]);
        $this->put($url, $data(['block_status' => 'DEF', 'overbook_reason' => 'Onay']))->assertSessionMissing('error');
        $this->assertSame(['definite', 'confirmed', -1], [$block->fresh()->status, $r->fresh()->status, (int) $this->inventory('2026-12-12')->available]);
        // Uzatma üyeyi kapsar: blok tarihi genişletilebilir
        $this->put($url, $data(['block_status' => 'DEF', 'end_date' => '13.12.2026', 'overbook_reason' => 'Onay']))->assertSessionMissing('error');
        $this->assertSame(1, $this->state($block, '2026-12-12')[1]);
    }

    /** İleti gerçekte olanı söyler: paylaşan rezervasyon zaten bloktaysa kota değişmez; kota kısmen yetiyorsa düşen gece sayısı. */
    public function test_messages_say_what_happened_to_the_allotment(): void
    {
        $this->actingAs($this->user());
        [$a, $b] = [$this->book('2026-12-10', '2026-12-12'), $this->book('2026-12-10', '2026-12-12')];
        $this->svc->share($a, $b);
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        $say = fn (string $key, array $x = []) => __('pms.block.'.$key, ['block' => 'KONGRE'] + $x);
        $this->post("/reservations/{$a->id}/block", ['block_id' => $block->id])->assertSessionHas('status', $say('attached'));
        $this->post("/reservations/{$b->id}/block", ['block_id' => $block->id])->assertSessionHas('status', $say('attached_shared'))->assertSessionHas('warning', []);
        $this->assertSame(1, $this->state($block)[1]);
        $this->delete("/reservations/{$b->id}/block")->assertSessionHas('status', $say('detached_shared'));
        $this->delete("/reservations/{$a->id}/block")->assertSessionHas('status', $say('detached'));

        DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '2026-12-11')->update(['allotted' => 0]);
        $this->post("/reservations/{$a->id}/block", ['block_id' => $block->id])->assertSessionHas('status', $say('attached_part', ['n' => 1, 'total' => 2]))->assertSessionHas('warning', fn ($w) => count($w) === 1);
        $this->delete("/reservations/{$a->id}/block")->assertSessionHas('status', $say('detached_only'));
        DB::table('pms_block_inventory')->where('block_id', $block->id)->update(['allotted' => 0]);
        $this->post("/reservations/{$a->id}/block", ['block_id' => $block->id])->assertSessionHas('status', $say('attached_only'));
    }

    public function test_permission_property_and_sync(): void
    {
        $r = $this->book('2026-12-10', '2026-12-11');
        $block = $this->block(1, ['status' => 'tentative', 'block_status' => 'TEN']);
        $this->actingAs($this->user('HKA'))->post("/reservations/{$r->id}/block", ['block_id' => $block->id])->assertForbidden();
        $this->delete("/reservations/{$r->id}/block")->assertForbidden();
        $this->assertNull($r->fresh()->block_id);

        // Paralel dönem: bağlanmış Fidelio rezervasyonunun kaynakta uzaması dolu kotada da reddedilmez
        $svc = app(BlockService::class);
        $svc->attach($r->fresh(), $block->id, false, null);
        $svc->attach($this->book('2026-12-11', '2026-12-12'), $block->id, false, null);
        SyncContext::run('live', fn () => $this->svc->changeDates($r->fresh(), '2026-12-10', '2026-12-12', nightPrices: ['2026-12-11' => 1000.0]));
        $this->assertSame([0, 2, 0], $this->state($block, '2026-12-11'));
        $this->assertSame(2, Reservation::query()->where('block_id', $block->id)->count());
    }

    /**
     * Fidelio grubu (RESERVATIONINFO GROUPNAME): aktarım blok açmaz, üyeyi bağlamaz (docs/28 §28.2 4b). Grup adı ham kayıtla birlikte
     * aranabilir tutulur; rezervasyon kartında ve Fidelio kaydında görünür. Blok kartında "Fidelio grubundan bağla": grup seçilir, bloğun
     * tarihindeki bağlanmamış üyeleri listelenir, seçilenler bağlanır. Otomatik bağlama yok; başka grubun rezervasyonu bu yoldan bağlanmaz.
     */
    public function test_fidelio_group_members_are_listed_by_group_and_attached_only_when_selected(): void
    {
        $this->actingAs($this->user());
        $legacy = function (Reservation $r, string $id, ?string $group) {
            $r->update(['legacy_system' => 'fidelio', 'legacy_id' => $id]);
            $base = preg_replace('/-\d+$/', '', $id);
            LegacyRawRecords::store($this->property, 'reservations', 'PRO_ISV_RESERVATIONINFO', $base,
                [['RESERVATION_ID' => $base, 'GROUPNAME' => $group ?? '', 'DETAIL_DATE' => $r->arrival_date->toDateString()]]);
        };
        $legacy($a = $this->book('2026-12-10', '2026-12-12'), '9101', 'KONGRE 2026');
        $legacy($b = $this->book('2026-12-12', '2026-12-14'), '9102', 'BASKA');
        $legacy($c = $this->book('2026-12-12', '2026-12-14'), '9103-2', 'KONGRE 2026');   // çok odalı: ham kayıt ana numarada
        $legacy($d = $this->book('2026-12-20', '2026-12-22'), '9104', 'KONGRE 2026');     // bloğun tarihi dışında
        $this->assertSame('KONGRE 2026', DB::table('pms_legacy_raw_records')->where('legacy_id', '9103')->value('group_name'));
        $this->assertNull(DB::table('pms_reservations')->whereIn('id', [$a->id, $c->id])->whereNotNull('block_id')->value('id'), 'otomatik bağlama yok');
        $block = $this->block(2, ['code' => 'KNG', 'name' => 'Kongre', 'block_status' => 'TEN', 'status' => 'tentative', 'end_date' => '2026-12-14']);

        // Kart: Blok satırında Fidelio grubu; Fidelio kaydında GROUPNAME'in karşılığı "elle bağlanır"
        $this->get("/reservations/{$a->id}")->assertOk()->assertSee('data-legacy-group="KONGRE 2026"', false);
        $this->get(route('reservations.fidelio', $a))->assertOk()->assertSee(FidelioColumns::label(FidelioColumns::target('PRO_ISV_RESERVATIONINFO', 'GROUPNAME')));

        // Blok kartı: gruplar (bloğun tarihindeki bağlanmamış üye sayısıyla), seçilen grubun üyeleri
        $this->get(route('blocks.show', $block))->assertOk()->assertSee('data-fidelio-group-option="KONGRE 2026" data-count="2"', false)
            ->assertSee('data-fidelio-group-option="BASKA" data-count="1"', false)->assertDontSee('data-fidelio-group-member', false);
        $page = $this->get(route('blocks.show', [$block, 'fidelio_group' => 'KONGRE 2026']))->assertOk()->getContent();
        $this->assertStringContainsString('data-fidelio-group-member="'.$a->id.'"', $page);
        $this->assertStringContainsString('data-fidelio-group-member="'.$c->id.'"', $page);
        $this->assertStringNotContainsString('data-fidelio-group-member="'.$b->id.'"', $page);
        $this->assertStringNotContainsString('data-fidelio-group-member="'.$d->id.'"', $page);

        // Yalnız seçilenler; başka grubun rezervasyonu bu formdan bağlanmaz
        $this->post(route('blocks.attach-group', $block), ['fidelio_group' => 'KONGRE 2026', 'ids' => [$a->id, $b->id]])->assertSessionHas('status')->assertSessionHas('error');
        $this->assertSame([(int) $block->id, null, null], [(int) $a->fresh()->block_id, $b->fresh()->block_id, $c->fresh()->block_id]);
        $this->post(route('blocks.attach-group', $block), ['fidelio_group' => 'KONGRE 2026', 'ids' => [$c->id]])->assertSessionHas('status');
        $this->assertSame((int) $block->id, (int) $c->fresh()->block_id);
        $this->get(route('blocks.show', $block))->assertOk()->assertDontSee('data-fidelio-group-option="KONGRE 2026"', false);
    }
}
