<?php

// Thrown when moonrise-env cannot load the environment's config bundle. The process must not start (fail closed).
// Messages name variables and parameters, never a value.

namespace Moonrise\Runtime\Config\Exceptions;

use RuntimeException;

final class ConfigLoadFailed extends RuntimeException
{
    public static function because(string $reason, ?\Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }
}
