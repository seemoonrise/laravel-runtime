<?php

// A raw queue job handler that always fails, so the worker retries (releases) it.

namespace Moonrise\Runtime\Tests\Support\Lambda;

use RuntimeException;

final class ThrowingJobHandler
{
    public function fire($job, $data): void
    {
        throw new RuntimeException('The probe job failed on purpose.');
    }
}
