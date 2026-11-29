<?php

// The database queue with test hooks: a callback at the moment a job is popped, and one when a reservation is
// released back onto the queue (which can also make the release slow, as a real backend sometimes is).

namespace Moonrise\Runtime\Tests\Support\Queue;

use Closure;
use Illuminate\Queue\DatabaseQueue;

final class CheckpointDatabaseQueue extends DatabaseQueue
{
    public static ?Closure $onPop = null;

    public static ?Closure $onRelease = null;

    public function pop($queue = null, $index = 0)
    {
        (self::$onPop)?->__invoke();

        return parent::pop($queue, $index);
    }

    public function deleteAndRelease($queue, $job, $delay)
    {
        (self::$onRelease)?->__invoke();

        return parent::deleteAndRelease($queue, $job, $delay);
    }
}
