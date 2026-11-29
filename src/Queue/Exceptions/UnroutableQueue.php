<?php

// Thrown when a job is sent to a queue that has no placement and the routing connection has no fallback.

namespace Moonrise\Runtime\Queue\Exceptions;

use RuntimeException;

final class UnroutableQueue extends RuntimeException
{
    public static function named(string $queue): self
    {
        return new self("Moonrise: queue [{$queue}] is not placed on any connection, and there is no fallback.");
    }
}
