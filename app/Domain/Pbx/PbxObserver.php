<?php

namespace App\Domain\Pbx;

use App\Domain\Inventory\Models\Room;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;

/**
 * Rezervasyon ve profil değişikliklerini santral kuyruğuna yazar (aynı veritabanı işleminde; işlem geri alınırsa mesaj da gider).
 * Etkin santral arayüzü yoksa hiçbir şey yapmaz.
 */
class PbxObserver
{
    public function __construct(private readonly PbxService $pbx) {}

    public function reservationUpdated(Reservation $r): void
    {
        if (! $r->wasChanged(['status', 'room_id', 'pbx_cos']) || ! $this->pbx->hasActive((int) $r->property_id)) {
            return;
        }
        $before = $r->getOriginal('status');
        $roomNumber = fn ($id) => $id ? Room::query()->whereKey($id)->value('number') : null;

        if ($r->wasChanged('status')) {
            if ($r->status === 'in_house') {
                $this->pbx->checkIn($r);
            } elseif ($before === 'in_house') {   // check-out ya da check-in geri alma
                $this->pbx->checkOut($r, $roomNumber($r->getOriginal('room_id') ?: $r->room_id));
            }

            return;
        }
        if ($r->status !== 'in_house') {
            return;
        }
        if ($r->wasChanged('room_id') && ($old = $roomNumber($r->getOriginal('room_id')))) {
            $this->pbx->roomMove($r, $old);
        } elseif ($r->wasChanged('pbx_cos') && ($room = $roomNumber($r->room_id))) {
            $interfaceDefault = $this->pbx->interfaces((int) $r->property_id)->first()?->checkin_right;
            if ($code = $r->pbx_cos ?: $interfaceDefault) {
                $this->pbx->setRight((int) $r->property_id, (string) $room, 'cos', $code, $r);
            }
        }
    }

    public function profileUpdated(Profile $p): void
    {
        if (! $p->wasChanged(['display_name', 'first_name', 'language_code']) || ! $this->pbx->hasActive((int) $p->property_id)) {
            return;
        }
        Reservation::query()->where('profile_id', $p->id)->where('status', 'in_house')->whereNotNull('room_id')->get()
            ->each(fn (Reservation $r) => $this->pbx->guestChanged($r));
    }
}
