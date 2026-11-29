<?php

// Unit tests for WorkHint: whether an unprotected consumer should ask for protection. Yes when a queue has pending
// jobs; otherwise once per idle-pop period, because only a pop migrates due delayed jobs and expired reservations
// (Redis's pendingSize() counts neither, the database's does not count expired reservations).

namespace Moonrise\Runtime\Tests\Unit\Queue;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Queue\WorkHint;
use Moonrise\Runtime\Tests\Support\RecordingQueue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkHintTest extends TestCase
{
    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-10-23 06:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    #[Test]
    public function pending_jobs_on_any_queue_are_worth_asking_for(): void
    {
        $queue = new RecordingQueue;
        $queue->sizes = ['leads' => 0, 'leads-background' => 3];
        $hint = new WorkHint(idlePopSeconds: 60);

        $this->assertTrue($hint->worthAsking($queue, ['leads', 'leads-background']));
        $this->assertTrue($hint->worthAsking($queue, ['leads', 'leads-background']));
    }

    #[Test]
    public function with_nothing_pending_it_asks_once_per_idle_pop_period(): void
    {
        $queue = new RecordingQueue;
        $hint = new WorkHint(idlePopSeconds: 60);

        $this->assertTrue($hint->worthAsking($queue, ['default']), 'The first idle pop asks, so due delayed jobs migrate.');
        $this->assertFalse($hint->worthAsking($queue, ['default']));

        CarbonImmutable::setTestNow('2026-10-23 06:00:59');
        $this->assertFalse($hint->worthAsking($queue, ['default']));

        CarbonImmutable::setTestNow('2026-10-23 06:01:00');
        $this->assertTrue($hint->worthAsking($queue, ['default']));
    }

    #[Test]
    public function an_unreachable_backend_falls_back_to_the_idle_period(): void
    {
        $queue = new class extends RecordingQueue
        {
            public function pendingSize($queue = null): int
            {
                throw new RuntimeException('Connection refused');
            }
        };
        $hint = new WorkHint(idlePopSeconds: 60);

        $this->assertTrue($hint->worthAsking($queue, ['default']));
        $this->assertFalse($hint->worthAsking($queue, ['default']));
    }
}
