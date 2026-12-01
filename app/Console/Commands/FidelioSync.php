<?php

namespace App\Console\Commands;

use App\Domain\Migration\Sync\FidelioSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio veritabanından (ODBC) dilim dilim aktarım — Ayarlar → Fidelio aktarımı. Zamanlayıcı her dakika çağırır; otomatik açıksa ve
 * ayarlanan aralık dolmuşsa sıradaki dilimi aktarır. --next: aralığı beklemeden sıradaki dilim. docs/06-fidelio-gecis.md §6.6.
 */
class FidelioSync extends Command
{
    protected $signature = 'pms:fidelio-sync {--next : Otomatik ayarı ve aralığı beklemeden sıradaki dilimi aktar} {--property= : Tesis kodu}';

    protected $description = 'Fidelio profillerini veritabanından yarım aylık dilimlerle aktarır';

    public function handle(FidelioSyncService $sync): int
    {
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            if ($this->option('next')) {
                $chunk = null;
                foreach (FidelioSyncService::ENTITIES as $entity) {
                    $next = $sync->nextChunk((int) $propertyId, $entity);
                    if ($next) {
                        $chunk = $sync->run((int) $propertyId, $next->id);
                        break;
                    }
                }
            } else {
                $chunk = $sync->runDue((int) $propertyId);
            }
            if ($chunk) {
                $period = $chunk->period_from ? $chunk->period_from.' – '.$chunk->period_to : 'tarihsiz';
                $this->line(now()->format('Y-m-d H:i:s')." {$chunk->entity} {$period}: {$chunk->status}, okunan {$chunk->read}, yeni {$chunk->created}, güncellenen {$chunk->updated}, hatalı {$chunk->failed}"
                    .($chunk->error ? ' — '.$chunk->error : ''));
                if ($chunk->status === 'failed') {
                    return self::FAILURE;
                }
            } elseif ($this->option('next') || $this->output->isVerbose()) {
                $this->line('Sırada dilim yok.');
            }
        }

        return self::SUCCESS;
    }
}
