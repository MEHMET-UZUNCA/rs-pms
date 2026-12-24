<?php

namespace App\Domain\Reservations\Support;

use App\Support\GlobalSettings;

/**
 * Suite8 Policies 6: depozito / iptal / no-show politika kurallarının uygulanışı (GlobalSettings "policies"). Tek kaynak: depozito
 * talepleri (DepositPolicyService), iptal penceresi ve API iptali, gece kapanışının no-show cezası ve ceza kaydının metni buradan okur.
 *
 *  - none (Do nothing): kural etkin değil.
 *  - ask (yalnız iptal): ceza pencerede sorulur; iptal eden kişi yazmamayı seçebilir (denetim kaydıyla). Tutarı değiştirmek yine
 *    reservations.cancel_penalty yetkisi ve neden ister.
 *  - automatic: kural kendiliğinden uygulanır (iptalde yalnız yetkili kişi tutarı değiştirir / sıfırlar).
 */
final class PolicyActions
{
    public static function deposit(int $propertyId): string
    {
        return (string) GlobalSettings::value($propertyId, 'policies', 'deposit_action');
    }

    /** "Disable deposit for existing reservations": politika yalnız yeni rezervasyonda uygulanır, var olanın değişikliğinde uygulanmaz. */
    public static function depositOnlyNew(int $propertyId): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'policies', 'deposit_disable_existing');
    }

    public static function cancellation(int $propertyId): string
    {
        return (string) GlobalSettings::value($propertyId, 'policies', 'cancellation_action');
    }

    public static function noShow(int $propertyId): string
    {
        return (string) GlobalSettings::value($propertyId, 'policies', 'no_show_action');
    }

    /** Ceza kaydının metni (Posting Text, empty = default): ayardaki metin, boşsa null (çağıran varsayılan metni kullanır). */
    public static function text(int $propertyId, string $type): ?string
    {
        $text = trim((string) GlobalSettings::value($propertyId, 'policies', $type === 'no_show' ? 'no_show_text' : 'cancellation_text'));

        return $text === '' ? null : $text;
    }
}
