<?php

namespace App\Domain\Reservations\Support;

use App\Support\AmountInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Early Arrival / Late Departure penceresinde verilen karar. Yetkiler istemciden değil Gate'ten gelir: reservations.early_late_overwrite
 * (Suite8 Allow overwrite calculated amount) ve reservations.early_late_cancel (Allow cancel posting).
 */
final class EarlyLateDecision
{
    public const FIELDS = ['fee_decision', 'fee_shown', 'fee_count', 'fee_hours', 'fee_hourly_count', 'fee_flat', 'fee_amount', 'fee_reason'];

    public function __construct(
        public readonly bool $post,
        public readonly ?float $shown = null,        // pencerede gösterilen hesaplanan tutar: değiştiyse yeniden sorulur
        public readonly int $hours = 0,              // Select other hours (0 = hesaplanan)
        public readonly int $hourlyCount = 0,        // N × default hourly fee
        public readonly int $flatRule = 0,           // + Available flat fees (kural no)
        public readonly ?float $amount = null,       // New Amount
        public readonly string $reason = '',
        public readonly bool $canOverwrite = false,
        public readonly bool $canCancel = false,
        public readonly ?int $count = null,          // elle kayıt: pencere açıldığında yazılı olan ücret sayısı (çift tıklama)
        public readonly bool $invalid = false,       // okunamayan tutar / saat
    ) {}

    /** Pencereden karar gelmediyse null. */
    public static function fromRequest(Request $request): ?self
    {
        if (! in_array($request->input('fee_decision'), ['post', 'skip'], true)) {
            return null;
        }
        $text = fn (string $f) => is_scalar($request->input($f)) ? trim((string) $request->input($f)) : '';
        $amount = (string) AmountInput::normalize($text('fee_amount'));
        $int = fn (string $f) => ctype_digit($text($f)) ? min((int) $text($f), 10000) : 0;
        $invalid = ($amount !== '' && (! is_numeric($amount) || (float) $amount < 0 || (float) $amount > 9999999))
            || collect(['fee_hours', 'fee_hourly_count'])->contains(fn ($f) => $text($f) !== '' && (! ctype_digit($text($f)) || (int) $text($f) > 999));

        return new self($request->input('fee_decision') === 'post', is_numeric($text('fee_shown')) ? round((float) $text('fee_shown'), 2) : null, $int('fee_hours'),
            $int('fee_hourly_count'), $int('fee_flat'), $amount !== '' && ! $invalid ? round((float) $amount, 2) : null, mb_substr($text('fee_reason'), 0, 200),
            self::canOverwrite(), self::canCancel(), ctype_digit($text('fee_count')) ? (int) $text('fee_count') : null, $invalid);
    }

    public static function canOverwrite(): bool
    {
        return Gate::allows('permission', 'reservations.early_late_overwrite');
    }

    public static function canCancel(): bool
    {
        return Gate::allows('permission', 'reservations.early_late_cancel');
    }
}
