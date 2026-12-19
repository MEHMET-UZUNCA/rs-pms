<?php

namespace App\Domain\Reservations\Exceptions;

/**
 * HATA-140 (Suite8): rezervasyon başka tipteki odaya taşınıyor; oda tipinin değişmesi kullanıcıya sorulmalı.
 * Çağıran onay alıp assignRoom(..., changeType: true) ile yeniden dener.
 */
class RoomTypeChangeRequired extends ReservationException {}
