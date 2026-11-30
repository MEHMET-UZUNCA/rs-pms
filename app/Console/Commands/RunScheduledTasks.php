<?php

namespace App\Console\Commands;

use App\Domain\Reports\ScheduledTaskService;
use Illuminate\Console\Command;

/** Zamanı gelen zamanlanmış görevleri çalıştırır (zamanlayıcı her dakika). */
class RunScheduledTasks extends Command
{
    protected $signature = 'pms:scheduled-tasks';

    protected $description = 'Zamanı gelen rapor görevlerini (e-posta / dosya) çalıştırır';

    public function handle(ScheduledTaskService $tasks): int
    {
        $count = $tasks->runDue();
        if ($count || $this->output->isVerbose()) {
            $this->info("{$count} görev çalıştı.");
        }

        return self::SUCCESS;
    }
}
