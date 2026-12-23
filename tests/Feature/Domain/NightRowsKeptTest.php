<?php

namespace Tests\Feature\Domain;

use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/** HATA-150: Fidelio gecesi yeniden fiyatlanınca yerinde güncellenir (id, legacy_id, gece promosyonları); kalkan gecenin izi kalır. */
class NightRowsKeptTest extends ReservationFixtureTestCase
{
    private int $promo;

    /** 3 gecelik Fidelio rezervasyonu: her gecede kurallı 100 ve kuralsız, Fidelio'da artık olmayan (removed_at) 145 TL Fidelio promosyonu. */
    private function imported(string $from = '2026-12-05', string $to = '2026-12-08', array $extra = []): Reservation
    {
        $r = $this->book($from, $to, $extra);
        $this->promo ??= $this->promotion('FID', ['is_active' => false, 'value' => 0, 'legacy_id' => 'FID']);
        DB::table('pms_reservations')->where('id', $r->id)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9101']);
        foreach (DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->pluck('id') as $i => $night) {
            DB::table('pms_reservation_nights')->where('id', $night)->update(['legacy_id' => (string) (800001 + $i), 'exchange_rate' => 1, 'foreign_amount' => 1000]);
            $row = ['reservation_night_id' => $night, 'promotion_id' => $this->promo];
            DB::table('pms_reservation_night_promotions')->insert($row + ['rule_code' => 'R1', 'rule_name' => 'Kural', 'rule_type' => '1', 'amount' => 100, 'foreign_amount' => 2.5, 'legacy_system' => 'fidelio']);
            DB::table('pms_reservation_night_promotions')->insert($row + ['amount' => 145, 'legacy_system' => 'fidelio', 'removed_at' => '2026-12-01 10:00:00']);
        }

        return $r->fresh();
    }

    private function promotion(string $code, array $extra = []): int
    {
        return DB::table('pms_promotions')->insertGetId($extra + ['property_id' => $this->property, 'code' => $code, 'name' => $code, 'rule_type' => 'percent', 'value' => 10, 'is_active' => true]);
    }

