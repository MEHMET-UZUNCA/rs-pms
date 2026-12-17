<?php

namespace App\Domain\Reservations\Exceptions;

/** Elle girilen fiyat, fiyat sınırının (guardrail) altında ya da üstünde (SORU-19/3d); amir onayıyla geçilebilir. */
class RateGuardrailException extends ReservationException {}
