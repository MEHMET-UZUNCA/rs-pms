<?php

namespace App\Domain\Profiles\Services;

use Illuminate\Support\Facades\DB;

/**
 * Anonimleştirme kaldırıldı (kullanıcı kararı: misafir verisi hiçbir yoldan silinmez). Kalan yalnız okuma: önceki sürümde anonimleştirilmiş
 * (anonymized_at dolu) profile aktarım, eşitleme ve tarama yazmaz (ProfileService::addIdentity).
 */
class ProfileAnonymizer
{
    public static function isAnonymized(int $profileId): bool
    {
        return DB::table('pms_profiles')->where('id', $profileId)->whereNotNull('anonymized_at')->exists();
    }
}
