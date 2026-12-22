<?php

namespace Tests\Feature\Console;

use App\Jobs\QueueHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Kuyruk işçisinin kalp atışı uygulamanın kuyruğuna (QUEUE_CONNECTION) konur: işçi o bağlantıyı dinler. Sabit "database" bağlantısına
 * konunca Redis'li kurulumda (docs/15 §15.2 / §15.5: queue:work redis'i dinler) iş hiç alınmıyor, pms:health kuyruğu hep "durmuş" sayıyordu.
 */
class QueueHeartbeatTest extends TestCase
{
    public function test_heartbeat_goes_to_the_configured_queue_connection(): void
    {
        foreach (['redis', 'database'] as $connection) {
            config(['queue.default' => $connection]);
            Queue::fake();
            $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'heartbeat-queue');
            $this->assertNotNull($event);
            $event->run(app());
            Queue::assertPushed(QueueHeartbeat::class, fn ($job) => ($job->connection ?? config('queue.default')) === $connection);
        }
    }
}
