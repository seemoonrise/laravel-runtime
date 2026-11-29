<?php

// Thrown at WorkerStarting when the pop callback registered for the worker's name is not Moonrise's: the worker
// would pop without the protection gate, so it must not start.

namespace Moonrise\Runtime\Queue\Exceptions;

use RuntimeException;

final class PopCallbackNotMoonrises extends RuntimeException
{
    public static function forWorker(string $name): self
    {
        return new self("Moonrise: the queue worker [{$name}] has no Moonrise pop callback (another Worker::popUsing for this name, or none). "
            .'It would take jobs without ECS task protection, so it will not start.');
    }
}
