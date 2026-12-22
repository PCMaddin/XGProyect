<?php

declare(strict_types=1);

namespace Tests\Unit\App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * A command killed while it runs (every deployment ends the scheduler)
 * leaves its overlap lock behind. Laravel keeps it for 24 hours unless told
 * otherwise: WAX payments would not be credited for a day.
 */
#[CoversNothing]
class ScheduleTest extends TestCase
{
    public function testNoCommandStaysLockedForADayAfterItWasKilled(): void
    {
        app(Kernel::class)->bootstrap();
        $locked = [];

        foreach (app(Schedule::class)->events() as $event) {
            if ($event->withoutOverlapping && preg_match('/xgp:[a-z:-]+/', (string) $event->command, $name) === 1) {
                $locked[$name[0]] = $event->expiresAt;
            }
        }

        $this->assertSame(5, $locked['xgp:wax:check'] ?? null);
        $this->assertGreaterThanOrEqual(6, count($locked));
        $this->assertLessThanOrEqual(360, max($locked));
    }
}
