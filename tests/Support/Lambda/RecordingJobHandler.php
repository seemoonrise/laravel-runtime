<?php

// A raw queue job handler that records that it ran and succeeds.

namespace Moonrise\Runtime\Tests\Support\Lambda;

final class RecordingJobHandler
{
    public static int $runs = 0;

    public function fire($job, $data): void
    {
        self::$runs++;
    }
}
