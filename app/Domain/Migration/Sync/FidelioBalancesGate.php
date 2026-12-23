<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NotedException;
use Illuminate\Support\Facades\DB;

/**
 * Açık bakiye aktarımının kapısı (docs/28 §28.8). Aktarım yalnız geçiş gecesi koşullarında açıktır; panel düğmesi, adres, istek kuyruğu
 * (sıraya girerken ve çalışırken) ve pms:fidelio-sync --balances yalnız blocker()'ı sorar. Koşullar sırayla:
 *
 *  1. Kip Veri aktarımı ya da Paralel dönem (Fidelio hâlâ okunur; Geçiş tamamlandı kipinde bakiye zaten RS PMS'te).
 *  2. Rezervasyon aktarımı hazırlık listesinde değil (ikinci yayın).
 *  3. Rezervasyon aktarımı bir kez sonuna dek bitti: durumu "bitti" ya da sonradan başlatılmış *Yenileri al* turu (floor_id). Bitmemiş
 *     aktarımda içerideki misafirin rezervasyonu RS PMS'te olmayabilir; bakiyesi atlanır ve sonra aynı pencere ikinci kez yazılmaz.
 *  4. Geçiş gecesi: Geçiş Merkezi kontrol listesinde "Eski PMS'te son gece kapanışı" ve "Son rezervasyon eşitlemesi" son MARK_HOURS
 *     saat içinde işaretli. Eski bir provadan kalan işaret kapıyı açık tutmaz.
 */
class FidelioBalancesGate
{
    /** Kontrol listesinde geçiş gecesini gösteren adımlar (MigrationCenter::CHECKLIST sırasıyla, açık bakiyeden önce) */
    public const STEPS = ['last_audit', 'final_sync'];

    /** İşaret en çok bu kadar saat eski olabilir */
    public const MARK_HOURS = 12;

    public const MODE = 'pms.fidelio_sync.balances_gate.mode';

    public const PREPARING = 'pms.fidelio_sync.balances_gate.preparing';

    public const RESERVATIONS = 'pms.fidelio_sync.balances_gate.reservations';

    public const NIGHT = 'pms.fidelio_sync.balances_gate.night';

    /** Kapalıysa nedenin çeviri anahtarı, açıksa null. */
    public function blocker(int $propertyId): ?string
    {
        if (! MigrationSettings::for($propertyId)->shadow()) {
            return self::MODE;
        }
        if ($this->preparing()) {
            return self::PREPARING;
        }
        $c = DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->where('entity', 'reservations')->first(['status', 'floor_id']);
        if ($c === null || ($c->status !== 'done' && $c->floor_id === null)) {
            return self::RESERVATIONS;
        }
        $marked = DB::table('pms_migration_checklist')->where('property_id', $propertyId)->whereIn('step_key', self::STEPS)
            ->where('done_at', '>=', now()->subHours(self::MARK_HOURS))->distinct()->count('step_key');

        return $marked < count(self::STEPS) ? self::NIGHT : null;
    }

    /** Nedenin ekran metni (kapı açıksa null). */
    public function message(int $propertyId): ?string
    {
        $key = $this->blocker($propertyId);

        return $key === null ? null : (string) MigrationNote::render(MigrationNote::make($key, $this->params($propertyId, $key)));
    }

    /** Kapalıysa nedeniyle (anahtar + parametre: zamanlayıcıda atılsa da ekranın dilinde) durdurur. */
    public function assertOpen(int $propertyId): void
    {
        $key = $this->blocker($propertyId);
        if ($key !== null) {
            throw new NotedException($key, $this->params($propertyId, $key));
        }
    }

    /** Rezervasyon ya da açık bakiye hazırlık listesindeyse (ikinci yayın) kapı kapalı. Testler alt sınıfta açar. */
    protected function preparing(): bool
    {
        return array_intersect(['reservations', 'postings'], FidelioSyncService::PREPARING) !== [];
    }

    /** @return array<string, scalar|list<string>> */
    private function params(int $propertyId, string $key): array
    {
        return match ($key) {
            // Anahtar saklanır, gösterirken ekranın dilinde çevrilir (istek hatası zamanlayıcının dilinde kalmaz, HATA-152)
            self::MODE => ['mode' => '@pms.migration.modes.'.MigrationSettings::for($propertyId)->mode()],
            self::NIGHT => ['hours' => self::MARK_HOURS, 'steps' => array_map(fn ($s) => '@pms.migration.steps.'.$s, self::STEPS)],
            default => [],
        };
    }
}
