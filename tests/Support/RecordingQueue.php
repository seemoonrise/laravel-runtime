<?php

// A queue connection for tests that records what was pushed to it instead of sending anything anywhere.

namespace Moonrise\Runtime\Tests\Support;

use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;

class RecordingQueue extends Queue implements QueueContract
{
    /** @var list<array{queue: ?string}> */
    public array $pushes = [];

    /** @var list<array{delay: mixed, queue: ?string}> */
    public array $delayed = [];

    /** @var list<array{0: string, 1: ?string, 2: array}> */
    public array $raw = [];

    /** @var array<string, int> */
    public array $sizes = [];

    /** @var list<?string> every queue size() was asked about, in order */
    public array $sizeAsked = [];

    /** @return list<?string> */
    public function pushedQueues(): array
    {
        return array_column($this->pushes, 'queue');
    }

    /** @return list<array{0: mixed, 1: ?string}> */
    public function delayedPushes(): array
    {
        return array_map(fn (array $push) => [$push['delay'], $push['queue']], $this->delayed);
    }

    public function push($job, $data = '', $queue = null): mixed
    {
        $this->pushes[] = ['queue' => $queue];

        return null;
    }

    public function later($delay, $job, $data = '', $queue = null): mixed
    {
        $this->delayed[] = ['delay' => $delay, 'queue' => $queue];

        return null;
    }

    public function pushRaw($payload, $queue = null, array $options = []): mixed
    {
        $this->raw[] = [$payload, $queue, $options];

        return null;
    }

    public function size($queue = null): int
    {
        $this->sizeAsked[] = $queue;

        return $this->sizes[$queue] ?? 0;
    }

    public function pendingSize($queue = null): int
    {
        return $this->sizes[$queue] ?? 0;
    }

    public function delayedSize($queue = null): int
    {
        return 0;
    }

    public function reservedSize($queue = null): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null): ?int
    {
        return null;
    }

    public function pop($queue = null): null
    {
        return null;
    }
}
