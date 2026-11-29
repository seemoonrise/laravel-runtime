<?php

// Unit tests for ReadinessHeartbeat: once a consumer of this task has reached its backend, the drain loop logs
// {"moonrise":"worker-ready","release":N,"task":ARN} exactly once. The control plane finds that line with
// FilterLogEvents and only counts it for a task of the new task definition (M3-D13, M3-D14).

namespace Moonrise\Runtime\Tests\Unit\Drain;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Moonrise\Runtime\Drain\ConsumerReadiness;
use Moonrise\Runtime\Drain\ReadinessHeartbeat;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Drain\FixedTaskIdentity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReadinessHeartbeatTest extends TestCase
{
    private string $marker;

    /** @var resource */
    private $stream;

    private FixedTaskIdentity $task;

    protected function setUp(): void
    {
        $this->marker = sys_get_temp_dir().'/moonrise-heartbeat-'.bin2hex(random_bytes(6));
        $this->stream = fopen('php://memory', 'w+');
        $this->task = new FixedTaskIdentity;
    }

    protected function tearDown(): void
    {
        @unlink($this->marker);
    }

    #[Test]
    public function nothing_is_logged_before_a_consumer_reached_its_backend(): void
    {
        $this->heartbeat()->announceOnce();

        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function once_ready_it_logs_worker_ready_with_the_release_and_task_exactly_once(): void
    {
        $heartbeat = $this->heartbeat();
        touch($this->marker);

        $heartbeat->announceOnce();
        $heartbeat->announceOnce();

        $this->assertSame([['moonrise' => 'worker-ready', 'release' => 42, 'task' => $this->task->arn]], $this->lines());
    }

    #[Test]
    public function it_waits_for_the_task_arn_because_the_line_is_useless_without_it(): void
    {
        $heartbeat = $this->heartbeat();
        touch($this->marker);
        $arn = $this->task->arn;
        $this->task->arn = null;

        $heartbeat->announceOnce();
        $this->assertSame([], $this->lines());

        $this->task->arn = $arn;
        $heartbeat->announceOnce();
        $this->assertCount(1, $this->lines());
    }

    private function heartbeat(): ReadinessHeartbeat
    {
        $queues = $this->createStub(QueueFactory::class);

        return new ReadinessHeartbeat(new ConsumerReadiness($queues, $this->marker), $this->task, new LogLine($this->stream), release: 42);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->stream);
        $lines = array_filter(explode("\n", (string) stream_get_contents($this->stream)));

        return array_values(array_map(fn (string $line) => json_decode($line, true), $lines));
    }
}
