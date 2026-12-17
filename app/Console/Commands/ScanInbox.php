<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tarama klasörünü tarar (her dakika, docs/23). Klasör erişilemezse sessizce geçmez: hata çıktıya, durum değişince log ve denetim
 * kaydına yazılır; çıkış kodu FAILURE olur. Ayarı kapalı tesis atlanır.
 */
class ScanInbox extends Command
{
    protected $signature = 'pms:scan-inbox {--property= : Yalnız bu tesis}';

    protected $description = 'Kimlik / pasaport tarama klasörünü alır, MRZ okur ve eşleştirme önerir';

    public function handle(ScanInboxService $service): int
    {
        $failed = false;
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $p) => $q->where('id', (int) $p))->pluck('id');
        foreach ($properties as $pid) {
            if (! ScanInboxSettings::get((int) $pid)['enabled']) {
                continue;
            }
            $r = $service->poll((int) $pid);
            if ($r['status'] === 'path_error') {
                $failed = true;
                $this->error("Tesis {$pid}: ".__('pms.scan.path_error').' ('.__('pms.scan.errors.'.$r['error']).')');

                continue;
            }
            $this->info("Tesis {$pid}: {$r['imported']} alındı, {$r['linked']} otomatik eşleşti, {$r['rejected']} reddedildi");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
