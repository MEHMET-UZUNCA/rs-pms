<?php

namespace Tests\Feature\Http;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Blok / grup — QA senaryoları (Fidelio Suite8 davranışı esas): blok üyesi rezervasyonda iptal, kısaltma, oda tipi değişikliği
 * kotadaki "alınan" sayıyı hemen günceller; oda bloktan düşmez, bloğa geri döner; müsaitlik = fiziksel − satılan − blokta kalan.
 */
class BlockScenarioTest extends DomainTestCase
{
    private User $user;

    private Carbon $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->bd = Carbon::parse(DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));
        foreach (['YMF', 'ESU'] as $t) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'room_type_id' => $this->id('pms_room_types', $t),
                'date_from' => $this->bd->toDateString(), 'date_to' => $this->bd->copy()->addDays(30)->toDateString(), 'price_2' => 5000]);
        }
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    private function block(int $nights = 3, array $override = []): Block
    {
        $agent = DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'travel_agent')->value('id');
        $payload = array_merge([
            'code' => 'QAB', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'TEN', 'profile_id' => $agent,
            'start_date' => $this->bd->format('d.m.Y'), 'end_date' => $this->bd->copy()->addDays($nights)->format('d.m.Y'), 'cutoff_date' => '',
            'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR'),
            'rooms' => [$this->id('pms_room_types', 'YMF') => 4, $this->id('pms_room_types', 'ESU') => 2],
        ], $override);
        $this->actingAs($this->user)->post('/blocks', $payload)->assertSessionHasNoErrors();
        $block = Block::where('code', 'QAB')->firstOrFail();
        $this->actingAs($this->user)->put("/blocks/{$block->id}", ['block_status' => 'DEF'] + $payload)->assertSessionHasNoErrors();

        return $block->fresh();
    }

    private function pick(Block $block, int $count, int $nights = 3, int $from = 0): void
    {
        $this->actingAs($this->user)->post("/blocks/{$block->id}/reservations", ['room_type_id' => $this->id('pms_room_types', 'YMF'), 'count' => $count, 'adults' => 2,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'arrival_date' => $this->bd->copy()->addDays($from)->format('d.m.Y'), 'departure_date' => $this->bd->copy()->addDays($nights)->format('d.m.Y')]);
        $this->assertNull(session('error'), (string) session('error'));
    }

    private function inv(Block $block, int $add): object
    {
        return DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $this->id('pms_room_types', 'YMF'))
            ->where('date', $this->bd->copy()->addDays($add)->toDateString())->first();
    }

    private function available(int $add): int
    {
        return (int) DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $this->id('pms_room_types', 'YMF'))
            ->where('date', $this->bd->copy()->addDays($add)->toDateString())->value('available');
    }

    /** Toplam müsaitlik bloktan alınca değişmez (oda bloktan satışa geçer); alınan sayı doğru. */
    public function test_pick_up_moves_room_from_block_to_sold_without_changing_availability(): void
    {
        $block = $this->block();
        $before = $this->available(1);
        $this->pick($block, 2);
        $this->assertSame(2, (int) $this->inv($block, 1)->picked_up);
        $this->assertSame($before, $this->available(1), 'bloktan alınan oda müsaitliği ikinci kez düşürmemeli');
    }

    /** Blok üyesi iptal edilince oda bloğa döner: alınan sayı düşer, müsaitlik bloktan önceki gibi kalır. */
    public function test_cancelling_member_returns_room_to_block(): void
    {
        $block = $this->block();
        $before = $this->available(1);
        $this->pick($block, 2);
        $r = Reservation::where('block_id', $block->id)->orderBy('id')->firstOrFail();
        app(ReservationService::class)->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id') ?: 1, $this->user->id);
        $this->assertSame(1, (int) $this->inv($block, 1)->picked_up, 'iptalden sonra alınan 1 olmalı');
        $this->assertSame($before, $this->available(1), 'iptal edilen oda bloğa dönmeli, genel müsaitliğe değil');
    }

    /** Üye kısaltılınca bırakılan gece bloğa döner. */
    public function test_shortening_member_returns_night_to_block(): void
    {
        $block = $this->block();
        $before = $this->available(2);
        $this->pick($block, 1);
        $r = Reservation::where('block_id', $block->id)->firstOrFail();
        app(ReservationService::class)->update($r, ['departure_date' => $this->bd->copy()->addDays(2)->toDateString()], $this->user->id);
        $this->assertSame(0, (int) $this->inv($block, 2)->picked_up, 'kısaltılan gece alınan sayısından düşmeli');
        $this->assertSame($before, $this->available(2));
    }

    /** Üyenin oda tipi değişince alınan sayı tipler arasında taşınır. */
    public function test_room_type_change_moves_pickup_between_types(): void
    {
        $block = $this->block();
        $this->pick($block, 1);
        $r = Reservation::where('block_id', $block->id)->firstOrFail();
        app(ReservationService::class)->update($r, ['room_type_id' => $this->id('pms_room_types', 'ESU')], $this->user->id);
        $this->assertSame(0, (int) $this->inv($block, 1)->picked_up, 'YMF alınan düşmeli');
        $esu = DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $this->id('pms_room_types', 'ESU'))
            ->where('date', $this->bd->copy()->addDay()->toDateString())->value('picked_up');
        $this->assertSame(1, (int) $esu, 'ESU alınan artmalı');
    }

    /** Opsiyon (cutoff) tarihi geçince gece kapanışı alınmamış odaları bırakır; müsaitlik geri gelir. */
    public function test_cutoff_release_in_night_audit_returns_rooms_to_house(): void
    {
        $block = $this->block(4, ['cutoff_date' => $this->bd->format('d.m.Y')]);
        $this->pick($block, 1, 4, 1);   // yarın gelir — bugün gelen girişsiz üye kapanışta no-show olur ve odası da bırakılır
        NightAuditAnswers::save($this->property, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'continue'), null);
        $runId = app(NightAuditService::class)->run($this->property, null, array_fill_keys(array_keys(NightAuditAnswers::get($this->property)), 'test'));
        $result = json_decode((string) DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'new_day')->value('result'), true);
        $this->assertGreaterThan(0, $result['rooms_released'] ?? 0);
        $row = $this->inv($block, 2);
        $this->assertSame([1, 3], [(int) $row->picked_up, (int) $row->released]);
        // Kapanış demo verisindeki bugün gelen girişsiz rezervasyonu da no-show yapar; bırakmanın etkisi bırakma geri alınarak ölçülür
        $after = $this->available(2);
        DB::table('pms_block_inventory')->where('block_id', $block->id)->update(['released' => 0]);
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, $this->bd->copy()->addDays(2), $this->bd->copy()->addDays(3));
        $this->assertSame(3, $after - $this->available(2), 'bırakılan 3 oda otele dönmeli');
    }

    /** Blok iptal edilince (CAN) açık üyeler varken ne olur — Suite8: üyeler varken blok iptali uyarı ister / engellenir. */
    public function test_block_cancel_with_active_members(): void
    {
        $block = $this->block();
        $this->pick($block, 2);
        $payload = ['code' => 'QAB', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'CXL', 'profile_id' => $block->profile_id,
            'start_date' => $this->bd->format('d.m.Y'), 'end_date' => $this->bd->copy()->addDays(3)->format('d.m.Y'),
            'rate_code_id' => $block->rate_code_id, 'market_segment_id' => $block->market_segment_id, 'source_code_id' => $block->source_code_id,
            'rooms' => [$this->id('pms_room_types', 'YMF') => 4, $this->id('pms_room_types', 'ESU') => 2]];
        $resp = $this->actingAs($this->user)->put("/blocks/{$block->id}", $payload);
        $status = $block->fresh()->status;
        $active = Reservation::where('block_id', $block->id)->whereIn('status', ['confirmed', 'tentative'])->count();
        $resp->assertSessionHas('error', 'The block has 2 open reservations; cancel them or move them out of the block first.');
        $this->assertTrue($status !== 'cancelled' || $active === 0, 'açık üyesi olan blok sessizce iptal edilmemeli');
    }

    /** No-show ve geri alma (reinstate) alınan sayıyı hemen günceller; opsiyon tarihli blok düzenleme ekranı açılır (HATA-11/12). */
    public function test_no_show_and_reinstate_recount_pickup_and_cutoff_form_opens(): void
    {
        $block = $this->block(3, ['cutoff_date' => $this->bd->copy()->addDay()->format('d.m.Y')]);
        $this->assertSame($this->bd->copy()->addDay()->toDateString(), $block->cutoff_date->toDateString());
        $this->actingAs($this->user)->get("/blocks/{$block->id}/edit")->assertOk()->assertSee($this->bd->copy()->addDay()->format('d.m.Y'));
        $this->pick($block, 2);
        $r = Reservation::where('block_id', $block->id)->orderBy('id')->firstOrFail();
        app(ReservationService::class)->noShow($r, $this->user->id);
        $this->assertSame(1, (int) $this->inv($block, 1)->picked_up);
        app(ReservationService::class)->reinstate($r->fresh(), $this->user->id);
        $this->assertSame(2, (int) $this->inv($block, 1)->picked_up);
    }

    /** Kotadan fazlası alınamaz (kalan kilit altında sayılır); blok iptali açık üye varken TR iletiyle reddedilir. */
    public function test_pick_up_over_allotment_refused_and_cancel_message_in_turkish(): void
    {
        $block = $this->block();
        $this->pick($block, 3);
        $this->actingAs($this->user)->post("/blocks/{$block->id}/reservations", ['room_type_id' => $this->id('pms_room_types', 'YMF'), 'count' => 2, 'adults' => 2,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'arrival_date' => $this->bd->format('d.m.Y'), 'departure_date' => $this->bd->copy()->addDays(3)->format('d.m.Y')]);
        $this->assertSame('Not enough rooms of this type left in the block (left: 1).', session('error'));
        $this->assertSame(3, Reservation::where('block_id', $block->id)->count());
        app()->setLocale('tr');
        $this->assertSame('Blokta açık 3 rezervasyon var; önce onları iptal edin ya da bloktan çıkarın.', __('pms.err.block_open_members', ['count' => 3]));
    }

    /**
     * HATA-107: kotayı alınanın altına elle düşürmek ve üyenin oda tipini dolu kotaya taşımak iletiyle reddedilir. 2.1 (SORU-42 gibi): iptal /
     * no-show üyenin geri alınması kotayı aşarsa reddedilmez; sarı uyarıyla kaydedilir, alınan kotanın üstüne çıkar.
     */
    public function test_allotment_cannot_be_lowered_but_member_changes_over_allotment_warn_and_save(): void
    {
        $ymf = $this->id('pms_room_types', 'YMF');
        $esu = $this->id('pms_room_types', 'ESU');
        $block = $this->block(3, ['rooms' => [$ymf => 4, $esu => 1]]);
        $this->pick($block, 2);
        $payload = ['code' => 'QAB', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'DEF', 'profile_id' => $block->profile_id,
            'start_date' => $this->bd->format('d.m.Y'), 'end_date' => $this->bd->copy()->addDays(3)->format('d.m.Y'), 'cutoff_date' => '',
            'rate_code_id' => $block->rate_code_id, 'market_segment_id' => $block->market_segment_id, 'source_code_id' => $block->source_code_id];
        $over = fn (int $nights) => __('pms.block.stay_over', ['block' => 'QAB', 'dates' => collect(range(0, $nights - 1))
            ->map(fn ($i) => $this->bd->copy()->addDays($i)->format('d.m.Y'))->implode(', ')]);

        // 1) kota alınanın altına: reddedilir (kalır)
        $this->actingAs($this->user)->put("/blocks/{$block->id}", $payload + ['rooms' => [$ymf => 1, $esu => 1]])->assertStatus(302)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'rooms are already picked up'));
        $this->assertSame(4, (int) $this->inv($block, 1)->allotted);

        // 2) kota doluyken iptal edilen üyenin geri alınması: uyarı + kayıt
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id') ?: 1;
        $r = Reservation::where('block_id', $block->id)->orderBy('id')->firstOrFail();
        app(ReservationService::class)->cancel($r, $reason, $this->user->id);
        $this->pick($block, 3);   // 4/4
        $this->actingAs($this->user)->post("/reservations/{$r->id}/reinstate")->assertStatus(302)->assertSessionMissing('error')
            ->assertSessionHas('warning', [$over(3)]);
        $this->assertSame(['confirmed', 5], [$r->fresh()->status, (int) $this->inv($block, 1)->picked_up]);

        // 3) no-show geri alma: aynı kural
        $service = app(ReservationService::class);
        $service->noShow($r->fresh(), $this->user->id);   // 4/4
        $this->assertSame(4, (int) $this->inv($block, 1)->picked_up);
        $service->reinstate($r->fresh(), $this->user->id);
        $this->assertSame([[$over(3)], 'confirmed', 5], [$service->takeWarnings(), $r->fresh()->status, (int) $this->inv($block, 1)->picked_up]);

        // 4) üyenin oda tipi dolu tipe: reddedilir (kalır, HATA-107)
        $this->actingAs($this->user)->post("/blocks/{$block->id}/reservations", ['room_type_id' => $esu, 'count' => 1, 'adults' => 2,
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'arrival_date' => $this->bd->format('d.m.Y'), 'departure_date' => $this->bd->copy()->addDays(3)->format('d.m.Y')]);
        $this->assertNull(session('error'), (string) session('error'));
        $m = Reservation::where('block_id', $block->id)->where('room_type_id', $ymf)->where('status', '<>', 'cancelled')->orderBy('id')->firstOrFail();
        try {
            $service->update($m, ['room_type_id' => $esu], $this->user->id);
            $this->fail('dolu oda tipine geçiş reddedilmeli');
        } catch (\App\Domain\Reservations\Exceptions\ReservationException $e) {
            $this->assertStringContainsString('ESU', $e->getMessage());
        }
        $this->assertSame([$ymf, 5], [(int) $m->fresh()->room_type_id, (int) $this->inv($block, 1)->picked_up]);
        $this->actingAs($this->user)->get("/blocks/{$block->id}/edit")->assertOk();
        // Kayıt kendiliğinden değişmez: sonraki ilgisiz değişiklik yeniden uyarmaz, reddedilmez
        $service->update($r->fresh(), ['adults' => 2], $this->user->id);
        $this->assertSame([], $service->takeWarnings());
    }

    /** 2.1: geri almada otelin overbooking kuralı değişmez: kota aşılırken otelde yer de yoksa reddedilir. */
    public function test_reinstate_over_allotment_still_refused_when_the_hotel_is_full(): void
    {
        $block = $this->block();
        $this->pick($block, 1);
        $r = Reservation::where('block_id', $block->id)->firstOrFail();
        app(ReservationService::class)->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id') ?: 1, $this->user->id);
        $this->pick($block, 4);   // 4/4
        // otelin YMF odaları dolu: kalan odalar bireysel kesin rezervasyonlarla satıldı
        $range = [$this->bd->toImmutable(), $this->bd->copy()->addDays(3)->toImmutable()];
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, ...$range);
        for ($i = max(0, ...array_map(fn ($d) => $this->available($d), [0, 1, 2])); $i > 0; $i--) {
            $this->reservation($this->id('pms_room_types', 'YMF'), $this->id('pms_rate_codes', 'BAR'), $this->bd->toDateString(), 3, 'confirmed');
        }
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, ...$range);
        $this->assertLessThanOrEqual(0, $this->available(1), 'otel dolu');
        $this->actingAs($this->user)->post("/reservations/{$r->id}/reinstate")->assertStatus(302)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Overbooking'));
        $this->assertSame(['cancelled', 4], [$r->fresh()->status, (int) $this->inv($block, 1)->picked_up]);
    }

    /** 2.1: kota doluyken erken çıkışın aynı gün geri alınması reddedilmez; geri gelen gecelerde kota uyarısıyla kaydedilir. */
    public function test_undo_early_check_out_over_allotment_warns_and_saves(): void
    {
        $block = $this->block();
        $this->pick($block, 4);   // 4/4
        $r = Reservation::where('block_id', $block->id)->orderBy('id')->firstOrFail();
        $room = (int) DB::table('pms_rooms')->where('property_id', $this->property)->where('room_type_id', $this->id('pms_room_types', 'YMF'))
            ->whereNotIn('id', DB::table('pms_reservations')->whereNotNull('room_id')->whereIn('status', ['in_house', 'confirmed', 'tentative'])->pluck('room_id'))->value('id');
        $yesterday = $this->bd->copy()->subDay()->toDateString();
        // dün gelmiş (blok öncesi gece kotaya girmez), içeride
        DB::table('pms_reservation_nights')->insert(DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->limit(1)
            ->get()->map(fn ($n) => array_merge((array) $n, ['id' => null, 'stay_date' => $yesterday]))->all());
        DB::table('pms_reservations')->where('id', $r->id)->update(['arrival_date' => $yesterday, 'nights' => 4, 'status' => 'in_house', 'room_id' => $room, 'check_in_business_date' => $yesterday]);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['room_id' => $room]);
        DB::table('pms_rooms')->where('id', $room)->update(['fo_status' => 'occupied', 'current_reservation_id' => $r->id]);
        $service = app(ReservationService::class);
        $service->checkOut($r->fresh(), $this->user->id);   // erken çıkış: bugünden sonraki geceler kotaya döner
        $this->assertSame(3, (int) $this->inv($block, 1)->picked_up);
        $this->pick($block, 1);   // 4/4

        $this->actingAs($this->user)->post("/reservations/{$r->id}/undo-check-out")->assertStatus(302)->assertSessionMissing('error')
            ->assertSessionHas('warning', [__('pms.block.stay_over', ['block' => 'QAB', 'dates' => collect([0, 1, 2])->map(fn ($i) => $this->bd->copy()->addDays($i)->format('d.m.Y'))->implode(', ')])]);
        $this->assertSame(['in_house', $this->bd->copy()->addDays(3)->toDateString(), 5], [$r->fresh()->status, $r->fresh()->departure_date->toDateString(), (int) $this->inv($block, 1)->picked_up]);
    }

    /** HATA-109: blok kesinleşince önceden alınmış kesin olmayan üyeler kesinleşir ve müsaitlikten kesin düşülür; veri göçü eski satırları düzeltir. */
    public function test_definite_block_confirms_tentative_members(): void
    {
        $agent = DB::table('pms_profiles')->where('property_id', $this->property)->where('type', 'travel_agent')->value('id');
        $payload = ['code' => 'QAB', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'TEN', 'profile_id' => $agent,
            'start_date' => $this->bd->format('d.m.Y'), 'end_date' => $this->bd->copy()->addDays(3)->format('d.m.Y'), 'cutoff_date' => '',
            'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'), 'source_code_id' => $this->id('pms_source_codes', 'DIR'),
            'rooms' => [$this->id('pms_room_types', 'YMF') => 4]];
        $this->actingAs($this->user)->post('/blocks', $payload)->assertSessionHasNoErrors();
        $block = Block::where('code', 'QAB')->firstOrFail();
        $this->pick($block, 2);
        $sold = fn () => (int) DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('room_type_id', $this->id('pms_room_types', 'YMF'))
            ->where('date', $this->bd->copy()->addDay()->toDateString())->value('sold_definite');
        $this->assertSame(['tentative', 'tentative'], Reservation::where('block_id', $block->id)->pluck('status')->all());
        $before = $sold();

        $this->actingAs($this->user)->put("/blocks/{$block->id}", ['block_status' => 'DEF'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 'confirmed'], Reservation::where('block_id', $block->id)->pluck('status')->all());
        $this->assertSame($before + 2, $sold());
        $this->assertSame(2, DB::table('pms_reservation_status_logs')->whereIn('reservation_id', Reservation::where('block_id', $block->id)->pluck('id'))
            ->where('from_status', 'tentative')->where('to_status', 'confirmed')->count());

        // Veri göçü: eski kesin blokta kalmış kesin olmayan üye düzeltilir
        $r = Reservation::where('block_id', $block->id)->firstOrFail();
        DB::table('pms_reservations')->where('id', $r->id)->update(['status' => 'tentative']);
        app(\App\Domain\Rates\Services\AvailabilityService::class)->rebuild($this->property, $this->bd->toImmutable(), $this->bd->copy()->addDays(3)->toImmutable());
        $this->assertSame($before + 1, $sold());
        (require base_path('database/migrations/2026_12_22_100000_hata109_definite_block_members.php'))->up();
        $this->assertSame('confirmed', $r->fresh()->status);
        $this->assertSame($before + 2, $sold());
    }

    /** HATA-108: alınmış üyesi olan oda tipi bloktan çıkarılamaz; üyesi olmayan tip çıkarılabilir. */
    public function test_room_type_with_members_cannot_be_removed(): void
    {
        $block = $this->block();
        $this->pick($block, 1);
        $payload = ['code' => 'QAB', 'name' => 'QA Grup', 'type' => 'group', 'block_status' => 'DEF', 'profile_id' => $block->profile_id,
            'start_date' => $this->bd->format('d.m.Y'), 'end_date' => $this->bd->copy()->addDays(3)->format('d.m.Y'), 'cutoff_date' => '',
            'rate_code_id' => $block->rate_code_id, 'market_segment_id' => $block->market_segment_id, 'source_code_id' => $block->source_code_id];
        $this->actingAs($this->user)->put("/blocks/{$block->id}", $payload + ['rooms' => [$this->id('pms_room_types', 'ESU') => 2]])
            ->assertSessionHas('error', '1 reservation(s) are picked up in room type YMF; the room type cannot be removed from the block. Move them to another type or cancel them first.');
        $this->assertSame(3, DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $this->id('pms_room_types', 'YMF'))->count());
        // üyesi olmayan ESU çıkarılabilir
        $this->actingAs($this->user)->put("/blocks/{$block->id}", $payload + ['rooms' => [$this->id('pms_room_types', 'YMF') => 4]])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(0, DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $this->id('pms_room_types', 'ESU'))->count());
    }

    /** Düşük (a): opsiyon tarihi geçip kalan odalar bırakıldıktan sonra iptal edilen üyenin odası bloğa değil otele döner. */
    public function test_cancelled_member_after_cutoff_returns_room_to_house(): void
    {
        $block = $this->block(4, ['cutoff_date' => $this->bd->copy()->subDay()->format('d.m.Y')]);
        $this->pick($block, 2, 4, 1);
        app(BlockService::class)->releaseDue($this->property, $this->bd->toDateString());
        $this->assertSame([2, 2], [(int) $this->inv($block, 2)->picked_up, (int) $this->inv($block, 2)->released]);
        $before = $this->available(2);
        $r = Reservation::where('block_id', $block->id)->orderBy('id')->firstOrFail();
        app(ReservationService::class)->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id') ?: 1, $this->user->id);
        $row = $this->inv($block, 2);
        $this->assertSame([1, 3, 0], [(int) $row->picked_up, (int) $row->released, (int) $row->allotted - (int) $row->picked_up - (int) $row->released]);
        $this->assertSame($before + 1, $this->available(2), 'oda otele dönmeli');
    }

    /** Odayı paylaşan iki üye blok kotasından tek oda alır; dolu kotada paylaşımdan ayrılmak ikinci oda demektir ve reddedilir. */
    public function test_shared_members_use_one_room_of_the_allotment(): void
    {
        $block = $this->block();
        $before = $this->available(1);
        $this->pick($block, 2);
        [$a, $b] = Reservation::where('block_id', $block->id)->orderBy('id')->get()->all();
        $service = app(ReservationService::class);
        $service->share($b, $a, $this->user->id);
        $this->assertSame(1, (int) $this->inv($block, 1)->picked_up);
        $this->assertSame($before, $this->available(1), 'boşalan oda bloğa döner');

        // eski sayım (kişi başına) göçle düzelir
        DB::table('pms_block_inventory')->where('block_id', $block->id)->where('picked_up', 1)->update(['picked_up' => 2]);
        (require database_path('migrations/2026_12_28_150000_block_pickup_shared_rooms.php'))->up();
        $this->assertSame(1, (int) $this->inv($block, 1)->picked_up);

        $this->pick($block, 3);
        $this->assertSame(4, (int) $this->inv($block, 1)->picked_up);
        try {
            $service->unshare($b->fresh(), $this->user->id);
            $this->fail('kota aşıldı');
        } catch (\App\Domain\Reservations\Exceptions\ReservationException) {
            $this->assertNotNull($b->fresh()->share_group_id);
        }
    }
}
