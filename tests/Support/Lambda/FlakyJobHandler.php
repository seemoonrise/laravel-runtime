<?php

// A raw queue job handler that fails on its first two attempts and succeeds on the third, recording each attempt it saw.

namespace Moonrise\Runtime\Tests\Support\Lambda;

use RuntimeException;

final class FlakyJobHandler
{
    /** @var list<int> */
    public static array $attempts = [];

    public function fire($job, $data): void
    {
        self::$attempts[] = $job->attempts();

        if ($job->attempts() < 3) {
            throw new RuntimeException('Not yet.');
        }
    }
}
