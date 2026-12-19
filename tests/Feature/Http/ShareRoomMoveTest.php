<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Inventory\Models\Room;
use App\Models\User;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * HATA-136 (Suite8): paylaşımlı odada oda değişikliği bütün paylaşım grubuna uygulanır — oda planında taşıma, kartta oda değişikliği,
 * oda atamasını kaldırma, oda tipi değişikliği ve içerideki misafirin oda değişimi. Paylaşımcılardan birinde "Oda değiştirilmez" varsa
 * hiçbiri taşınmaz, ileti paylaşımcıyı söyler.
 */
class ShareRoomMoveTest extends DomainTestCase
{
    private ReservationService $svc;

    private Reservation $a;

    private Reservation $b;

    /** @var array<string, int> oda no => id */
    private array $rooms;

    private int $typeA;

    private int $typeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $this->typeA = $this->roomType('SHR', 3);
        $this->typeB = $this->roomType('SHB', 2);
        $this->rooms = DB::table('pms_rooms')->whereIn('room_type_id', [$this->typeA, $this->typeB])->pluck('id', 'number')->map(fn ($v) => (int) $v)->all();
        $rate = $this->rateCode('SHRT');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => null, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 400, 'price_2' => 500]);
        $this->svc = app(ReservationService::class);
        $make = function (string $name, int $adults) use ($rate) {
            $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => $name, 'nationality_code' => 'TR']);

            return $this->svc->create(['property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->typeA, 'rate_code_id' => $rate,
                'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-04', 'adults' => $adults,
                'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
                'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
                'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id')]);
        };
        $this->a = $this->svc->assignRoom($make('Paylaşım, Ayşe', 1), Room::findOrFail($this->rooms['SHR1']));
        $this->b = $make('Paylaşım, Burak', 1);
        $this->svc->share($this->a, $this->b);
    }

    private function room(string $number): Room
    {
        return Room::findOrFail($this->rooms[$number]);
    }

    /** @return array{0: ?int, 1: ?int} */
    private function roomsOf(): array
    {
        return [$this->a->fresh()->room_id, $this->b->fresh()->room_id];
    }

    private function admin(): User
    {
        $u = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $u;
    }

    public function test_rack_move_moves_every_sharer_and_do_not_move_on_a_partner_blocks_it(): void
    {
        $this->assertSame([$this->rooms['SHR1'], $this->rooms['SHR1']], $this->roomsOf());
        $user = $this->admin();
        $post = fn (string $room) => $this->actingAs($user)->post("/room-rack/{$this->a->id}/move", ['room_id' => $this->rooms[$room], 'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-04']);

        $post('SHR2')->assertSessionHas('status');
        $this->assertSame([$this->rooms['SHR2'], $this->rooms['SHR2']], $this->roomsOf());
        $this->assertSame(0, DB::table('pms_reservation_nights')->whereIn('reservation_id', [$this->a->id, $this->b->id])->where('room_id', '<>', $this->rooms['SHR2'])->count());

        // Ortağın "Oda değiştirilmez" işareti taşımayı durdurur (paylaşım bölünmez)
        $this->b->fresh()->update(['is_room_locked' => true]);
        $post('SHR3')->assertSessionHas('error', __('pms.res.err_share_room_locked', ['no' => $this->b->confirmation_number, 'room' => 'SHR2']));
        $this->assertSame([$this->rooms['SHR2'], $this->rooms['SHR2']], $this->roomsOf());
    }

    public function test_card_room_change_unassign_and_room_type_change_apply_to_the_share_group(): void
    {
        // Kartta oda değişikliği (update)
        $this->svc->update($this->a->fresh(), ['room_id' => $this->rooms['SHR3']]);
        $this->assertSame([$this->rooms['SHR3'], $this->rooms['SHR3']], $this->roomsOf());

        // Oda kaldırma: ortak kilitliyse kalkmaz, değilse ikisinden de kalkar
        $this->b->fresh()->update(['is_room_locked' => true]);
        try {
            $this->svc->update($this->a->fresh(), ['room_id' => null]);
            $this->fail('kilitli paylaşımcı');
        } catch (ReservationException $e) {
            $this->assertSame(__('pms.res.err_share_room_locked', ['no' => $this->b->confirmation_number, 'room' => 'SHR3']), $e->getMessage());
        }
        $this->assertSame([$this->rooms['SHR3'], $this->rooms['SHR3']], $this->roomsOf());
        $this->b->fresh()->update(['is_room_locked' => false]);
        $this->svc->update($this->a->fresh(), ['room_id' => null]);
        $this->assertSame([null, null], $this->roomsOf());
        $this->assertSame(0, DB::table('pms_reservation_nights')->whereIn('reservation_id', [$this->a->id, $this->b->id])->whereNotNull('room_id')->count());

        // Oda tipi değişikliği yeni odayla: paylaşımcı da o tipe ve odaya geçer; fiyat oda tipi ana rezervasyondaki gibi yeni tipi izler (HATA-140)
        $this->svc->update($this->a->fresh(), ['room_id' => $this->rooms['SHR1']]);
        $this->assertSame([$this->rooms['SHR1'], $this->rooms['SHR1']], $this->roomsOf());
        $amount = (float) DB::table('pms_reservation_nights')->where('reservation_id', $this->b->id)->sum('amount');
        $this->svc->update($this->a->fresh(), ['room_type_id' => $this->typeB, 'room_id' => $this->rooms['SHB1']]);
        $b = $this->b->fresh();
        $this->assertSame([$this->rooms['SHB1'], $this->rooms['SHB1']], $this->roomsOf());
        $this->assertSame([$this->typeB, $this->typeB], [(int) $b->room_type_id, (int) $b->charge_room_type_id]);
        $this->assertSame([$this->typeB, $this->typeB], [(int) $this->a->fresh()->room_type_id, (int) $this->a->fresh()->charge_room_type_id]);
        $this->assertSame(0, DB::table('pms_reservation_nights')->whereIn('reservation_id', [$this->a->id, $b->id])
            ->where(fn ($q) => $q->where('room_type_id', '<>', $this->typeB)->orWhere('charge_room_type_id', '<>', $this->typeB))->count());   // 8 / 9 farkı kalmaz
        $this->assertSame($amount, (float) DB::table('pms_reservation_nights')->where('reservation_id', $b->id)->sum('amount'));

        // İçerideki paylaşımcı varken oda kaldırılamaz
        $b->update(['status' => 'in_house']);
        try {
            $this->svc->update($this->a->fresh(), ['room_id' => null]);
            $this->fail('içerideki paylaşımcı');
        } catch (ReservationException $e) {
            $this->assertSame(__('pms.res.err_share_inhouse', ['no' => $b->confirmation_number]), $e->getMessage());
        }
        $this->assertSame([$this->rooms['SHB1'], $this->rooms['SHB1']], $this->roomsOf());
    }

    public function test_in_house_room_move_moves_both_sharers_with_move_records(): void
    {
        $this->svc->checkIn($this->a->fresh());
        $this->svc->checkIn($this->b->fresh());
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'room_move')->value('id') ?: null;
        $this->svc->update($this->a->fresh(), ['room_id' => $this->rooms['SHR2'], 'room_move_reason_id' => $reason]);
        $this->assertSame([$this->rooms['SHR2'], $this->rooms['SHR2']], $this->roomsOf());
        $this->assertSame(2, DB::table('pms_reservation_room_moves')->whereIn('reservation_id', [$this->a->id, $this->b->id])->where('to_room_id', $this->rooms['SHR2'])->count());
        $old = DB::table('pms_rooms')->where('id', $this->rooms['SHR1'])->first();
        $this->assertSame(['vacant', 'dirty', null], [$old->fo_status, $old->hk_status, $old->current_reservation_id]);
        $this->assertSame('occupied', DB::table('pms_rooms')->where('id', $this->rooms['SHR2'])->value('fo_status'));
    }

    /**
     * HATA-140, Varsayılan (Suite8): oda planında başka tipteki odaya taşıma oda tipini değiştirmeyi sorar; onaylanınca bütün
     * paylaşımcıların oda tipi odanın tipi olur, fiyat oda tipi, fiyat kodu ve fiyat aynı kalır. Kart ardından kaydedilebilir.
     */
    public function test_rack_move_to_another_room_type_asks_then_changes_the_type_for_every_sharer(): void
    {
        $user = $this->admin();
        $nights = fn () => DB::table('pms_reservation_nights')->whereIn('reservation_id', [$this->a->id, $this->b->id]);
        $amount = (float) $nights()->sum('amount');
        $move = ['room_id' => $this->rooms['SHB1'], 'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-04'];

        // Onaysız: soru, hiçbir şey değişmez
        $this->actingAs($user)->post("/room-rack/{$this->a->id}/move", $move)->assertSessionHas('rack_type_change')->assertSessionMissing('status');
        $this->assertSame([$this->rooms['SHR1'], $this->rooms['SHR1']], $this->roomsOf());
        $this->assertSame($this->typeA, (int) $this->a->fresh()->room_type_id);
        $this->actingAs($user)->withSession(['rack_type_change' => session('rack_type_change')])->get('/room-rack')->assertOk()
            ->assertSee('data-rack-type-change', false)->assertSee(__('pms.res.err_room_type_change', ['room' => 'SHB1', 'type' => 'SHB', 'current' => 'SHR']));

        // Onaylı: ikisi de SHB1'de, oda tipi SHB; fiyat oda tipi SHR ve tutarlar aynı
        $this->actingAs($user)->post("/room-rack/{$this->a->id}/move", $move + ['change_room_type' => 1])->assertSessionHas('status');
        $this->assertSame([$this->rooms['SHB1'], $this->rooms['SHB1']], $this->roomsOf());
        foreach ([$this->a->fresh(), $this->b->fresh()] as $r) {
            $this->assertSame([$this->typeB, $this->typeA, (int) $this->a->rate_code_id], [(int) $r->room_type_id, (int) $r->charge_room_type_id, (int) $r->rate_code_id]);
        }
        $this->assertSame(0, $nights()->where(fn ($q) => $q->where('room_type_id', '<>', $this->typeB)->orWhere('charge_room_type_id', '<>', $this->typeA))->count());
        $this->assertSame($amount, (float) $nights()->sum('amount'));
        $this->assertSame(2, DB::table('pms_audit_logs')->whereIn('auditable_id', [$this->a->id, $this->b->id])->where('action', 'room_type_changed')->count());

        // Kart artık kaydedilir (oda tipi odayla aynı); fiyat oda tipi korunur
        $a = $this->a->fresh();
        $this->actingAs($user)->put("/reservations/{$a->id}", [
            'arrival_date' => '01.12.2026', 'departure_date' => '04.12.2026', 'adults' => $a->adults, 'children' => 0, 'room_type_id' => $a->room_type_id,
            'room_id' => $a->room_id, 'rate_code_id' => $a->rate_code_id, 'reservation_type_id' => $a->reservation_type_id,
            'market_segment_id' => $a->market_segment_id, 'source_code_id' => $a->source_code_id, 'guarantee_type' => 'none',
        ])->assertSessionHasNoErrors();
        $this->assertSame([$this->typeB, $this->typeA], [(int) $a->fresh()->room_type_id, (int) $a->fresh()->charge_room_type_id]);
        $this->assertSame($amount, (float) $nights()->sum('amount'));
    }
}
