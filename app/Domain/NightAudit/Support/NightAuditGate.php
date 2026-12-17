<?php

namespace App\Domain\NightAudit\Support;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * HATA-106: gece kapanışı çalışırken folyo kaydı kapısı.
 *
 * Kapanış, iş gününün çalışmasını "running" yapmadan önce otel satırını yazma kilidiyle (lockForUpdate) kilitler; her folyo kaydı
 * aynı satırı paylaşımlı kilitle (sharedLock) okur. Böylece kapanış başlamadan önce başlamış kayıtlar bitene kadar beklenir,
 * kapanış başladıktan sonra gelen kayıt "running" görür ve reddedilir: gün geliri hesaplandıktan sonra eski tarihe kayıt düşmez.
 * Kapanışın kendi kayıtları (oda ücreti, no-show cezası) bu süreçte açık bırakılır.
 */
class NightAuditGate
{
    /** @var array<int, true> bu süreçte kapanışı yürüyen oteller */
    private static array $auditing = [];

    public static function during(int $propertyId, callable $fn): mixed
    {
        $previous = self::$auditing[$propertyId] ?? null;
        self::$auditing[$propertyId] = true;
        try {
            return $fn();
        } finally {
            if ($previous === null) {
                unset(self::$auditing[$propertyId]);
            }
        }
    }

    /** Folyo kaydı yazılmadan önce (otel satırı paylaşımlı kilitliyken) çağrılır. */
    public static function assertPostingAllowed(int $propertyId, string $businessDate): void
    {
        if (isset(self::$auditing[$propertyId])) {
            return;
        }
        $running = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('business_date', $businessDate)
            ->where('status', 'running')->exists();
        if ($running) {
            throw new NightAuditRunningException(__('pms.err.audit_posting_blocked', ['date' => CarbonImmutable::parse($businessDate)->format('d.m.Y')]));
        }
    }
}
