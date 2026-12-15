<?php

namespace App\Console\Commands;

use App\Domain\Pos\Simphony\Ifc8Replay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Simphony tekrar oynatma (docs/18-gecis-merkezi.md §7): IFC8 logundaki istekleri RS PMS kurallarından geçirir, Fidelio'nun cevabıyla
 * karşılaştırır. Folyolara ve POS kayıtlarına hiçbir şey yazmaz.
 */
class SimphonyReplay extends Command
{
    protected $signature = 'pms:simphony-replay {path? : IFC8 RTF logu ya da klasör (boşsa Simphony arayüzünün log klasörü)}
        {--date= : Yalnız bu POS gününün çekleri (YYYY-MM-DD)} {--diff : Yalnız farkları listele} {--json= : Sonucu bu dosyaya JSON olarak yaz}
        {--property= : Tesis no (boşsa Simphony arayüzünün tesisi)}';

    protected $description = 'IFC8 logunu RS PMS kurallarıyla tekrar oynatır ve Fidelio cevaplarıyla karşılaştırır (yazmaz)';

    public function handle(Ifc8Replay $replay): int
    {
        $interface = DB::table('pms_pos_interfaces')->where('system', 'simphony')->orderBy('id')->first();
        $propertyId = (int) ($this->option('property') ?: ($interface->property_id ?? DB::table('pms_properties')->orderBy('id')->value('id')));
        $path = (string) ($this->argument('path') ?: ($interface->log_path ?? ''));
        $files = is_dir($path) ? (glob(rtrim($path, '/\\').'/'.($interface->log_pattern ?? null ?: 'M87POS_SPH_IFC*.RTF')) ?: []) : (is_file($path) ? [$path] : []);
        if ($files === []) {
            $this->error(__('pms.simphony.replay_no_file', ['path' => $path]));

            return self::FAILURE;
        }
        sort($files);
        $rows = $replay->run($propertyId, $files, $this->option('date') ?: null);
        $counts = array_fill_keys(Ifc8Replay::KINDS, 0);
        foreach ($rows as $r) {
            $counts[$r['kind']]++;
        }
        $shown = $this->option('diff') ? array_values(array_filter($rows, fn ($r) => $r['kind'] !== 'same')) : $rows;
        if ($shown !== []) {
            $this->table(['Log', 'Çek', 'RVC', 'Ödeme', 'Oda', 'Tutar', 'Fidelio', 'RS PMS', 'Sonuç'],
                array_map(fn ($r) => [$r['stamp'], $r['check'], $r['rvc'], $r['tender'], $r['room'], number_format($r['amount'], 2, '.', ''), $r['fidelio'], $r['rs'], $r['kind']], $shown));
        }
        $this->info(__('pms.simphony.replay_summary', ['total' => count($rows)] + $counts));
        if ($this->option('json')) {
            file_put_contents((string) $this->option('json'), json_encode(['counts' => $counts, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
