<?php

// The queue-depth line (M5-D14): a container worker's drain loop logs, at most once a minute, one line per queue the worker consumes (MOONRISE_WORKER_QUEUES, connection:queue pairs):
//   {"moonrise":"queue-depth","connection":"redis","queue":"default","size":12,"release":42,"task":"<task ARN>"}
// size() counts what waits, is delayed and is reserved, so two zero lines a minute apart show a drained queue (M5-D11). A size that cannot be read is logged as null (unknown), never as 0, and never stops the loop.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Logging\LogLine;
use Throwable;

final class QueueDepthLine
{
    private ?CarbonImmutable $loggedAt = null;

    /**
     * @param  list<array{connection: string, queue: string}>  $consumed
     */
    public function __construct(
        private readonly QueueFactory $queues,
        private readonly array $consumed,
        private readonly LogLine $log,
        private readonly TaskIdentity $task,
        private readonly ?int $release,
        private readonly int $everySeconds = 60,
    ) {}

    /** Null for a worker that names no queues. */
    public static function forWorker(?string $workerQueues, QueueFactory $queues, LogLine $log, TaskIdentity $task, ?int $release): ?self
    {
        $consumed = [];

        foreach (array_filter(explode(',', (string) $workerQueues)) as $pair) {
            [$connection, $queue] = array_pad(explode(':', $pair, 2), 2, '');

            if ($connection !== '' && $queue !== '') {
                $consumed[] = ['connection' => $connection, 'queue' => $queue];
            }
        }

        return $consumed === [] ? null : new self($queues, $consumed, $log, $task, $release);
    }

    public function logIfDue(CarbonImmutable $now): void
    {
        if ($this->loggedAt !== null && $now->lessThan($this->loggedAt->addSeconds($this->everySeconds))) {
            return;
        }

        $this->loggedAt = $now;

        foreach ($this->consumed as $queue) {
            $this->log->write('queue-depth', [...$queue, 'size' => $this->sizeOf($queue), 'release' => $this->release, 'task' => $this->task->taskArn()]);
        }
    }

    /** @param array{connection: string, queue: string} $queue */
    private function sizeOf(array $queue): ?int
    {
        try {
            return (int) $this->queues->connection($queue['connection'])->size($queue['queue']);
        } catch (Throwable) {
            return null;
        }
    }
}
