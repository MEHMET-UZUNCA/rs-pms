<?php

namespace App\Domain\Reservations\Exceptions;

/**
 * HATA-94: "uyar" kipinde kirli (dirty / pickup) odaya giriş onaysız denendi. Çağıran ekran, kullanıcının
 * reservations.dirty_check_in yetkisi varsa onay sorar; yoksa giriş engellenir.
 */
class DirtyRoomException extends ReservationException
{
    public function __construct(public readonly string $room, string $message)
    {
        parent::__construct($message);
    }
}