    /** @return array<string, array{int, ?string, float}> tarih => [id, legacy_id, tutar] */
    private function rows(Reservation $r, string $status = 'expected'): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', $status)->orderBy('stay_date')->get()
            ->mapWithKeys(fn ($n) => [substr((string) $n->stay_date, 0, 10) => [(int) $n->id, $n->legacy_id, (float) $n->amount]])->all();
    }

    /** @return list<array{int, int, float, ?string, ?string}> gece id, promosyon satırı id, tutar, kaynak, işaret */
    private function promoRows(Reservation $r): array
    {
        return DB::table('pms_reservation_night_promotions as np')->join('pms_reservation_nights as n', 'n.id', '=', 'np.reservation_night_id')
            ->where('n.reservation_id', $r->id)->orderBy('np.id')->get(['n.id as night', 'np.id', 'np.amount', 'np.legacy_system', 'np.removed_at'])
            ->map(fn ($p) => [(int) $p->night, (int) $p->id, (float) $p->amount, $p->legacy_system, $p->removed_at])->all();
    }

    /** @return list<array<string, mixed>> silinen satır izleri */
    private function traces(Reservation $r): array
    {
        return DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'row_deleted')->orderBy('id')
            ->pluck('old_values')->map(fn ($v) => json_decode($v, true))->all();
    }

    public function test_repricing_updates_continuing_nights_in_place_with_new_price(): void
    {
        $r = $this->imported();
        $before = $this->rows($r);
        $promos = $this->promoRows($r);
        $this->svc->update($r, ['adults' => 1]);
        $after = $this->rows($r);
        $this->assertSame(array_map(fn ($n) => [$n[0], $n[1], 800.0], $before), $after, 'id ve legacy_id kalır, fiyat yeni hesaptan');
        $this->assertSame($promos, $this->promoRows($r));
        $this->assertSame(2400.0, (float) $r->fresh()->total_room_amount, 'Fidelio gece promosyonu toplamı etkilemez');
        $this->assertSame([null], DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->distinct()->pluck('foreign_amount')->all(), 'eski döviz tutarı yeni fiyatla kalmaz');

        // Fiyat kodu, elle fiyat, oda tipi
        $other = $this->rateCode('OTH');
        $type = $this->roomType('SUI', 1);
        DB::table('pms_room_types')->where('id', $type)->update(['max_adults' => 3, 'max_occupancy' => 5]);
        foreach ([[$other, $this->type, 1500], [$other, $type, 1700]] as [$rate, $t, $price]) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $t, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_1' => $price]);
        }
        foreach ([[['rate_code_id' => $other], 1500.0], [['room_type_id' => $type, 'charge_room_type_id' => $type], 1700.0], [['manual_amount' => 900], 900.0]] as [$data, $price]) {
            $this->svc->update($r->fresh(), $data);
            $this->assertSame(array_map(fn ($n) => [$n[0], $n[1], $price], $before), $this->rows($r));
            $this->assertSame($promos, $this->promoRows($r));
        }
        $this->assertSame([], $this->traces($r), 'kalkan gece yok, iz de yok');
    }

    public function test_extending_keeps_and_shortening_traces_removed_nights(): void
    {
        $r = $this->imported();
        $before = $this->rows($r);
        $promos = $this->promoRows($r);
        $this->svc->changeDates($r, '2026-12-05', '2026-12-10');
        $after = $this->rows($r);
        $this->assertSame($before, array_intersect_key($after, $before));
        $this->assertCount(5, $after);
        $this->assertSame($promos, $this->promoRows($r));
        $this->assertSame([], $this->traces($r));
        $this->assertSame([1000.0], DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->whereNotNull('legacy_id')->distinct()->pluck('foreign_amount')->map(fn ($v) => (float) $v)->all(), 'fiyat değişmedi');

        // Kısaltma: 07 (legacy) + 08, 09 (RS PMS geceleri) kalkar; yalnız Fidelio gecesi iz bırakır
        $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-07');
        $this->assertSame(array_slice($before, 0, 2, true), $this->rows($r));
        [$trace] = $this->traces($r);
        $this->assertCount(1, $this->traces($r));
        $this->assertSame(['800003'], array_column($trace['pms_reservation_nights'], 'legacy_id'));
        $this->assertEquals([100, 145], array_column($trace['pms_reservation_night_promotions'], 'amount'));
        $this->assertSame(['R1', null], array_column($trace['pms_reservation_night_promotions'], 'rule_code'));
        $this->assertSame([null, '2026-12-01 10:00:00'], array_column($trace['pms_reservation_night_promotions'], 'removed_at'));

        // Elle fiyatla birlikte tarih değişikliği: kaydırılan konaklamada ortak gece yerinde
        $this->svc->update($r->fresh(), ['arrival_date' => '2026-12-06', 'departure_date' => '2026-12-08', 'manual_amount' => 700]);
        $rows = $this->rows($r);
        $this->assertSame([$before['2026-12-06'][0], '800002', 700.0], $rows['2026-12-06']);
        $this->assertNull($rows['2026-12-07'][1]);
        $this->assertSame(['800001'], array_column($this->traces($r)[1]['pms_reservation_nights'], 'legacy_id'));
        $this->assertCount(2, $this->traces($r));
    }

    public function test_cancel_and_reinstate_keep_nights_and_past_nights_are_traced(): void
    {
        $r = $this->imported();
        $before = $this->rows($r);
        $promos = $this->promoRows($r);
        $this->svc->cancel($r, (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->value('id'));
        $this->assertSame($before, $this->rows($r, 'cancelled'), 'iptalde gece silinmez');
        $this->businessDate('2026-12-06');   // giriş günü geçti: 05.12 gecesi konaklamadan kalkar
        $this->svc->reinstate($r->fresh());
        $this->assertSame(array_slice($before, 1, null, true), $this->rows($r));
        $this->assertSame(array_slice($promos, 2), $this->promoRows($r));
        $this->assertSame(['800001'], array_column($this->traces($r)[0]['pms_reservation_nights'], 'legacy_id'));
    }

    public function test_type_change_reprices_room_sharers_in_place(): void
    {
        $type = $this->roomType('SUI', 1);
        DB::table('pms_room_types')->where('id', $type)->update(['max_adults' => 3, 'max_occupancy' => 5]);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $type, 'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'price_2' => 1700]);
        $a = $this->book('2026-12-05', '2026-12-08');
        $b = $this->imported();
        $this->svc->share($a, $b);
        $this->svc->update($a->fresh(), ['room_type_id' => $type, 'charge_room_type_id' => $type]);
        $this->assertSame(['800001', '800002', '800003'], array_column($this->rows($b), 1));
        $promos = $this->promoRows($b);
        $before = $this->rows($b);
        $room = (string) DB::table('pms_rooms')->where('room_type_id', $type)->value('number');
        $this->assign($a, $room);
        $this->assign($b, $room);
        $this->svc->update($a->fresh(), ['room_type_id' => $this->type, 'charge_room_type_id' => $this->type, 'room_id' => null]);
        $this->assertSame(array_map(fn ($n) => [$n[0], $n[1], 1000.0], $before), $this->rows($b));
        $this->assertSame($promos, $this->promoRows($b));
        $this->assertSame([], $this->traces($b));
    }

    public function test_own_promotion_is_renewed_next_to_fidelio_rows(): void
    {
        $r = $this->imported();
        $fidelio = $this->promoRows($r);
        $own = $this->promotion('P10');
        $rows = fn (int $promo) => DB::table('pms_reservation_night_promotions as np')->join('pms_reservation_nights as n', 'n.id', '=', 'np.reservation_night_id')
            ->where('n.reservation_id', $r->id)->where('np.promotion_id', $promo)->orderBy('np.id')->pluck('np.amount')->map(fn ($v) => (float) $v)->all();
        $this->svc->update($r, ['promotion_id' => $own]);
        $this->assertSame([[100.0, 100.0, 100.0], 2700.0], [$rows($own), (float) $r->fresh()->total_room_amount]);
        $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-09');   // aynı indirim: satır çoğalmaz
        $this->assertCount(4, $rows($own));
        $this->svc->update($r->fresh(), ['adults' => 1]);
        $this->assertSame([80.0, 80.0, 80.0, 80.0], $rows($own));
        $this->svc->update($r->fresh(), ['promotion_id' => null]);
        $this->assertSame([[], 3200.0], [$rows($own), (float) $r->fresh()->total_room_amount]);
        $this->assertSame($fidelio, $this->promoRows($r));
    }

    public function test_posted_nights_and_nights_linked_to_postings_keep_their_behaviour(): void
    {
        $r = $this->imported();
        $ids = array_column($this->rows($r), 0);
        DB::table('pms_reservation_nights')->where('id', $ids[0])->update(['status' => 'posted']);
        $folio = DB::table('pms_folios')->insertGetId(['property_id' => $this->property, 'reservation_id' => $r->id, 'folio_number' => 'F1', 'window' => 1, 'status' => 'open', 'opened_business_date' => '2026-12-01']);
        $user = $this->user()->id;
        DB::table('pms_postings')->insert(['property_id' => $this->property, 'folio_id' => $folio, 'reservation_id' => $r->id, 'reservation_night_id' => $ids[2],
            'business_date' => '2026-12-01', 'transaction_code_id' => $this->code('100'), 'quantity' => 1, 'unit_price' => 0, 'amount' => 0, 'net_amount' => 0, 'tax_amount' => 0,
            'source' => 'advance_bill', 'kind' => 'charge', 'description' => 'Oda', 'posted_by' => $user, 'created_at' => now()]);
        $posted = (array) DB::table('pms_reservation_nights')->where('id', $ids[0])->first();
        $this->svc->update($r, ['adults' => 1]);
        $this->assertSame($posted, (array) DB::table('pms_reservation_nights')->where('id', $ids[0])->first());
        $this->svc->changeDates($r->fresh(), '2026-12-05', '2026-12-07');
        $this->assertSame([$ids[2]], array_column($this->rows($r, 'cancelled'), 0), 'mali kayıt bağlı gece silinmez, iptal kalır');
        $this->assertCount(6, $this->promoRows($r));
        $this->assertSame([], $this->traces($r));
    }
}
