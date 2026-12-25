<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Instances;

use App\Services\Instances\ProcessPool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The tick runs every universe in a process of its own: side by side, at
 * most so many at a time, waiting for all, and telling which failed.
 */
#[CoversClass(ProcessPool::class)]
class ProcessPoolTest extends TestCase
{
    public function testTheProcessesRunSideBySideUpToTheLimit(): void
    {
        $this->assertSame(['a', 'b', 'c'], array_keys($this->times(3)));
        // told by the processes themselves: a busy computer changes no result
        $this->assertSame(3, self::atOnce($this->times(3)));
        $this->assertSame(1, self::atOnce($this->times(1)));
    }

    public function testAFailureAndATimeoutAreTold(): void
    {
        $slow = new Process([PHP_BINARY, '-r', 'sleep(5);']);
        $slow->setTimeout(0.5);

        $results = (new ProcessPool())->run([
            'fine' => new Process([PHP_BINARY, '-r', 'echo "ok";']),
            'broken' => new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "no database"); exit(3);']),
            'slow' => $slow,
        ], 3);

        $this->assertSame([true, 'ok'], $results['fine']);
        $this->assertSame([false, 'no database'], $results['broken']);
        $this->assertFalse($results['slow'][0]);
    }

    /**
     * When each of three processes began and ended.
     *
     * @return array<string, array{0: float, 1: float}>
     */
    private function times(int $parallel): array
    {
        $jobs = [];

        foreach (['a', 'b', 'c'] as $name) {
            $jobs[$name] = new Process([PHP_BINARY, '-r', '$begin = microtime(true); usleep(700000); printf("%.4F %.4F", $begin, microtime(true));']);
        }

        $times = [];

        foreach ((new ProcessPool())->run($jobs, $parallel) as $name => [$ok, $output]) {
            $this->assertTrue($ok);
            [$begin, $end] = explode(' ', $output);
            $times[$name] = [(float) $begin, (float) $end];
        }

        ksort($times);

        return $times;
    }

    /**
     * The most that ran at one moment.
     *
     * @param array<string, array{0: float, 1: float}> $times
     */
    private static function atOnce(array $times): int
    {
        $most = 0;

        foreach ($times as [$moment]) {
            $most = max($most, count(array_filter($times, static fn (array $time): bool => $time[0] <= $moment && $moment < $time[1])));
        }

        return $most;
    }
}
