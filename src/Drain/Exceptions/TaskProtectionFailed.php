<?php

// Thrown when the ECS agent did not confirm a task-protection change. The coordinator retries on its next tick.

namespace Moonrise\Runtime\Drain\Exceptions;

use RuntimeException;
use Throwable;

final class TaskProtectionFailed extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self("Moonrise: ECS task protection failed: {$reason}", previous: $previous);
    }
}
