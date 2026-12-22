<?php

namespace App\Domain\Reservations\Exceptions;

/** Kesin blok, oda tipinin satılabilir odasını aşıyor; reservations.overbooking yetkisi olan gerekçeyle onaylar. */
class BlockOverbookingException extends ReservationException {}
