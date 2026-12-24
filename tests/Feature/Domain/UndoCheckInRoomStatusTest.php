<?php

namespace Tests\Feature\Domain;

use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Support\Facades\DB;

/** Suite8 Undo Check In → "Select room status": oda durumu seçimi, hazır seçim, paylaşım ve eşitleme. */
class UndoCheckInRoomStatusTest extends ReservationFixtureTestCase
{
    private function hk(string $room = 'DBL1'): string
    {
        return $this->room($room)->hk_status;
    }

    private function setHk(string $status, string $room = 'DBL1'): void
    {
        DB::table('pms_rooms')->where('id', $this->room($room)->id)->update(['hk_status' => $status]);
    }

    private function in(): Reservation
    {
        return $this->checkIn($this->book('2026-12-01', '2026-12-03'), 'DBL1')->fresh();
    }

    /** @return array{0: Reservation, 1: Reservation} aynı odada paylaşan, ikisi de içeride; oda girişten önce clean */
    private function sharers(): array
    {
        $this->setHk('clean');
        $a = $this->in();
        $b = $this->book('2026-12-01', '2026-12-03');
        $this->svc->share($b, $a);
        $this->travel(2)->minutes();
        $b = $this->svc->checkIn($b->fresh())->fresh();
        $this->assertSame([$a->room_id, 'dirty'], [$b->room_id, $this->hk()]);

        return [$a, $b];
    }

    /** Girişten önce clean, giriş dirty, geri al clean, ikinci giriş uyarısız. */
    public function test_undo_restores_the_status_before_check_in_and_second_check_in_is_not_warned(): void
    {
        $r = $this->assign($this->book('2026-12-01', '2026-12-03'), 'DBL1');
        foreach (['clean', 'inspected'] as $status) {
            $this->setHk($status);
            $r = $this->svc->checkIn($r->fresh())->fresh();
            $this->assertSame('dirty', $this->hk());
            $this->svc->undoCheckIn($r);
            $this->assertSame([$status, 'vacant'], [$this->hk(), $this->room('DBL1')->fo_status]);
            $logs = DB::table('pms_room_status_logs')->where('room_id', $this->room('DBL1')->id)->where('field', 'hk_status')->orderByDesc('id')->limit(2)->get();
            $this->assertSame([['undo_check_in', 'dirty', $status], ['check_in', $status, 'dirty']], $logs->map(fn ($l) => [$l->source, $l->from_value, $l->to_value])->all());
            $audit = DB::table('pms_audit_logs')->where('action', 'undo_check_in_room_status')->where('auditable_id', $r->id)->orderByDesc('id')->first();
            $this->assertStringContainsString($status, (string) $audit?->new_values);
            $this->assertSame('in_house', $this->svc->checkIn($r->fresh())->status);   // DirtyRoomException yok
            $this->svc->undoCheckIn($r->fresh());
        }
    }

    public function test_status_changed_after_check_in_is_kept(): void
    {
        $this->setHk('clean');
        $r = $this->in();
        app(HousekeepingService::class)->setStatus($this->property, [$r->room_id], (string) DB::table('pms_hk_status_codes')->where('property_id', $this->property)->where('maps_to', 'pickup')->value('code'), null);
        $this->svc->undoCheckIn($r);
        $this->assertSame('pickup', $this->hk());

        // günlük tutmayan bir işlem aynı değeri yeniden yazdıysa da (ör. gece kapanışı) bugünkü durum kalır
        $this->setHk('clean');
        $r = $this->svc->checkIn($r->fresh())->fresh();
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status_changed_at' => now()->addMinute()]);
        $this->svc->undoCheckIn($r);
        $this->assertSame('dirty', $this->hk());
    }

