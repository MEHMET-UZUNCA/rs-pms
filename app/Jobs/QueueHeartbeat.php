<?php

namespace App\Jobs;

use App\Support\Heartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Kuyruk işçisinin çalıştığını gösterir: zamanlayıcı 5 dakikada bir kuyruğa koyar, işçi alınca kayıt yazar. */
class QueueHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Heartbeat::beat('queue', 0);
    }
}
