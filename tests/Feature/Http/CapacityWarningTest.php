<?php

namespace Tests\Feature\Http;

use App\Domain\Inventory\Models\Room;
use App\Domain\Inventory\Models\RoomType;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/**
 * SORU-36: oda tipi kapasitesi aşılınca rezervasyon ekranı uyarır ama kaydeder. Tek kural RoomType::exceeded (Web API aynı kuralla reddeder);
 * uyarı oda tipini, izin verileni ve girileni söyler, kişi sayısı / oda tipi değişmeyen kayıtta tekrar çıkmaz, aktarım / eşitleme uyarmaz.
 * Fikstür oda tipi DBL: en çok 3 yetişkin, 3 çocuk, 5 kişi.
 */
class CapacityWarningTest extends ReservationFixtureTestCase
{
    public function test_card_warns_but_saves_and_does_not_repeat(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-05', '2026-12-07');
        $warn = fn (string $kind, int $allowed, int $given) => __('pms.res.capacity_'.$kind, ['type' => 'DBL', 'allowed' => $allowed, 'given' => $given]);

        // yeni kayıt: 4 yetişkin → kaydedilir, uyarı
        $this->post(route('reservations.store'), $this->cardPayload($r, ['arrival_date' => '10.12.2026', 'departure_date' => '11.12.2026', 'room_id' => null, 'adults' => 4, 'children' => 0]))
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn ($s) => in_array($warn('adults', 3, 4), $s, true));
        $a = Reservation::query()->latest('id')->first();
        $this->assertSame(4, (int) $a->adults);

        // kişi sayısı değişmeyen kayıtta tekrar çıkmaz
        $this->put(route('reservations.update', $a), $this->cardPayload($a->fresh(), ['adults' => 4, 'children' => 0]))
            ->assertSessionHasNoErrors()->assertSessionHas('status')->assertSessionHas('warning', []);

        // ayrı sarı kutu: yeşil kutuda uyarı yok
        $html = $this->followingRedirects()->put(route('reservations.update', $a), $this->cardPayload($a->fresh(), ['adults' => 4, 'children' => 1]))->assertOk()->getContent();
        preg_match('/<div class="flash flash-ok"[^>]*>(.*?)<\/div>/s', $html, $ok);
        preg_match('/<div class="flash flash-warn"[^>]*>(.*?)<\/div>/s', $html, $box);
        $this->assertStringNotContainsString('Capacity', $ok[1] ?? '');
        $this->assertStringContainsString($warn('adults', 3, 4), html_entity_decode($box[1] ?? ''));

        // çocuk sınırı ve toplam sınırı (kart)
        $this->put(route('reservations.update', $a), $this->cardPayload($a->fresh(), ['adults' => 1, 'children' => 4]))
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn ($s) => in_array($warn('children', 3, 4), $s, true));
        $this->put(route('reservations.update', $a), $this->cardPayload($a->fresh(), ['adults' => 3, 'children' => 3]))
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn ($s) => in_array($warn('total', 5, 6), $s, true));
        $this->assertSame([3, 3], [(int) $a->fresh()->adults, (int) $a->fresh()->children]);

        // sığan kayıtta uyarı yok
        $this->put(route('reservations.update', $a), $this->cardPayload($a->fresh(), ['adults' => 2, 'children' => 0]))
            ->assertSessionHas('status')->assertSessionHas('warning', []);
    }

    public function test_room_type_change_warns_and_import_does_not(): void
    {
        $sgl = $this->roomType('SGL', 1);
        DB::table('pms_room_types')->where('id', $sgl)->update(['max_adults' => 1, 'max_children' => 0, 'max_occupancy' => 1]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $sgl, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31',
            'price_1' => 600, 'price_2' => 700]);
        $r = $this->book('2026-12-05', '2026-12-07');
        $this->svc->takeWarnings();
        $this->svc->assignRoom($r, Room::query()->where('room_type_id', $sgl)->firstOrFail(), changeType: true);
        $this->assertContains(__('pms.res.capacity_adults', ['type' => 'SGL', 'allowed' => 1, 'given' => 2]), $this->svc->takeWarnings());
        $this->assertSame($sgl, (int) $r->fresh()->room_type_id);

        // Fidelio aktarımı / eşitleme: uyarı yok
        SyncContext::run('fidelio', fn () => $this->book('2026-12-10', '2026-12-11', ['room_type_id' => $sgl]));
        $this->assertSame([], $this->svc->takeWarnings());
    }

    public function test_single_rule_is_shared_with_quick_reservation_and_web_api(): void
    {
        $type = DB::table('pms_room_types')->where('id', $this->type)->first();
        $this->assertNull(RoomType::exceeded($type, 3, 2));
        $this->assertSame(['adults', 3, 4], RoomType::exceeded($type, 4, 0));
        $this->assertSame(['children', 3, 4], RoomType::exceeded($type, 1, 4));
        $this->assertSame(['total', 5, 6], RoomType::exceeded($type, 3, 3));
        $this->assertFalse(RoomType::query()->findOrFail($this->type)->fits(1, 4));   // Web API reddi aynı kural (çocuk sınırı)
        $noChildLimit = (object) ['max_adults' => 2, 'max_children' => 0, 'max_occupancy' => 4];
        $this->assertNull(RoomType::exceeded($noChildLimit, 2, 2));   // 0: ayrı çocuk sınırı yok

        $this->actingAs($this->user());
        $html = $this->get('/quick-reservation?arrival=05.12.2026&nights=1&adults=1&children=4')->assertOk()->getContent();
        $this->assertStringContainsString(__('pms.quickres.too_many'), $html);
    }
}
