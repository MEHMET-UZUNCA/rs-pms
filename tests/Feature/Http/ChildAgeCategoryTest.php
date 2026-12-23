<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ChildCategories;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** Çocuk yaş kategorileri (Fidelio CA1 / CA2 / CA3 / Other CA): kart, fiyat, öneri, kopyalama ve sorgu ekranları. */
class ChildAgeCategoryTest extends ReservationFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pms_rate_amounts')->update(['child_band_1' => 0, 'child_band_2' => 300, 'child_band_3' => 500]);
    }

    /** @return list<int> CA1, CA2, CA3, Other CA, toplam çocuk */
    private function counts(Reservation $r): array
    {
        $r = $r->fresh();

        return [(int) $r->child_band_1, (int) $r->child_band_2, (int) $r->child_band_3, (int) $r->child_other, (int) $r->children];
    }

    private function save(Reservation $r, array $x = []): void
    {
        $this->put(route('reservations.update', $r), $this->cardPayload($r->fresh(), $x))->assertSessionHasNoErrors()->assertRedirect();
    }

    /** Fidelio'dan aktarılmış gibi: Other CA dolu. */
    private function withOther(int $other = 1): Reservation
    {
        $r = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [2 => 1]]);
        DB::table('pms_reservations')->where('id', $r->id)->update(['child_other' => $other, 'children' => 1 + $other]);
        DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['child_other' => $other, 'children' => 1 + $other]);

        return $r->fresh();
    }

    public function test_imported_other_children_survive_card_save_date_and_price_changes(): void
    {
        $r = $this->withOther();
        $this->actingAs($this->user());
        $nights = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '<>', 'cancelled')->distinct()
            ->get(['children', 'child_band_2', 'child_other'])->map(fn ($n) => array_map('intval', array_values((array) $n)))->all();

        $this->save($r, ['guest_comments' => 'x']);
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($r));
        $this->save($r, ['departure_date' => '08.12.2026']);
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($r));
        $this->assertSame([[2, 1, 1]], $nights());
        $this->save($r, ['adults' => 1]);
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($r));
        $this->assertSame([[2, 1, 1]], $nights());
        $this->assertEquals(3 * 1100, $r->fresh()->total_room_amount);   // Other CA ücretsiz

        $this->svc->cancel($r->fresh(), (int) DB::table('pms_reason_codes')->value('id'));
        $this->svc->reinstate($r->fresh());
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($r));
        $this->assertSame([[2, 1, 1]], $nights());
    }

    public function test_children_without_a_category_are_kept_as_other(): void
    {
        $r = $this->book('2026-12-05', '2026-12-07');
        DB::table('pms_reservations')->where('id', $r->id)->update(['children' => 2]);   // eski kayıt: dağılım yok
        $this->actingAs($this->user());
        $this->save($r, ['departure_date' => '08.12.2026']);
        $this->assertSame(2, $this->counts($r)[4]);
        $this->save($r, ['adults' => 1]);
        $this->assertSame(2, (int) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->max('children'));
        $this->get(route('reservations.edit', $r))->assertOk()->assertSee('data-child-total>2<', false);
    }

    public function test_card_saves_each_category_with_its_own_price(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [1 => 2]]);
        $this->assertEquals(2000, $r->total_room_amount);
        // Aynı toplam, başka dağılım: fiyat yeniden hesaplanır
        $this->save($r, ['child_band_1' => 0, 'child_band_2' => 1, 'child_band_3' => 1, 'child_other' => 0]);
        $this->assertSame([0, 1, 1, 0, 2], $this->counts($r));
        $this->assertEquals(2 * 1800, $r->fresh()->total_room_amount);
        $this->save($r, ['child_band_1' => 0, 'child_band_2' => 1, 'child_band_3' => 0, 'child_other' => 1]);
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($r));
        $this->assertEquals(2 * 1300, $r->fresh()->total_room_amount);
        $this->put(route('reservations.update', $r), $this->cardPayload($r->fresh(), ['child_band_1' => 15, 'child_band_2' => 15]))->assertSessionHasErrors('children');

        $this->get(route('reservations.edit', $r))->assertOk()->assertSee('name="child_band_1"', false)->assertSee('name="child_band_3"', false)
            ->assertSee('name="child_other"', false)->assertSee('Child')->assertSee('3–12')->assertSee('No rate is defined');
    }

    public function test_new_reservation_saves_categories_and_old_requests_still_work(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-05', '2026-12-07');
        $new = ['profile_id' => $r->profile_id, 'arrival_date' => '10.12.2026', 'departure_date' => '11.12.2026', 'room_id' => null];
        $this->post(route('reservations.store'), $this->cardPayload($r, $new + ['child_band_1' => 1, 'child_band_3' => 1, 'child_other' => 1]))->assertSessionHasNoErrors();
        $a = Reservation::query()->latest('id')->first();
        $this->assertSame([1, 0, 1, 1, 3], $this->counts($a));
        $this->assertEquals(1500, $a->total_room_amount);
        $this->post(route('reservations.store'), $this->cardPayload($r, $new + ['children' => 2]))->assertSessionHasNoErrors();   // yalnız sayı
        $this->assertSame([2, 0, 0, 0, 2], $this->counts(Reservation::query()->latest('id')->first()));

        // Kopyalama dağılımı da getirir; sorgu ekranından gelen kategori kartta dolu gelir
        $value = fn (string $name, int $n) => 'name="'.$name.'" type="number" min="0" max="20" value="'.$n.'"';
        $this->get('/reservations/new?copy='.$a->id)->assertOk()->assertSee($value('child_band_1', 1), false)->assertSee($value('child_band_3', 1), false)->assertSee($value('child_other', 1), false);
        $this->get('/reservations/new?child_band_2=2')->assertOk()->assertSee($value('child_band_2', 2), false);
        $this->get('/reservations/new?children=2')->assertOk()->assertSee($value('child_band_1', 2), false);
    }

    public function test_inactive_category_is_shown_only_when_used(): void
    {
        DB::table('pms_child_age_bands')->where('property_id', $this->property)->where('band', 3)->update(['is_active' => false]);
        $this->actingAs($this->user());
        $empty = $this->book('2026-12-05', '2026-12-07');
        $used = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [3 => 1]]);
        $this->get(route('reservations.edit', $empty))->assertOk()->assertDontSee('name="child_band_3"', false);
        $this->get(route('reservations.edit', $used))->assertOk()->assertSee('name="child_band_3"', false);
        $this->save($empty, ['child_band_1' => 1, 'child_band_2' => 0, 'child_other' => 0]);
        $this->assertSame([1, 0, 0, 0, 1], $this->counts($empty));
    }

    public function test_birth_dates_suggest_categories_at_arrival_without_overwriting(): void
    {
        $r = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [1 => 2]]);
        $guest = function (?string $birth) use ($r) {
            $id = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Refakatçi', 'birth_date' => $birth]);
            DB::table('pms_reservation_guests')->insert(['reservation_id' => $r->id, 'profile_id' => $id, 'role' => 'child', 'created_at' => now(), 'updated_at' => now()]);
        };
        $this->actingAs($this->user());
        $this->get(route('reservations.edit', $r))->assertOk()->assertDontSee('data-child-suggest', false);
        $guest(null);
        $guest('1980-01-01');   // yetişkin
        $this->get(route('reservations.edit', $r))->assertOk()->assertDontSee('data-child-suggest', false);
        $guest('2013-12-05');   // geliş günü 13 yaşında: CA3 (iş günü 12)
        $this->get(route('reservations.edit', $r))->assertOk()->assertSee('data-child-suggest', false)
            ->assertSee(e('{"child_band_1":1,"child_band_2":0,"child_band_3":1,"child_other":0}'), false);
        $this->save($r, ['guest_comments' => 'y']);
        $this->assertSame([2, 0, 0, 0, 2], $this->counts($r));   // kendiliğinden değişmez
        $this->save($r, ['child_band_1' => 1, 'child_band_2' => 0, 'child_band_3' => 1, 'child_other' => 0]);
        $this->get(route('reservations.edit', $r))->assertOk()->assertDontSee('data-child-suggest', false);
    }

    public function test_typed_companion_age_feeds_the_suggestion_when_there_is_no_birth_date(): void
    {
        $guest = function (Reservation $r, ?string $birth, ?int $age, string $role = 'child') {
            $id = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Refakatçi', 'birth_date' => $birth]);
            DB::table('pms_reservation_guests')->insert(['reservation_id' => $r->id, 'profile_id' => $id, 'role' => $role, 'age' => $age, 'created_at' => now(), 'updated_at' => now()]);
        };
        $suggest = fn (Reservation $r) => ($s = ChildCategories::suggest($r->fresh())) ? array_values($s) : null;

        $r = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [1 => 2]]);
        $guest($r, null, 13);   // yalnız yaş: CA3
        $this->assertSame([1, 0, 1, 0], $suggest($r));
        $this->actingAs($this->user());
        $this->get(route('reservations.edit', $r))->assertOk()->assertSee(e('{"child_band_1":1,"child_band_2":0,"child_band_3":1,"child_other":0}'), false);
        $guest($r, '2020-12-01', 13);   // ikisi de var: doğum tarihi üstün (6 yaş, CA2) ve kişi bir kez sayılır
        $this->assertSame([0, 1, 1, 0], $suggest($r));

        $b = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [1 => 1]]);
        $guest($b, null, 18, 'accompanying');   // 18 ve üstü yetişkin
        $guest($b, '1980-01-01', 5, 'accompanying');   // doğum tarihi yetişkin: elle yaş kullanılmaz
        $this->assertNull($suggest($b));
        DB::table('pms_child_age_bands')->where('property_id', $this->property)->where('band', 3)->update(['age_to' => 20]);
        $this->assertNull($suggest($b));   // kategori aralığı 18'i kapsasa da
        DB::table('pms_child_age_bands')->where('property_id', $this->property)->where('band', 1)->update(['age_from' => 1]);
        $guest($b, null, 0);   // 0 yaş "boş" değildir; kategorisi yoksa Other CA
        $this->assertSame([0, 0, 0, 1], $suggest($b));
    }

    public function test_sharer_keeps_other_children_when_the_room_type_changes(): void
    {
        $type = $this->roomType('SUI', 1);
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $this->rate, 'room_type_id' => $type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 900, 'price_2' => 1500, 'child_band_2' => 100]);
        $a = $this->book('2026-12-05', '2026-12-07');
        $b = $this->withOther();
        $this->svc->share($a, $b);
        $this->svc->update($a->fresh(), ['room_type_id' => $type]);
        $this->assertSame([0, 1, 0, 1, 2], $this->counts($b));
        $night = DB::table('pms_reservation_nights')->where('reservation_id', $b->id)->where('status', 'expected')->first();
        $this->assertSame([$type, 2, 1], [(int) $night->room_type_id, (int) $night->children, (int) $night->child_other]);
    }

    public function test_price_queries_use_the_categories(): void
    {
        $this->actingAs($this->user());
        $q = '?arrival=05.12.2026&nights=2&adults=2&rate='.$this->rate;
        $this->get('/quick-reservation'.$q.'&child_band_2=1&child_other=1')->assertOk()->assertSee('2.600,00')->assertSee('child_band_2=1', false)->assertSee('child_other=1', false);
        $this->get('/quick-reservation'.$q.'&children=1')->assertOk()->assertSee('2.000,00');
        // TR arayüzde Other CA sütunu Türkçe (Fidelio adı ipucunda)
        auth()->user()->forceFill(['locale' => 'tr'])->save();
        $this->get('/quick-reservation'.$q)->assertOk()->assertSee('<span class="field-label">Diğer çocuk</span>', false)->assertSee('Fidelio Other CA', false);
        auth()->user()->forceFill(['locale' => 'en'])->save();
        $this->get(route('reservations.rate-query').$q.'&child_band_3=1')->assertOk()->assertSee('3.000,00')->assertSee('child_band_3=1', false);
        // Kişi sınırı toplam çocukla (Other CA dahil)
        $this->get('/quick-reservation'.$q.'&child_band_2=1&child_other=3')->assertOk()->assertSee(__('pms.quickres.too_many'));
    }

    /**
     * "Free of charge" kategori: çocuk kişi sayısına girer, fiyat satırında tutarı olsa da ücretlenmez (kart, yeni kayıt, fiyat sorgusu,
     * hızlı rezervasyon; hepsi RateCalculator). Aktarılmış gece tutarı değişmez; fiyat satırında "uygulanmaz" ipucu.
     */
    public function test_free_of_charge_category_is_not_priced(): void
    {
        $this->actingAs($admin = $this->user());
        $imported = $this->book('2026-12-05', '2026-12-07', ['child_bands' => [2 => 1]]);
        $this->assertEquals(2 * 1300, $imported->total_room_amount);
        DB::table('pms_child_age_bands')->where('property_id', $this->property)->where('band', 2)->update(['free_of_charge' => true]);

        // yeni kayıt ve kart
        $r = $this->book('2026-12-10', '2026-12-12', ['child_bands' => [2 => 1, 3 => 1]]);
        $this->assertEquals(2 * 1500, $r->total_room_amount, 'CA2 ücretsiz, CA3 500');
        $this->save($r, ['child_band_2' => 2, 'child_band_3' => 0]);
        $this->assertEquals(2 * 1000, $r->fresh()->total_room_amount);
        $this->assertSame([0, 2, 0, 0, 2], $this->counts($r));

        // fiyat sorgusu ve hızlı rezervasyon
        $q = '?arrival=05.12.2026&nights=2&adults=2&rate='.$this->rate;
        $this->get('/quick-reservation'.$q.'&child_band_2=1')->assertOk()->assertSee('2.000,00');
        $this->get(route('reservations.rate-query').$q.'&child_band_2=1&child_band_3=1')->assertOk()->assertSee('3.000,00');

        // önceden fiyatlanmış (aktarılmış) gece tutarı değişmez
        $this->save($imported, ['guest_comments' => 'x']);
        $this->assertEquals(2 * 1300, $imported->fresh()->total_room_amount);

        // fiyat satırında ipucu
        $detail = DB::table('pms_rate_amounts')->where('rate_code_id', $this->rate)->value('id');
        $this->actingAs($admin)->get(route('setup.rates.details.edit', [$this->rate, $detail]))->assertOk()
            ->assertSee('data-free-band="2"', false)->assertSee(__('pms.rates.free_band_hint'))->assertDontSee('data-free-band="3"', false);
    }
}
