<?php

namespace App\Domain\Reservations\Exceptions;

/** Suite8 Reservation 3 → Mandatory room move reason for checked in guests: içerideki misafirin odası nedensiz değişmez. */
class RoomMoveReasonRequired extends ReservationException {}
