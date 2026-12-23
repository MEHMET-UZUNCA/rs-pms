<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * HATA-102 statik koruma: gece satırlarını (pms_reservation_nights) okuyan her sorgu ifadesi gecenin durumuna bakmalı — kısaltmada kalan
 * ön faturalı "cancelled" geceler etkin rezervasyonda durur ve sayılmamalıdır. İfadede status koşulu, activeNights() / active() ya da
 * bilinçli istisna için "nights:all" notu bulunmalı. Aşağıdaki istisnalar gerekçeleriyle.
 */
class ActiveNightsGuardTest extends TestCase
{
    /** Dosya => gerekçe: bütün gece satırlarını bilerek okur. */
    private const ALLOWED_FILES = [
        'app/Domain/Migration/FidelioImporter.php' => 'Fidelio aktarımı satırların tamamını yazar / karşılaştırır',
        'app/Domain/Migration/Center/LiveSyncService.php' => 'eski PMS ile imza karşılaştırması (satırların tamamı)',
        'app/Support/Database/ProisvViews.php' => 'Fidelio uyumlu görünümler (ayrı ele alınır)',
        'app/Domain/Reservations/Models/ReservationNight.php' => 'model',
        'app/Domain/Reservations/Models/Reservation.php' => 'ilişki tanımı',
        'app/Domain/Rates/Services/RateCodeService.php' => 'kullanımda mı (silme denetimi)',
        'app/Http/Controllers/Setup/PackageController.php' => 'kullanımda mı (silme denetimi)',
        'app/Http/Controllers/Setup/RoomController.php' => 'kullanımda mı (silme denetimi)',
        'app/Http/Controllers/Setup/RoomTypeController.php' => 'kullanımda mı (silme denetimi)',
        'app/Domain/Migration/FidelioProisvExtras.php' => 'Fidelio satırını geceye legacy_id ile bağlar (durumundan bağımsız)',
        'app/Domain/Migration/Sync/FidelioCompletion.php' => 'eski PMS satırı okunacak gecelerin legacy_id listesi (durumundan bağımsız)',
        'app/Domain/Reservations/Support/NightRows.php' => 'kalkan geceyi izi yazılarak siler (satır id ile, durumundan bağımsız)',
        'app/Console/Commands/SeedVolume.php' => 'geliştirme aracı: hacim verisi yazar, geceleri okumaz',
        'app/Domain/Migration/FidelioColumns.php' => 'sorgu yok: Fidelio kolonunun RS PMS karşılığını anlatan açıklama metinleri (Fidelio kaydı ekranı)',
    ];

    public function test_night_queries_filter_cancelled_nights(): void
    {
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/app', \FilesystemIterator::SKIP_DOTS));
        $bad = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (isset(self::ALLOWED_FILES[$relative])) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (! preg_match_all('/pms_reservation_nights|ReservationNight::query\(\)|nightRows\(\)/', $code, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches[0] as [$token, $offset]) {
                $start = strrpos(substr($code, 0, $offset), ';') ?: 0;
                $end = strpos($code, ';', $offset) ?: strlen($code);
                $statement = substr($code, $start, $end - $start);
                if (preg_match('/status|activeNights\(\)|->active\(\)|nights:all/', $statement)) {
                    continue;
                }
                $bad[] = $relative.':'.(substr_count(substr($code, 0, $offset), "\n") + 1).' '.$token;
            }
        }

        $this->assertSame([], $bad, "Gece sorgusu iptal (cancelled) geceleri dışlamıyor (HATA-102); status koşulu ya da 'nights:all' notu ekleyin:\n".implode("\n", $bad));
    }
}
