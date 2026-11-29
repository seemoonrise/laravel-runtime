<?php

// A raw queue job handler that would run far past its invocation: it sleeps in short steps until a test lets it go (the stand-in for the process exit that ends a timed-out job on Lambda), at most 10 s.

namespace Moonrise\Runtime\Tests\Support\Lambda;

final class SleepingJobHandler
{
    public static bool $letGo = false;

    public function fire($job, $data): void
    {
        $until = microtime(true) + 10;

        while (! self::$letGo && microtime(true) < $until) {
            usleep(20_000);
        }
    }
}
