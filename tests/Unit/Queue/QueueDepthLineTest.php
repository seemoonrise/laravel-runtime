<?php

// Unit tests for the queue-depth line (M5-D14): a container worker's drain loop logs, at most once a minute, one {"moonrise":"queue-depth"} line per queue it consumes (MOONRISE_WORKER_QUEUES) with that queue's size(). A size that cannot be read is logged as null (unknown), never as 0, and never stops the loop.

namespace Moonrise\Runtime\Tests\Unit\Queue;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\QueueDepthLine;
use Moonrise\Runtime\Tests\Support\Drain\FixedTaskIdentity;
use Moonrise\Runtime\Tests\Support\Queue\FixedDepthQueues;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QueueDepthLineTest extends TestCase
{
    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        $this->stream = fopen('php://memory', 'w+');
    }

    #[Test]
    public function each_consumed_queue_gets_a_line_with_its_size(): void
    {
        $line = $this->line('redis:default,redis:emails', ['redis:default' => 12, 'redis:emails' => 0]);

        $line->logIfDue(CarbonImmutable::parse('2026-10-25 06:00:00'));

        $this->assertSame([
            ['moonrise' => 'queue-depth', 'connection' => 'redis', 'queue' => 'default', 'size' => 12, 'release' => 42, 'task' => (new FixedTaskIdentity)->arn],
            ['moonrise' => 'queue-depth', 'connection' => 'redis', 'queue' => 'emails', 'size' => 0, 'release' => 42, 'task' => (new FixedTaskIdentity)->arn],
        ], $this->lines());
    }

    #[Test]
    public function it_logs_at_most_once_a_minute(): void
    {
        $queues = new FixedDepthQueues(['redis:default' => 3]);
        $line = new QueueDepthLine($queues, [['connection' => 'redis', 'queue' => 'default']], new LogLine($this->stream), new FixedTaskIdentity, 42);
        $start = CarbonImmutable::parse('2026-10-25 06:00:00');

        $line->logIfDue($start);
        $line->logIfDue($start->addSeconds(15));
        $line->logIfDue($start->addSeconds(59));
        $line->logIfDue($start->addSeconds(60));

        $this->assertCount(2, $this->lines());
        $this->assertSame(['redis:default', 'redis:default'], $queues->asked, 'size() is not even asked in between.');
    }

    #[Test]
    public function a_size_that_cannot_be_read_is_unknown_not_zero(): void
    {
        $line = $this->line('redis:default,database:reports', ['redis:default' => null, 'database:reports' => 5]);

        $line->logIfDue(CarbonImmutable::parse('2026-10-25 06:00:00'));

        $this->assertSame([null, 5], array_column($this->lines(), 'size'));
    }

    #[Test]
    public function a_worker_without_queues_has_no_line(): void
    {
        $this->assertNull(QueueDepthLine::forWorker(null, new FixedDepthQueues([]), new LogLine($this->stream), new FixedTaskIdentity, 42));
        $this->assertNull(QueueDepthLine::forWorker('', new FixedDepthQueues([]), new LogLine($this->stream), new FixedTaskIdentity, 42));
    }

    /** @param array<string, int|null> $sizes */
    private function line(string $workerQueues, array $sizes): QueueDepthLine
    {
        return QueueDepthLine::forWorker($workerQueues, new FixedDepthQueues($sizes), new LogLine($this->stream), new FixedTaskIdentity, 42);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->stream);

        return array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stream)))));
    }
}
