<?php

namespace App\Domain\Reservations\Exceptions;

/** Suite8 "Ask if new rate code has different currency": yeni fiyat kodunun dövizi rezervasyonunkinden farklı; onay sorulur. */
class CurrencyChangeException extends ReservationException {}
