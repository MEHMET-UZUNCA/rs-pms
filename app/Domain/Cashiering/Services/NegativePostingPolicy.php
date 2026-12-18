<?php

namespace App\Domain\Cashiering\Services;

use App\Support\GlobalSettings;
use Illuminate\Support\Facades\Gate;

/**
 * SORU-33, Varsayılan (Suite8): eksi tutarlı harcama kaydı (folyoda elle kayıt, hızlı kayıt) ayrı kullanıcı hakkı ister
 * (`cashiering.post_negative`). Ayar Genel ayarlar → Billing `negative_post_requires_permission` (varsayılan açık); kapatılırsa elle kayıt
 * hakkı olan herkes eksi tutar yazabilir. Düzeltme (adjust), ters kayıt ve transfer kendi haklarıyla yürür; bu kurala girmez.
 */
class NegativePostingPolicy
{
    public static function allowed(int $propertyId): bool
    {
        return ! GlobalSettings::value($propertyId, 'billing', 'negative_post_requires_permission') || Gate::allows('permission', 'cashiering.post_negative');
    }
}
