<?php

namespace App\Console\Commands;

use App\Domain\Pos\Simphony\Ifc8LogImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Simphony çeklerini IFC8 log klasöründen alır (Ayarlar → Simphony, kaynak "IFC8 log klasörü"). docs/04-simphony.md §4.7.
 * Zamanlayıcı her dakika başlatır; komut dakika boyunca 10 saniyede bir klasörü okur (IFC8 logu yaklaşık 10 saniyede bir yazar).
 * Kaynak "doğrudan" ya da arayüz kapalıysa sessizce çıkar.
 */
class SimphonyIfc8Import extends Command
{
    protected $signature = 'pms:simphony-ifc8-import {--once : Tek okuma yap} {--every=10 : Okuma aralığı (saniye)}';

    protected $description = 'Simphony çeklerini IFC8 log klasöründen içe aktarır';

    public function handle(Ifc8LogImporter $importer): int
    {
        $started = time();
        do {
            $interface = DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->where('source', 'ifc8_log')->orderBy('id')->first();
            if (! $interface) {
                if ($this->output->isVerbose()) {
                    $this->line('IFC8 log kaynağı seçili etkin Simphony arayüzü yok.');
                }

                return self::SUCCESS;
            }
            try {
                $s = $importer->run($interface);
                if (array_sum($s) - $s['files'] > 0 || $this->option('once')) {
                    $this->info(now()->format('Y-m-d H:i:s')." dosya {$s['files']}, kabul {$s['accepted']}, ret {$s['rejected']}, fiş {$s['receipts']}, folyoya {$s['posted']}");
                }
            } catch (\Throwable $e) {
                DB::table('pms_pos_interfaces')->where('id', $interface->id)->update(['log_error' => Str::limit($e->getMessage(), 250, '')]);
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            if ($this->option('once')) {
                break;
            }
            sleep(max(1, (int) $this->option('every')));
        } while (time() - $started < 50);

        return self::SUCCESS;
    }
}
