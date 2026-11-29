<?php

// A raw queue job handler that asks to be retried in an hour, later than SQS can hold a message.

namespace Moonrise\Runtime\Tests\Support\Lambda;

final class ReleasingLateJobHandler
{
    public function fire($job, $data): void
    {
        $job->release(3600);
    }
}
