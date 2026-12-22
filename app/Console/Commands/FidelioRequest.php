<?php

namespace App\Console\Commands;

use App\Domain\Migration\Daily\FidelioDailyService;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tek Fidelio isteği, ayrı süreçte (FidelioRequests başlatır; elle çalıştırılmaz). Kilidi üst süreç alır, bu süreç sahip anahtarıyla
 * devralır. Üst süreç düşse de bu süreç kesin sınırdan biraz sonra kendini sonlandırır (SIGALRM). docs/06 §6.6.
 */
class FidelioRequest extends Command
{
    protected $signature = 'pms:fidelio-request {id : İstek id} {--owner= : Kilit sahip anahtarı}';

    protected $description = 'Tek Fidelio işlem isteği (ayrı süreç; zamanlayıcı başlatır)';

    protected $hidden = true;

    public function handle(FidelioRequests $requests): int
    {
        if (function_exists('pcntl_alarm')) {
            $daily = DB::table('pms_fidelio_sync_requests')->where('id', (int) $this->argument('id'))->value('kind') === 'daily';
            pcntl_alarm($daily ? FidelioDailyService::HARD_SECONDS : FidelioSyncService::HARD_SECONDS + 60);
        }
        $owner = (string) $this->option('owner');
        if ($owner === '') {
            $this->error('Kilit sahibi verilmedi.');

            return self::FAILURE;
        }

        return $requests->execute((int) $this->argument('id'), $owner);
    }
}
