<?php

// Thrown when a job's payload is larger than its SQS queue accepts (M5-D16, 1 MiB), before anything is sent. Large data belongs elsewhere (M6's buckets), with a reference in the job.

namespace Moonrise\Runtime\Queue\Exceptions;

use RuntimeException;

final class PayloadTooLargeForSqs extends RuntimeException
{
    public static function job(string $job, int $bytes, int $limit, string $queue): self
    {
        return new self("Moonrise: {$job} is {$bytes} bytes, more than SQS accepts on queue [{$queue}] ({$limit} bytes), so it was not sent. Keep large data elsewhere and queue a reference to it.");
    }
}
