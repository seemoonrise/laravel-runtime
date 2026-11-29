<?php

// Test double: a queue job built from a raw payload on a named connection and queue, with a settable attempt count
// and job id.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;

final class PayloadJob extends Job implements JobContract
{
    public function __construct(
        Container $container,
        private readonly string $payload,
        string $connectionName,
        string $queue,
        private readonly int $attempts = 1,
        private readonly string $jobId = 'payload-job',
    ) {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId(): string
    {
        return $this->jobId;
    }

    public function getRawBody(): string
    {
        return $this->payload;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }
}