    public function test_window_offers_statuses_and_selected_status_is_applied(): void
    {
        $this->setHk('clean');
        $r = $this->in();
        $html = $this->actingAs($this->user())->get(route('reservations.undo-check-in-form', $r))->assertOk()->getContent();
        foreach (['clean', 'inspected', 'dirty', 'pickup'] as $s) {
            $this->assertStringContainsString('value="'.$s.'"', $html);
        }
        $this->assertMatchesRegularExpression('/value="clean"[^>]*checked/', $html);
        $this->assertSame(1, substr_count($html, 'checked'));

        $this->post(route('reservations.undo-check-in', $r), ['room_status' => 'xx'])->assertSessionHasErrors('room_status');
        $this->assertSame('in_house', $r->fresh()->status);
        $this->post(route('reservations.undo-check-in', $r), ['room_status' => 'pickup'])->assertSessionHas('status');
        $this->assertSame(['confirmed', 'pickup'], [$r->fresh()->status, $this->hk()]);
        $this->get(route('reservations.undo-check-in-form', $r))->assertOk()->assertSee(__('pms.res.err_undo_day'))->assertDontSee('name="room_status"', false);
    }

    public function test_status_not_valid_for_the_room_is_refused(): void
    {
        ReservationOptions::save($this->property, ['inspection_checklist' => 'required'], null);
        DB::table('pms_checklist_templates')->insert(['property_id' => $this->property, 'key' => 'inspection', 'code' => 'GEN', 'name' => 'T', 'is_active' => true]);
        $this->setHk('clean');
        $r = $this->in();
        $this->assertRefused(fn () => $this->svc->undoCheckIn($r, null, 'inspected'), __('pms.res.err_undo_room_status'));
        $this->assertSame(['in_house', 'dirty'], [$r->fresh()->status, $this->hk()]);

        // kapatılmış housekeeping kodu da seçilemez
        DB::table('pms_hk_status_codes')->where('property_id', $this->property)->where('maps_to', 'pickup')->update(['is_active' => false]);
        $this->assertRefused(fn () => $this->svc->undoCheckIn($r->fresh(), null, 'pickup'), __('pms.res.err_undo_room_status'));

        // oda girişten önce Inspected ise kontrol listesi yeniden istenmez
        $this->svc->undoCheckIn($r->fresh());
        $this->setHk('inspected');
        $this->svc->undoCheckIn($this->svc->checkIn($r->fresh())->fresh());
        $this->assertSame('inspected', $this->hk());
    }

    /** İçeride başka paylaşan varken sorulmaz, değişmez; son paylaşan da geri alınınca (iki sırada da) oda ilk girişten önceki durumuna döner. */
    public function test_shared_room_is_not_asked_until_the_last_sharer_is_undone(): void
    {
        [$a, $b] = $this->sharers();
        $this->actingAs($this->user())->get(route('reservations.undo-check-in-form', $b))->assertOk()
            ->assertSee(__('pms.res.undo_room_shared'))->assertDontSee('name="room_status"', false);
        $this->svc->undoCheckIn($b, null, 'clean');
        $this->assertSame(['dirty', 'occupied', $a->id], [$this->hk(), $this->room('DBL1')->fo_status, (int) $this->room('DBL1')->current_reservation_id]);
        $this->svc->undoCheckIn($a->fresh());
        $this->assertSame(['clean', 'vacant'], [$this->hk(), $this->room('DBL1')->fo_status]);
    }

    public function test_first_sharer_undone_first_still_returns_the_original_status(): void
    {
        [$a, $b] = $this->sharers();
        $this->svc->undoCheckIn($a);
        $this->assertSame(['dirty', $b->id], [$this->hk(), (int) $this->room('DBL1')->current_reservation_id]);
        $this->svc->undoCheckIn($b->fresh());
        $this->assertSame(['clean', 'vacant'], [$this->hk(), $this->room('DBL1')->fo_status]);
    }

    /** Odayı boşken kirli bırakan seçimden sonra giren paylaşanın girişinden önceki durum kirlidir. */
    public function test_sharer_entering_a_room_left_dirty_returns_to_dirty(): void
    {
        [$a, $b] = $this->sharers();
        $this->svc->undoCheckIn($b);
        $this->svc->undoCheckIn($a->fresh(), null, 'dirty');
        $this->travel(2)->minutes();
        $this->svc->checkIn($b->fresh(), null, true);
        $this->svc->undoCheckIn($b->fresh());
        $this->assertSame('dirty', $this->hk());
    }

    public function test_sync_does_not_change_the_room_status(): void
    {
        $this->setHk('clean');
        $r = $this->in();
        SyncContext::run('legacy_sync', fn () => $this->svc->undoCheckIn($r));
        $this->assertSame(['confirmed', 'dirty'], [$r->fresh()->status, $this->hk()]);
    }
}
