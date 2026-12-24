<?php

namespace App\Console\Commands;

use App\Domain\Pos\Simphony\RelayImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Simphony aktarıcısının (scripts/simphony-aktarici.php) biriktirdiği kopyayı kayıtlara işler. docs/04-simphony.md §4.8.
 * Zamanlayıcı her dakika başlatır; dakika boyunca 2 saniyede bir okur. Kaynak aktarıcı değilse yalnız işlenmemiş kopya kaldıysa çalışır.
 */
class SimphonyRelayImport extends Command
{
    protected $signature = 'pms:simphony-relay-import {--once : Tek okuma yap} {--every=2 : Okuma aralığı (saniye)}';

    protected $description = 'Simphony aktarıcısının kopyasını POS kayıtlarına işler';

    public function handle(RelayImporter $importer): int
    {
        DB::disableQueryLog();
        $started = time();
        do {
            $interface = DB::table('pms_pos_interfaces')->where('system', 'simphony')->orderBy('id')->first();
            $relay = $interface && $interface->source === 'relay' && $interface->is_active;
            if (! $relay && (! $interface || RelayImporter::backlog((int) $interface->property_id) === 0)) {
                return self::SUCCESS;
            }
            try {
                $s = $importer->run($interface);
                if (array_sum($s) > 0 || $this->option('once')) {
                    $this->info(now()->format('Y-m-d H:i:s')." kabul {$s['accepted']}, ret {$s['rejected']}, fiş {$s['receipts']}, folyoya {$s['posted']}, okunamayan {$s['failed']}");
                }
            } catch (\Throwable $e) {
                DB::table('pms_pos_interfaces')->where('id', $interface->id)->update(['log_error' => Str::limit($e->getMessage(), 250, '')]);
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            if (! $relay || $this->option('once')) {
                break;
            }
            sleep(max(1, (int) $this->option('every')));
        } while (time() - $started < 55);

        return self::SUCCESS;
    }
}
