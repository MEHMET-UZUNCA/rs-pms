<?php

namespace App\Console\Commands;

use App\Domain\Migration\Sync\FidelioSyncService;
use Illuminate\Console\Command;

/**
 * Tek Fidelio partisi, ayrı süreçte (FidelioSyncService::runIsolated başlatır; elle çalıştırılmaz). Kilidi üst süreç alır, bu süreç
 * sahip anahtarıyla devralır. Üst süreç düşse de bu süreç kesin sınırdan biraz sonra kendini sonlandırır (SIGALRM): kilit süresi
 * bundan uzun olduğundan süreç yaşadıkça kilit tutulur. docs/06 §6.6.
 */
class FidelioBatch extends Command
{
    protected $signature = 'pms:fidelio-batch {property : Tesis id} {entity : profiles / reservations} {--owner= : Kilit sahip anahtarı} {--user= : Kullanıcı id}';

    protected $description = 'Tek Fidelio aktarım partisi (ayrı süreç; zamanlayıcı ve ekran başlatır)';

    protected $hidden = true;

    public function handle(FidelioSyncService $sync): int
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(FidelioSyncService::HARD_SECONDS + 60);   // işleyici yok: süre dolunca süreç sonlanır (ODBC çağrısında bekliyor olsa da)
        }
        $owner = (string) $this->option('owner');
        if ($owner === '') {
            $this->error('Kilit sahibi verilmedi.');

            return self::FAILURE;
        }
        $c = $sync->runBatch((int) $this->argument('property'), (string) $this->argument('entity'), $this->option('user') ? (int) $this->option('user') : null, $owner);
        if (! $c) {
            $this->error('Kilit bu sürece ait değil.');

            return self::FAILURE;
        }

        // Parti hatası imlece yazıldı (sayaç / yarıya / duraklama): çıkış kodu yalnız sürecin sağlığını söyler, üst süreç bir daha saymaz
        return self::SUCCESS;
    }
}
