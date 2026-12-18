<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Karar verilen, ekranı yapılmayacak tablolar (docs/eksikler.md "Karar verilenler"): uygulama kodu, rotalar ve görünümler bunları
 * kullanmaz. Tablo göçlerde ve tohumlardaki silme listelerinde kalabilir (database/ taranmaz).
 *  - pms_approval_requests: Suite8'de karşılığı yok; amir onayı yetki + neden + denetim kaydıyla yerinde.
 *  - pms_laundry_*: otel kararı, çamaşırhane Simphony'den kaydedilen gelir merkezi (RVC 9 → LAUN, 510–512); PMS'te ekran yok.
 */
class DecidedUnusedTablesTest extends TestCase
{
    private const TABLES = ['pms_approval_requests', 'pms_laundry_rates', 'pms_laundry_orders', 'pms_laundry_order_items'];

    public function test_decided_tables_are_not_used_by_the_application(): void
    {
        $root = dirname(__DIR__, 2);
        $used = [];
        foreach (['app', 'routes', 'resources/views'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $text = (string) file_get_contents($file->getPathname());
                foreach (self::TABLES as $table) {
                    if (str_contains($text, $table)) {
                        $used[] = $table.' → '.substr($file->getPathname(), strlen($root) + 1);
                    }
                }
            }
        }

        $this->assertSame([], $used, 'Bu tablolar için otel / Suite8 kararı "kullanılmayacak" (docs/eksikler.md); önce kararı güncelleyin');
    }
}
