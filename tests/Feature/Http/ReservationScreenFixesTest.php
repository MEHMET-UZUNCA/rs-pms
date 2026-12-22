<?php

namespace Tests\Feature\Http;

use App\Domain\Inventory\Models\Room;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/**
 * Ekran görüntüsü turunda bulunan küçük hatalar (birleşik 9b8c04c): hatayla geri dönen formda tarih yazılan biçimde kalır, oda listesi
 * seçilen tarihlerde atanmış odayı "atanmış" gösterir ve seçtirmez, profiller ipucu kimlik numarası için "şifreli" demez.
 */
class ReservationScreenFixesTest extends ReservationFixtureTestCase
{
    public function test_dates_come_back_as_typed_after_a_rejected_save(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-05', '2026-12-07');
        $room = (int) DB::table('pms_rooms')->where('room_type_id', $this->type)->orderBy('number')->value('id');
        $this->svc->assignRoom($r, Room::findOrFail($room));

        // sunucu reddi (oda başka rezervasyona atanmış)
        $this->post(route('reservations.store'), $this->cardPayload($r, ['arrival_date' => '05.12.2026', 'departure_date' => '06.12.2026', 'room_id' => $room]))
            ->assertSessionHasErrors('reservation');
        $this->assertSame(['05.12.2026', '06.12.2026'], [session()->getOldInput('arrival_date'), session()->getOldInput('departure_date')]);
        $this->get(route('reservations.create'))->assertSee('value="05.12.2026"', false)->assertDontSee('value="2026-12-05"', false);

        // doğrulama hatası (çıkış girişten önce) ve çözülemeyen tarih
        $this->post(route('reservations.store'), $this->cardPayload($r, ['arrival_date' => '21.12.2026', 'departure_date' => '20.12.2026', 'room_id' => null]))
            ->assertSessionHasErrors('departure_date');
        $this->assertSame('21.12.2026', session()->getOldInput('arrival_date'));
        $this->post(route('reservations.store'), $this->cardPayload($r, ['arrival_date' => '31.02.2026', 'room_id' => null]))->assertSessionHasErrors();
        $this->assertSame('31.02.2026', session()->getOldInput('arrival_date'));
    }

    public function test_room_list_marks_rooms_assigned_on_the_chosen_dates(): void
    {
        $this->actingAs($this->user());
        $r = $this->book('2026-12-05', '2026-12-07');
        $rooms = DB::table('pms_rooms')->where('room_type_id', $this->type)->orderBy('number')->limit(2)->get(['id', 'number']);
        $this->svc->assignRoom($r, Room::findOrFail($rooms[0]->id));
        $no = $r->fresh()->confirmation_number;
        $option = fn (string $html, int $id) => preg_match('/<option value="'.$id.'"[^>]*>[^<]*<\/option>/', $html, $m) ? $m[0] : '';

        $html = $this->get('/reservations/new?arrival=06.12.2026&departure=08.12.2026&room_type='.$this->type)->assertOk()->getContent();
        $this->assertStringContainsString('disabled', $option($html, $rooms[0]->id));
        $this->assertStringContainsString(__('pms.card.room_assigned', ['no' => $no]), $option($html, $rooms[0]->id));
        $this->assertStringContainsString('data-booked', $option($html, $rooms[0]->id));   // tarih değişince ekranda yeniden süzülür
        $this->assertStringNotContainsString('disabled', $option($html, $rooms[1]->id));

        // çıkış günü boşalır: 07.12 gelişte atanmış değil
        $html = $this->get('/reservations/new?arrival=07.12.2026&departure=08.12.2026&room_type='.$this->type)->getContent();
        $this->assertStringNotContainsString('disabled', $option($html, $rooms[0]->id));
        // kendi kartında kendi odası seçilebilir
        $html = $this->get(route('reservations.edit', $r))->getContent();
        $this->assertStringNotContainsString('disabled', $option($html, $rooms[0]->id));
    }

    public function test_profiles_hint_does_not_claim_encryption(): void
    {
        foreach (['tr', 'en'] as $locale) {
            $this->assertStringNotContainsString($locale === 'tr' ? 'şifreli' : 'encrypted', __('pms.companion.hint', [], $locale));
        }
    }
}
