<?php

// Thrown when moonrise-env cannot replace itself with the command it was asked to run.

namespace Moonrise\Runtime\Process\Exceptions;

use RuntimeException;

final class CommandNotStarted extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
