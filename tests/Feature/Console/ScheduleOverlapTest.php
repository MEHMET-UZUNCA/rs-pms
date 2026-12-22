<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Denetim 14: withoutOverlapping() kilidi varsayılan 24 saat sürer. Yeniden başlatma ya da öldürülen bir çalışma kilidi bırakmazsa iş
 * (dakikalık zamanlanmış görevler dahil) bir güne kadar durur. Her zamanlanmış işin kilidi kısa sürede kendiliğinden düşmelidir.
 */
class ScheduleOverlapTest extends TestCase
{
    public function test_every_overlap_lock_expires_quickly(): void
    {
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            if (! $event->withoutOverlapping) {
                continue;
            }
            $name = $event->description ?: $event->command;
            $this->assertLessThanOrEqual(180, $event->expiresAt, "{$name}: kilit süresi {$event->expiresAt} dk");
            if ($event->expression === '* * * * *') {
                $this->assertLessThanOrEqual(60, $event->expiresAt, "{$name}: dakikalık işin kilidi {$event->expiresAt} dk");
            }
        }
    }
}
