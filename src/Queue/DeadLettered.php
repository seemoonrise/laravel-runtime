<?php

// The exception a collected dead letter is recorded with (M5-D5), so the Queues page tells it from a failure Laravel recorded: the message reached its queue's DLQ without Laravel's failure handling ever recording it (a crash, a timeout, an unreadable payload, or a failure store down for every delivery).

namespace Moonrise\Runtime\Queue;

use RuntimeException;

final class DeadLettered extends RuntimeException
{
    public static function afterReceives(int $receives): self
    {
        return new self("dead-lettered after {$receives} receives (a crash, a timeout or an unreadable payload)");
    }
}
