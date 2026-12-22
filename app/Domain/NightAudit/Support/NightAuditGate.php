<?php

namespace App\Domain\NightAudit\Support;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Support\GlobalSettings;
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
            self::tick($propertyId);   // HATA-112: uzun adımda (oda ücretleri) da sinyal

            return;
        }
        if (self::blocksPostings($propertyId, $businessDate)) {
            throw new NightAuditRunningException(__('pms.err.audit_posting_blocked', ['date' => CarbonImmutable::parse($businessDate)->format('d.m.Y')]));
        }
    }

    /**
     * Bu iş gününe folyo kaydını kapatan kapanış var mı: o günün "running" kapanışı. SORU-28: takılı kalan kapanış da kayıtları kilitler —
     * Varsayılan (Suite8): iş günü kapanış bitene kadar kilitli (devralınca gelir ve istatistik yeniden hesaplanır); Genel Ayarlar → Night Audit →
     * stale_allows_postings açıksa takılı kapanışta kayıt alınır (HATA-112). İş günü ilerledikten sonra kesilen kapanış (HATA-128) eski güne
     * aittir, yeni günün kayıtlarını kapatmaz.
     */
    public static function blocksPostings(int $propertyId, string $businessDate): bool
    {
        $running = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('business_date', $businessDate)
            ->where('status', 'running')->first();

        return $running && (self::staleReason($running) === null || ! GlobalSettings::value($propertyId, 'night_audit', 'stale_allows_postings'));
    }

    /**
     * FD-3 (Suite8: gece kapanışı bitmeden giriş yapılmaz): kapanan gecenin ücretini değiştiren işlem (giriş, girişi / çıkışı geri alma, erken
     * çıkış, tarih, fiyat, pansiyon, paket, sabit ücret) o günün kapanışı çalışırken ya da no-show adımına girdikten sonra yarıda kalmışken
     * reddedilir; yoksa kapanış o adımı yeniden yapmaz ve gece hiç ücretlendirilmez. $from–$to: işlemin geceleri (dahil); iş gününü
     * kapsamıyorsa serbest. İşlemin (transaction) içinde çağrılır: otel satırı paylaşımlı kilitlenir, kapanış bu işlem bitmeden başlamaz.
     */
    public static function assertNightChangeAllowed(int $propertyId, ?string $from = null, ?string $to = null): void
    {
        if (isset(self::$auditing[$propertyId])) {
            return;
        }
        $bd = Property::query()->whereKey($propertyId)->sharedLock()->firstOrFail()->current_business_date->toDateString();
        if (($from !== null && substr($from, 0, 10) > $bd) || ($to !== null && substr($to, 0, 10) < $bd)) {
            return;
        }
        // kilitli okuma: işlem kapanıştan önce başlamış olsa da kapanışın yazdığı son durum görülür
        $run = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('business_date', $bd)
            ->whereIn('status', ['running', 'failed', 'held'])->sharedLock()->first();
        if (! $run) {
            return;
        }
        $started = DB::table('pms_night_audit_steps')->where('run_id', $run->id)->where('code', 'no_shows')->exists();
        if ($started || self::blocksPostings($propertyId, $bd)) {
            throw new ReservationException(__('pms.err.audit_night_blocked', ['date' => CarbonImmutable::parse($bd)->format('d.m.Y')]));
        }
    }

    /** @var array<int, int> son sinyal (unix saniye), otel başına */
    private static array $beats = [];

    /** HATA-112: çalışan kapanışın son sinyali (en çok 30 saniyede bir yazılır). */
    public static function tick(int $propertyId, bool $force = false): void
    {
        if (! $force && (self::$beats[$propertyId] ?? 0) > time() - 30) {
            return;
        }
        self::$beats[$propertyId] = time();
        DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('status', 'running')->update(['heartbeat_at' => now()]);
    }

    /** Kapanışı yürüten süreç: sunucu adı ve PID (HATA-112). */
    public static function process(): array
    {
        return ['host' => mb_substr((string) gethostname(), 0, 100), 'pid' => getmypid() ?: null];
    }

    /**
     * HATA-112: "running" görünen kapanış takılı mı? Aynı sunucuda süreci yoksa "process_gone"; son sinyali Genel Ayarlar → Night Audit →
     * "takılı sayılma süresi" dakikasından (varsayılan 10) eskiyse "no_heartbeat"; çalışıyorsa null.
     */
    public static function staleReason(object $run): ?string
    {
        if (($run->status ?? null) !== 'running') {
            return null;
        }
        if (! empty($run->pid) && ($run->host ?? null) === self::process()['host'] && (int) $run->pid !== getmypid() && ! self::alive((int) $run->pid)) {
            return 'process_gone';
        }
        $minutes = max(1, (int) GlobalSettings::value((int) $run->property_id, 'night_audit', 'stale_minutes'));
        $beat = $run->heartbeat_at ?? $run->updated_at ?? $run->started_at;

        return $beat && CarbonImmutable::parse($beat)->lt(now()->subMinutes($minutes)) ? 'no_heartbeat' : null;
    }

    private static function alive(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0) || posix_get_last_error() === 1;   // EPERM: süreç var, başka kullanıcının
        }

        return ! is_dir('/proc') || is_dir('/proc/'.$pid);
    }
}
