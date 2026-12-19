<?php

namespace App\Domain\NightAudit\Support;

use Illuminate\Support\Facades\DB;

/**
 * Suite8 "bugün" iş gününe bağlıdır (Düşük v, Düşük z — Varsayılan (Suite8)). İş gününün penceresi önceki tamamlanmış gece kapanışının
 * bitişinden şimdiye; kapanış kaydı yoksa iş gününün takvim günü başından. Gece yarısıyla kapanış arasında yapılan işlem iş gününe sayılır.
 */
class BusinessDayWindow
{
    /** Pencerenin başı (yerel saat, "Y-m-d H:i:s"). */
    public static function start(int $propertyId, string $businessDate): string
    {
        $finished = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('status', 'completed')
            ->where('business_date', '<', $businessDate)->whereNotNull('finished_at')->orderByDesc('business_date')->value('finished_at');

        return $finished ? substr((string) $finished, 0, 19) : $businessDate.' 00:00:00';
    }
}
