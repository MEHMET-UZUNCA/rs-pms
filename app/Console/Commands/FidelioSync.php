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
    protected $signature = 'pms:fidelio-sync {--next : Otomatik ayarı ve aralığı beklemeden sıradaki dilimi aktar} {--property= : Tesis kodu} {--balances : Geçiş gecesi: içerideki misafirlerin açık bakiyelerini aktar}';

    protected $description = 'Fidelio profillerini ve rezervasyonlarını veritabanından yarım aylık dilimlerle aktarır';

    public function handle(FidelioSyncService $sync): int
    {
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            if ($this->option('balances')) {
                $r = $sync->balances((int) $propertyId);
                $this->line("Bakiye: {$r['windows']} pencere, {$r['posted']} devir kaydı, Fidelio {$r['fidelio_balance']}, aktarılan {$r['imported_balance']}, hatalı {$r['failed']}");

                continue;
            }
            if ($this->option('next')) {
                $next = $sync->nextChunk((int) $propertyId);
                $chunk = $next ? $sync->run((int) $propertyId, $next->id) : null;
            } else {
                $chunk = $sync->runDue((int) $propertyId);
            }
            if ($chunk) {
                $period = $chunk->period_from ? $chunk->period_from.' – '.$chunk->period_to : ($chunk->entity === 'reservations' ? 'içerideki' : 'tarihsiz');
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
